<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\CourseRating;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PublicCourseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:150'], 'category' => ['nullable', 'string', 'max:120'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:48']]);
        $courses = Course::query()->where('status', 'published')->withAvg(['ratings as approved_positive_average_rating' => fn ($query) => $query->approvedPositive()->verifiedEnrolledStudent()], 'rating')->withCount(['ratings as approved_positive_reviews_count' => fn ($query) => $query->approvedPositive()->verifiedEnrolledStudent()])->withCount(['enrollments as verified_enrollments_count' => fn ($query) => $query->whereIn('status', ['active', 'completed'])])->with(['category:id,name,slug', 'trainers:id,name,profile_image_path', 'trainers.trainerProfile'])
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(fn ($nested) => $nested->where('title', 'like', "%{$search}%")->orWhere('short_description', 'like', "%{$search}%")))
            ->when($filters['category'] ?? null, fn ($query, $category) => $query->whereHas('category', fn ($q) => $q->where('slug', $category)))
            ->latest()->paginate($filters['per_page'] ?? 12);

        $courses->getCollection()->transform(function (Course $course) {
            $ratingData = $this->ratingData($course);
            $course->setAttribute('average_rating', $ratingData['average_rating']);
            $course->setAttribute('total_reviews', $ratingData['total_reviews']);
            $course->setAttribute('total_students', $this->studentCount($course));
            $course->setAttribute('thumbnail_path', $this->publicStoragePath($course->thumbnail_path));
            $course->setRelation('trainers', $course->trainers->map(fn ($trainer) => $this->trainerSummary($trainer, $course))->values());

            return $course;
        });

        return response()->json($courses);
    }

    public function show(Course $course): JsonResponse
    {
        abort_unless($course->status === 'published', 404);
        $course->load(['category:id,name,slug', 'trainers:id,name,profile_image_path', 'trainers.trainerProfile', 'modules' => fn ($q) => $q->orderBy('sort_order'), 'modules.lessons' => fn ($q) => $q->where('is_published', true)->orderBy('sort_order')]);
        $course->loadAvg(['ratings as approved_positive_average_rating' => fn ($query) => $query->approvedPositive()->verifiedEnrolledStudent()], 'rating')->loadCount(['ratings as approved_positive_reviews_count' => fn ($query) => $query->approvedPositive()->verifiedEnrolledStudent()])->loadCount(['enrollments as verified_enrollments_count' => fn ($query) => $query->whereIn('status', ['active', 'completed'])]);

        return response()->json(['course' => $this->courseData($course)]);
    }

    public function reviews(Request $request, Course $course): JsonResponse
    {
        abort_unless($course->status === 'published', 404);

        $filters = $request->validate(['per_page' => ['sometimes', 'integer', 'in:10'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $reviewQuery = CourseRating::query()
            ->select(['id', 'course_id', 'user_id', 'rating', 'review', 'created_at'])
            ->whereBelongsTo($course)
            ->approvedPositive()
            ->verifiedEnrolledStudent()
            ->with('user:id,name,profile_image_path')
            ->latest('created_at');
        $reviews = $reviewQuery->paginate($filters['per_page'] ?? 10)->withQueryString();

        $summary = CourseRating::query()->whereBelongsTo($course)->approvedPositive()->verifiedEnrolledStudent();
        $ratingData = $this->ratingSummary(
            $course,
            (float) ($summary->clone()->avg('rating') ?? 0),
            (int) $summary->clone()->count(),
        );

        return response()->json(array_merge($reviews->toArray(), [
            'average_rating' => $ratingData['average_rating'],
            'total_reviews' => $ratingData['total_reviews'],
        ]));
    }

    public function categories(): JsonResponse
    {
        return response()->json(['categories' => CourseCategory::query()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'slug', 'description', 'icon', 'status'])]);
    }

    private function courseData(Course $course): array
    {
        return [
            'id' => $course->id, 'title' => $course->title, 'slug' => $course->slug, 'short_description' => $course->short_description,
            'description' => $course->description, 'price' => $course->price, 'discount_price' => $course->discount_price,
            'level' => $course->level, 'is_featured' => $course->is_featured, 'duration_minutes' => $course->duration_minutes,
            'thumbnail_path' => $this->publicStoragePath($course->thumbnail_path), 'benefits' => $course->benefits, 'category' => $course->category,
            'display_rating' => $course->display_rating, 'display_review_count' => $course->display_review_count,
            'trainers' => $course->trainers->map(fn ($trainer) => $this->trainerSummary($trainer, $course))->values(),
            ...$this->ratingData($course),
            'total_students' => $this->studentCount($course),
            'modules' => $this->publicCurriculum($course),
        ];
    }

    private function publicCurriculum(Course $course)
    {
        $previewIndex = 0;

        return $course->modules->map(function ($module) use (&$previewIndex) {
            $lessons = $module->lessons
                ->filter(fn ($lesson) => filled($lesson->video_reference))
                ->map(function ($lesson) use (&$previewIndex) {
                    $isPreview = $previewIndex < 2;
                    $previewIndex++;

                    return [
                        'id' => $lesson->id,
                        'title' => $lesson->title,
                        'duration_seconds' => $lesson->duration_seconds,
                        'sort_order' => $lesson->sort_order,
                        'is_preview' => $isPreview,
                        // Only the first two videos may be played anonymously.
                        'video_id' => $isPreview ? $lesson->video_reference : null,
                    ];
                })
                ->values();

            return [
                'id' => $module->id,
                'title' => $module->title,
                'description' => $module->description,
                'sort_order' => $module->sort_order,
                'lessons' => $lessons,
            ];
        })->filter(fn ($module) => $module['lessons']->isNotEmpty())->values();
    }

    private function ratingData(Course $course): array
    {
        $approvedReviews = (int) ($course->approved_positive_reviews_count ?? 0);
        $approvedAverage = (float) ($course->approved_positive_average_rating ?? 0);

        return $this->ratingSummary($course, $approvedAverage, $approvedReviews);
    }

    private function ratingSummary(Course $course, float $approvedAverage, int $approvedReviews): array
    {
        $demoReviews = (int) ($course->display_review_count ?? 0);
        $demoRating = $course->display_rating === null
            ? null
            : (float) $course->display_rating;
        $totalReviews = $demoReviews + $approvedReviews;

        if ($approvedReviews > 0) {
            $averageRating = $approvedReviews > 0 && $demoReviews > 0 && $demoRating !== null
                ? (($demoRating * $demoReviews) + ($approvedAverage * $approvedReviews)) / $totalReviews
                : $approvedAverage;

            return [
                'average_rating' => round($averageRating, 1),
                'total_reviews' => $totalReviews,
            ];
        }

        return [
            'average_rating' => round($demoRating ?? 0, 1),
            'total_reviews' => $demoReviews,
        ];
    }

    private function studentCount(Course $course): int
    {
        $verifiedEnrollments = (int) ($course->verified_enrollments_count ?? 0);

        if ($course->display_student_count !== null) {
            return (int) $course->display_student_count;
        }

        return $verifiedEnrollments;
    }

    private function trainerSummary($trainer, Course $course): array
    {
        $profile = $trainer->trainerProfile;

        return [
            'id' => $trainer->id,
            'name' => $trainer->name,
            'profile_image_url' => $this->imageUrl($trainer->profile_image_path),
            'professional_title' => $profile?->professional_title,
            'bio' => $profile?->bio ? Str::limit($profile->bio, 180) : null,
            'expertise' => $profile?->expertise ?? [],
            'experience_years' => $profile?->experience_years,
            'youtube_intro_url' => $profile?->youtube_intro_url,
            'social_links' => collect([
                'facebook' => $profile?->facebook_url,
                'linkedin' => $profile?->linkedin_url,
                'youtube' => $profile?->youtube_url,
                'website' => $profile?->website_url,
            ])->filter()->all(),
            'is_verified' => (bool) ($profile?->is_verified ?? false),
            'rating' => round((float) ($course->average_rating ?? $course->approved_positive_average_rating ?? 0), 1),
            'profile_url' => '/trainers/'.$trainer->id,
        ];
    }

    private function imageUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return Str::startsWith($path, ['http://', 'https://']) ? $path : url('/'.ltrim($path, '/'));
    }

    private function publicStoragePath(?string $path): ?string
    {
        if (! $path) {
            return null;
        }
        if (Str::startsWith($path, ['http://', 'https://'])) {
            return $path;
        }

        $normalized = ltrim($path, '/');
        $storagePath = Str::startsWith($normalized, 'storage/')
            ? Str::after($normalized, 'storage/')
            : $normalized;

        if (Storage::disk('public')->exists($storagePath)) {
            return '/storage/'.$storagePath;
        }

        // Older public course thumbnails live in the Next.js public directory.
        // Keep those files public without falling back to the private disk.
        $frontendPath = Str::startsWith($normalized, 'images/')
            ? $normalized
            : 'images/'.$normalized;

        return Storage::disk('frontend_public')->exists($frontendPath)
            ? '/'.$frontendPath
            : null;
    }
}

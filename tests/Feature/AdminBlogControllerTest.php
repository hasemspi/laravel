<?php

namespace Tests\Feature;

use App\Models\BlogCategory;
use App\Models\BlogComment;
use App\Models\BlogPost;
use App\Models\BlogTag;
use App\Models\User;
use App\Support\BlogHtmlSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminBlogControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_blog_posts_and_sidebar_widgets(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $category = BlogCategory::factory()->create();

        $post = $this->actingAs($admin)->postJson('/api/admin/blog/posts', [
            'blog_category_id' => $category->id,
            'title' => 'A published TrustyGen guide',
            'content' => 'Published content',
            'status' => 'published',
            'is_featured' => true,
        ]);
        $post->assertCreated()->assertJsonPath('post.slug', 'a-published-trustygen-guide');

        $this->assertDatabaseHas('blog_posts', [
            'title' => 'A published TrustyGen guide',
            'status' => 'published',
            'is_featured' => true,
        ]);

        $widget = $this->actingAs($admin)->postJson('/api/admin/blog/widgets', [
            'key' => 'updates',
            'title' => 'TrustyGen Updates',
            'body' => 'New articles are published here.',
            'type' => 'updates',
            'is_enabled' => true,
        ]);
        $widget->assertCreated()->assertJsonPath('widget.key', 'updates');

    }

    public function test_admin_blog_content_is_sanitized_while_preserving_allowed_markup(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $category = BlogCategory::factory()->create();

        $response = $this->actingAs($admin)->postJson('/api/admin/blog/posts', [
            'blog_category_id' => $category->id,
            'title' => 'Sanitized TrustyGen guide',
            'content' => '<h2>Heading</h2><p>Paragraph <a href="https://example.com" target="_blank">link</a></p><figure><img src="/images/blog/example.jpg" alt="Example"><figcaption>Caption</figcaption></figure><ul><li>Item</li></ul><table><caption>Table</caption><tbody><tr><td>Cell</td></tr></tbody></table><script>alert(1)</script><iframe src="https://evil.example"></iframe><svg onload="alert(1)"></svg><a href="javascript:alert(1)" onclick="alert(1)">Unsafe</a>',
            'status' => 'published',
        ])->assertCreated();

        $content = $response->json('post.content');
        $this->assertStringContainsString('<h2>Heading</h2>', $content);
        $this->assertStringContainsString('<figcaption>Caption</figcaption>', $content);
        $this->assertStringContainsString('rel="noopener noreferrer"', $content);
        $this->assertStringNotContainsString('<script', $content);
        $this->assertStringNotContainsString('<iframe', $content);
        $this->assertStringNotContainsString('<svg', $content);
        $this->assertStringNotContainsString('javascript:', $content);
        $this->assertStringNotContainsString('onclick=', $content);
    }

    public function test_admin_blog_content_is_sanitized_before_database_persistence(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $category = BlogCategory::factory()->create();
        $unsafeContent = '<p>Safe text</p><script>alert(document.domain)</script>';

        $post = $this->actingAs($admin)->postJson('/api/admin/blog/posts', [
            'blog_category_id' => $category->id,
            'title' => 'Persisted sanitized guide',
            'content' => $unsafeContent,
            'status' => 'draft',
        ])->assertCreated()->json('post');

        $this->assertSame('<p>Safe text</p>', BlogPost::query()->findOrFail($post['id'])->content);

        $this->actingAs($admin)->putJson('/api/admin/blog/posts/'.$post['id'], [
            'content' => '<p>Updated text</p><script>alert(document.domain)</script>',
        ])->assertOk();

        $this->assertSame('<p>Updated text</p>', BlogPost::query()->findOrFail($post['id'])->content);
    }

    public function test_blog_sanitizer_rejects_unsafe_url_variants_and_is_idempotent(): void
    {
        $safe = BlogHtmlSanitizer::sanitize('<a href="https://example.com/image.jpg">safe</a><img src="https://example.com/image.jpg"><img src="/storage/blog/image.jpg">');

        $this->assertStringContainsString('href="https://example.com/image.jpg"', $safe);
        $this->assertStringContainsString('src="https://example.com/image.jpg"', $safe);
        $this->assertStringContainsString('src="/storage/blog/image.jpg"', $safe);

        $unsafeUrls = [
            '//evil.example/x',
            'javascript:alert(1)',
            '&#x6a;avascript:alert(1)',
            'JaVaScRiPt:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            'vbscript:msgbox(1)',
            'https:\\evil.example\\path',
            "java\tscript:alert(1)",
        ];

        foreach ($unsafeUrls as $unsafeUrl) {
            $sanitized = BlogHtmlSanitizer::sanitize('<a href="'.$unsafeUrl.'">unsafe</a><img src="'.$unsafeUrl.'">');

            $this->assertStringNotContainsString('href=', $sanitized, $unsafeUrl);
            $this->assertStringNotContainsString('src=', $sanitized, $unsafeUrl);
            $this->assertSame($sanitized, BlogHtmlSanitizer::sanitize($sanitized), $unsafeUrl);
        }

        $malformed = BlogHtmlSanitizer::sanitize('<p><b>bad</p><script>alert(1)</script>');
        $this->assertStringNotContainsString('<script', $malformed);
        $this->assertSame($malformed, BlogHtmlSanitizer::sanitize($malformed));

        $blankTarget = BlogHtmlSanitizer::sanitize('<a href="https://example.com" target="_BLANK">open</a>');
        $this->assertStringContainsString('target="_blank"', $blankTarget);
        $this->assertStringContainsString('rel="noopener noreferrer"', $blankTarget);
    }

    public function test_non_admin_cannot_access_blog_management(): void
    {
        $student = User::factory()->create(['role' => 'student', 'status' => 'active']);

        $this->actingAs($student)->getJson('/api/admin/blog/posts')->assertForbidden();
    }

    public function test_admin_can_upload_and_replace_persistent_blog_images_safely(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $category = BlogCategory::factory()->create();
        $fixture = base_path('../frontend/public/images/trustygen-favicon.png');
        $this->assertFileExists($fixture);

        $firstUpload = $this->actingAs($admin)->post('/api/admin/blog/images', [
            'image' => new UploadedFile($fixture, 'first.png', 'image/png', null, true),
        ], ['Accept' => 'application/json'])->assertCreated();
        $firstPath = $firstUpload->json('path');

        $this->assertStringStartsWith('blogs/', $firstPath);
        $this->assertStringContainsString('/storage/blogs/', $firstUpload->json('url'));
        Storage::disk('public')->assertExists($firstPath);

        $firstPost = BlogPost::factory()->for($category, 'category')->create(['image_path' => $firstPath]);
        $secondPost = BlogPost::factory()->for($category, 'category')->create(['image_path' => $firstPath]);

        $secondUpload = $this->actingAs($admin)->post('/api/admin/blog/images', [
            'image' => new UploadedFile($fixture, 'second.png', 'image/png', null, true),
        ], ['Accept' => 'application/json'])->assertCreated();
        $secondPath = $secondUpload->json('path');

        $this->actingAs($admin)->putJson('/api/admin/blog/posts/'.$firstPost->id, [
            'image_path' => $secondPath,
        ])->assertOk();
        Storage::disk('public')->assertExists($firstPath);

        $this->actingAs($admin)->putJson('/api/admin/blog/posts/'.$secondPost->id, [
            'image_path' => $secondPath,
        ])->assertOk();
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($secondPath);
    }

    public function test_admin_can_manage_tags_scheduled_posts_and_widget_order(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $parent = BlogCategory::factory()->create();
        $child = $this->actingAs($admin)->postJson('/api/admin/blog/categories', [
            'name' => 'Child category',
            'parent_id' => $parent->id,
        ])->assertCreated()->json('category');
        $tag = $this->actingAs($admin)->postJson('/api/admin/blog/tags', [
            'name' => 'Lead Generation',
        ])->assertCreated()->json('tag');

        $post = $this->actingAs($admin)->postJson('/api/admin/blog/posts', [
            'blog_category_id' => $child['id'],
            'title' => 'Scheduled guide',
            'content' => '<p>Scheduled content</p>',
            'status' => 'scheduled',
            'published_at' => now()->addDay()->toIso8601String(),
            'tags' => [$tag['id']],
            'seo_title' => 'Scheduled guide SEO title',
        ]);

        $post->assertCreated()->assertJsonPath('post.status', 'scheduled')->assertJsonPath('post.tags.0.id', $tag['id']);

        $firstWidget = $this->actingAs($admin)->postJson('/api/admin/blog/widgets', [
            'key' => 'search', 'title' => 'Search', 'type' => 'search', 'is_enabled' => true,
        ])->assertCreated()->json('widget');
        $secondWidget = $this->actingAs($admin)->postJson('/api/admin/blog/widgets', [
            'key' => 'newsletter', 'title' => 'Newsletter', 'type' => 'newsletter', 'is_enabled' => true,
        ])->assertCreated()->json('widget');

        $this->actingAs($admin)->postJson('/api/admin/blog/widgets/reorder', [
            'items' => [
                ['id' => $secondWidget['id'], 'sort_order' => 0],
                ['id' => $firstWidget['id'], 'sort_order' => 1],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('blog_widgets', ['id' => $secondWidget['id'], 'sort_order' => 0]);
        $this->assertDatabaseHas('blog_post_tag', ['blog_post_id' => $post->json('post.id'), 'blog_tag_id' => $tag['id']]);
        $this->assertInstanceOf(BlogTag::class, BlogTag::find($tag['id']));
    }

    public function test_admin_can_moderate_blog_comments(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $comment = BlogComment::factory()->create();

        $this->actingAs($admin)->getJson('/api/admin/blog/comments')
            ->assertOk()
            ->assertJsonPath('data.0.id', $comment->id);

        $this->actingAs($admin)->patchJson('/api/admin/blog/comments/'.$comment->id, ['status' => 'approved'])
            ->assertOk()
            ->assertJsonPath('comment.status', 'approved');

        $this->assertDatabaseHas('blog_comments', ['id' => $comment->id, 'status' => 'approved']);
    }
}

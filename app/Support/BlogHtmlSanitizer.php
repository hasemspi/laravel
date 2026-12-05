<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMNodeList;

final class BlogHtmlSanitizer
{
    private const ALLOWED_TAGS = [
        'a', 'blockquote', 'br', 'caption', 'code', 'div', 'em', 'figcaption',
        'figure', 'font', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'img',
        'li', 'ol', 'p', 'pre', 'span', 'strong', 'table', 'tbody', 'td',
        'tfoot', 'th', 'thead', 'tr', 'u', 'ul',
    ];

    private const GLOBAL_ATTRIBUTES = ['class', 'style', 'title'];

    private const TAG_ATTRIBUTES = [
        'a' => ['href', 'rel', 'target'],
        'font' => ['color', 'face', 'size'],
        'img' => ['alt', 'height', 'src', 'width'],
        'td' => ['colspan', 'rowspan'],
        'th' => ['colspan', 'rowspan'],
    ];

    private const ALLOWED_STYLES = [
        'background-color', 'border', 'border-collapse', 'color', 'font-family',
        'font-size', 'font-weight', 'height', 'margin', 'max-width', 'padding',
        'text-align', 'text-decoration', 'vertical-align', 'width',
    ];

    private const DISCARD_CONTENT_TAGS = [
        'base', 'button', 'embed', 'form', 'iframe', 'input', 'link', 'meta',
        'noscript', 'object', 'script', 'select', 'style', 'svg', 'template',
        'textarea',
    ];

    public static function sanitize(?string $html): string
    {
        if (! filled($html)) {
            return '';
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML(
            '<!DOCTYPE html><html><body><div id="__trustygen_blog_root">'.mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8').'</div></body></html>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $roots = $document->getElementsByTagName('div');
        $root = $roots->length > 0 ? $roots->item(0) : null;
        if (! $root) {
            return '';
        }

        self::sanitizeChildren($root);

        return self::innerHtml($root);
    }

    private static function sanitizeChildren(DOMNode $parent): void
    {
        /** @var DOMNodeList<DOMNode> $children */
        $children = $parent->childNodes;
        for ($index = $children->length - 1; $index >= 0; $index--) {
            $child = $children->item($index);
            if (! $child) {
                continue;
            }

            if ($child instanceof DOMElement) {
                self::sanitizeElement($child);
            } elseif ($child->hasChildNodes()) {
                self::sanitizeChildren($child);
            }
        }
    }

    private static function sanitizeElement(DOMElement $element): void
    {
        $tag = strtolower($element->tagName);

        if (! in_array($tag, self::ALLOWED_TAGS, true)) {
            if ($element->parentNode) {
                if (in_array($tag, self::DISCARD_CONTENT_TAGS, true)) {
                    $element->parentNode->removeChild($element);
                    return;
                }

                while ($element->firstChild) {
                    $element->parentNode->insertBefore($element->firstChild, $element);
                }
                $element->parentNode->removeChild($element);
            }

            return;
        }

        $allowed = array_unique(array_merge(self::GLOBAL_ATTRIBUTES, self::TAG_ATTRIBUTES[$tag] ?? []));
        for ($index = $element->attributes->length - 1; $index >= 0; $index--) {
            $attribute = $element->attributes->item($index);
            if (! $attribute) {
                continue;
            }

            $name = strtolower($attribute->name);
            if (str_starts_with($name, 'on') || ! in_array($name, $allowed, true)) {
                $element->removeAttribute($attribute->name);
                continue;
            }

            if ($name === 'style') {
                $style = self::sanitizeStyle($attribute->value);
                if ($style === '') {
                    $element->removeAttribute($attribute->name);
                } else {
                    $element->setAttribute('style', $style);
                }
                continue;
            }

            if ($name === 'href' || $name === 'src') {
                $normalizedUrl = self::normalizeUrl($attribute->value, $name === 'src');
                if ($normalizedUrl === null) {
                    $element->removeAttribute($attribute->name);
                } else {
                    $element->setAttribute($name, $normalizedUrl);
                }
            }
        }

        if ($tag === 'a') {
            $target = strtolower(trim($element->getAttribute('target')));
            if ($target === '_blank') {
                $element->setAttribute('target', '_blank');
                $element->setAttribute('rel', 'noopener noreferrer');
            }
        }

        if ($tag === 'a' && ! $element->hasAttribute('href')) {
            self::unwrap($element);
            return;
        }

        if ($tag === 'img' && ! $element->hasAttribute('src')) {
            $element->parentNode?->removeChild($element);
            return;
        }

        self::sanitizeChildren($element);
    }

    private static function unwrap(DOMElement $element): void
    {
        if (! $element->parentNode) {
            return;
        }

        while ($element->firstChild) {
            $element->parentNode->insertBefore($element->firstChild, $element);
        }
        $element->parentNode->removeChild($element);
    }

    private static function sanitizeStyle(string $style): string
    {
        $safe = [];
        foreach (explode(';', $style) as $declaration) {
            [$property, $value] = array_pad(explode(':', $declaration, 2), 2, null);
            $property = strtolower(trim((string) $property));
            $value = trim((string) $value);

            if (! in_array($property, self::ALLOWED_STYLES, true) || $value === '') {
                continue;
            }
            if (! self::isSafeStyleValue($property, $value)) {
                continue;
            }

            $safe[] = $property.': '.$value;
        }

        return implode('; ', $safe);
    }

    private static function isSafeStyleValue(string $property, string $value): bool
    {
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $value)) {
            return false;
        }
        if (preg_match('/(?:url|expression|javascript|vbscript|behavior|-moz-binding|@import)/i', $value)) {
            return false;
        }

        $color = '(?:transparent|currentcolor|[a-z]+|#[0-9a-f]{3,8}|(?:rgb|rgba|hsl|hsla)\([0-9.,%\/\s-]+\))';
        $length = '(?:auto|0|-?[0-9]+(?:\.[0-9]+)?(?:px|pt|pc|in|cm|mm|em|rem|ex|ch|vh|vw|vmin|vmax|%)?)';

        return match ($property) {
            'background-color', 'color' => preg_match('/^'.$color.'$/i', $value) === 1,
            'border' => preg_match('/^(?:none|0|'.$length.'\s+(?:solid|dashed|dotted|double)(?:\s+'.$color.')?)$/i', $value) === 1,
            'border-collapse' => preg_match('/^(?:collapse|separate)$/i', $value) === 1,
            'font-family' => preg_match('/^[a-z][a-z0-9 _-]*(?:\s*,\s*[a-z][a-z0-9 _-]*)*$/i', $value) === 1,
            'font-size' => preg_match('/^(?:xx-small|x-small|small|medium|large|x-large|xx-large|smaller|larger|'.$length.')$/i', $value) === 1,
            'font-weight' => preg_match('/^(?:normal|bold|bolder|lighter|[1-9]00)$/i', $value) === 1,
            'height', 'max-width', 'margin', 'padding', 'width' => preg_match('/^'.$length.'(?:\s+'.$length.')*$/i', $value) === 1,
            'text-align' => preg_match('/^(?:left|center|right|justify|start|end)$/i', $value) === 1,
            'text-decoration' => preg_match('/^(?:none|underline|overline|line-through)(?:\s+(?:none|underline|overline|line-through))*$/i', $value) === 1,
            'vertical-align' => preg_match('/^(?:top|middle|bottom|baseline)$/i', $value) === 1,
            default => false,
        };
    }

    private static function normalizeUrl(string $value, bool $image = false): ?string
    {
        $url = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($url === '' || preg_match('/[\s\x00-\x1F\x7F]/', $url) || str_contains($url, '\\')) {
            return null;
        }

        $decoded = rawurldecode($url);
        if (preg_match('/[\s\x00-\x1F\x7F]/', $decoded) || str_contains($decoded, '\\') || str_starts_with($decoded, '//')) {
            return null;
        }

        $relativePattern = $image ? '/^(\/(?!\/)|\.\/|\.\.\/)/' : '/^(#|\/(?!\/)|\.\/|\.\.\/)/';
        if (preg_match($relativePattern, $url)) {
            return $url;
        }

        if (! preg_match('/^(https?):\/\//i', $url, $matches)) {
            return null;
        }

        try {
            $parts = parse_url($url);
        } catch (\ValueError) {
            return null;
        }

        if (! is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return strtolower($matches[1]).substr($url, strlen($matches[1]));
    }

    private static function innerHtml(DOMElement $root): string
    {
        $html = '';
        foreach ($root->childNodes as $child) {
            $html .= $root->ownerDocument?->saveHTML($child) ?? '';
        }

        return $html;
    }
}

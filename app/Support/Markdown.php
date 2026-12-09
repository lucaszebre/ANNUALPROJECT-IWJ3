<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Lesson Markdown to HTML, safe to print with {!! !!}: raw HTML is removed and
 * javascript:, vbscript:, file: and data: links are dropped (XSS, PDF › Règles importantes).
 */
final class Markdown
{
    public static function toSafeHtml(?string $markdown): ?string
    {
        if ($markdown === null || trim($markdown) === '') {
            return null;
        }

        return (string) Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }
}

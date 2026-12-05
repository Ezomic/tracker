<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\DocsSkipReason;

/**
 * A markdown file from a repository, turned into what a note can hold.
 */
final class MarkdownFile
{
    public const int MAX_CHARACTERS = 200000;

    /** No file above this size can be within the character limit. */
    public const int MAX_BYTES = self::MAX_CHARACTERS * 4 + 3;

    private const int TITLE_MAX = 200;

    private const string BYTE_ORDER_MARK = "\xEF\xBB\xBF";

    private function __construct(public readonly string $title, public readonly string $body) {}

    public static function isMarkdownPath(string $path): bool
    {
        return preg_match('/\.(?:md|markdown)\z/i', $path) === 1;
    }

    public static function parse(string $path, string $bytes): self|DocsSkipReason
    {
        if (str_contains($bytes, "\0")) {
            return DocsSkipReason::Binary;
        }

        if (! mb_check_encoding($bytes, 'UTF-8')) {
            return DocsSkipReason::NotUtf8;
        }

        $body = str_starts_with($bytes, self::BYTE_ORDER_MARK) ? substr($bytes, strlen(self::BYTE_ORDER_MARK)) : $bytes;

        if (mb_strlen($body) > self::MAX_CHARACTERS) {
            return DocsSkipReason::TooLarge;
        }

        return new self(mb_substr(self::heading($body) ?? self::name($path), 0, self::TITLE_MAX), $body);
    }

    /**
     * The level one heading the document opens with, after any front matter.
     */
    private static function heading(string $body): ?string
    {
        $text = preg_replace('/\A---\R.*?\R---\R/s', '', $body) ?? $body;

        if (preg_match('/\A\s*#[ \t]+([^\r\n]+)/', $text, $matches) !== 1) {
            return null;
        }

        $heading = trim(preg_replace('/[ \t]+#+\z/', '', trim($matches[1])) ?? '');

        return $heading === '' ? null : $heading;
    }

    private static function name(string $path): string
    {
        $segments = explode('/', $path);
        $file = $segments[count($segments) - 1];
        $name = preg_replace('/\.(?:md|markdown)\z/i', '', $file) ?? $file;

        return $name === '' ? $file : $name;
    }
}

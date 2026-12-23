<?php

declare(strict_types=1);

namespace Countersign\Support;

/**
 * Makes invisible characters visible.
 *
 * Reviewers approve text an AI model wrote. Direction overrides and zero-width characters can make
 * that text look different from what will actually be executed, so they are spelled out instead.
 */
final class VisibleText
{
    public static function of(mixed $value): string
    {
        $text = match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            default => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };

        return preg_replace_callback(
            '/[^\P{C}\n\t]|[\x{2028}\x{2029}\x{115F}\x{1160}\x{3164}\x{FFA0}]/u',
            fn (array $match): string => sprintf('[U+%04X]', mb_ord($match[0], 'UTF-8')),
            mb_scrub($text, 'UTF-8'),
        ) ?? '';
    }

    /**
     * The same, on one line and safe to place inside Markdown.
     */
    public static function markdown(string $text): string
    {
        $line = (string) preg_replace('/\s+/u', ' ', self::of($text));

        return (string) preg_replace('/([\\\\`*_{}\[\]()#+\-.!|~])/', '\\\\$1', $line);
    }
}

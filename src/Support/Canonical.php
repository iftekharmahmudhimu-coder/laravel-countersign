<?php

declare(strict_types=1);

namespace Countersign\Support;

/**
 * Encodes data to the same JSON regardless of key order, so equal data always hashes equally.
 */
final class Canonical
{
    public static function json(mixed $data): string
    {
        // 500 and 500.0 encode alike on purpose: a float loses its ".0" when a paused conversation is stored and reloaded...
        return json_encode(self::sort($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function sort(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }

        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }

        return array_map(self::sort(...), $data);
    }
}

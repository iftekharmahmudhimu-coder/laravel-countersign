<?php

declare(strict_types=1);

namespace Countersign\Exceptions;

/**
 * A policy asked for an argument that is missing or is not of the expected type.
 */
class UnreadableArgument extends CountersignException
{
    public static function make(string $key, string $expected): self
    {
        return new self("The [{$key}] argument is missing or is not a valid {$expected}.");
    }
}

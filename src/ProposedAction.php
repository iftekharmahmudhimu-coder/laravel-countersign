<?php

declare(strict_types=1);

namespace Countersign;

use Countersign\Exceptions\UnreadableArgument;

/**
 * What the agent wants to do: a tool and the exact arguments it chose.
 *
 * The typed accessors are deliberately strict. PHP reads "50,000" as 50, which would slip a large
 * amount under a threshold, so anything ambiguous throws and the action falls back to needing approval.
 */
final readonly class ProposedAction
{
    /**
     * @param  array<string, mixed>  $arguments
     */
    public function __construct(
        public string $tool,
        public array $arguments,
        public ?string $toolClass = null,
    ) {}

    public function has(string $key): bool
    {
        return data_get($this->arguments, $key) !== null;
    }

    /**
     * Get an argument exactly as the agent sent it.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->arguments, $key, $default);
    }

    /**
     * @throws UnreadableArgument
     */
    public function number(string $key): int|float
    {
        $value = $this->get($key);

        if (is_string($value) && preg_match('/^-?\d+(\.\d+)?$/D', $value) === 1) {
            $value = str_contains($value, '.') ? (float) $value : (int) $value;
        }

        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)) {
            throw UnreadableArgument::make($key, 'number');
        }

        return $value;
    }

    /**
     * @throws UnreadableArgument
     */
    public function string(string $key): string
    {
        $value = $this->get($key);

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            throw UnreadableArgument::make($key, 'string');
        }

        return (string) $value;
    }

    /**
     * @throws UnreadableArgument
     */
    public function boolean(string $key): bool
    {
        $value = $this->get($key);

        return is_bool($value) ? $value : throw UnreadableArgument::make($key, 'boolean');
    }
}

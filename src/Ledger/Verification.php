<?php

declare(strict_types=1);

namespace Countersign\Ledger;

/**
 * The result of checking the whole ledger.
 */
final readonly class Verification
{
    /**
     * @param  list<string>  $problems
     */
    public function __construct(public int $entries, public string $anchor, public array $problems) {}

    public function passed(): bool
    {
        return $this->problems === [];
    }
}

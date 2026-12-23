<?php

declare(strict_types=1);

namespace Countersign;

use InvalidArgumentException;

/**
 * One round of sign-off: how many people must sign, and the Gate ability each of them needs.
 */
final readonly class Stage
{
    public function __construct(public string $ability, public int $count = 1)
    {
        if (trim($ability) === '') {
            throw new InvalidArgumentException('An approval stage needs a Gate ability.');
        }

        if ($count < 1) {
            throw new InvalidArgumentException('An approval stage needs at least one signature.');
        }
    }

    /**
     * @param  array{ability: string, count: int}  $stage
     */
    public static function fromArray(array $stage): self
    {
        return new self($stage['ability'], $stage['count']);
    }

    /**
     * @return array{ability: string, count: int}
     */
    public function toArray(): array
    {
        return ['ability' => $this->ability, 'count' => $this->count];
    }
}

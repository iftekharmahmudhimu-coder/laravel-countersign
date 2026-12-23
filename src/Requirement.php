<?php

declare(strict_types=1);

namespace Countersign;

use Carbon\CarbonImmutable;
use DateInterval;
use InvalidArgumentException;

/**
 * Who must sign an action, by when, and what they are told about it. Immutable.
 */
final readonly class Requirement
{
    /**
     * @param  non-empty-list<Stage>  $stages
     * @param  list<string>  $concealed
     */
    private function __construct(
        public array $stages,
        public ?string $reason = null,
        public ?string $summary = null,
        public ?DateInterval $expiresAfter = null,
        public ?DateInterval $escalateAfter = null,
        public ?string $escalateTo = null,
        public array $concealed = [],
    ) {}

    /**
     * Require signatures from people who hold the given Gate ability.
     */
    public static function signedBy(string $ability, int $count = 1): self
    {
        return new self([new Stage($ability, $count)]);
    }

    /**
     * Add a further stage, opened once the previous one is complete. Nobody can sign twice, even across stages.
     */
    public function thenSignedBy(string $ability, int $count = 1): self
    {
        return $this->with(['stages' => [...$this->stages, new Stage($ability, $count)]]);
    }

    /**
     * Explain why approval is needed. Shown to reviewers and to the agent.
     */
    public function because(string $reason): self
    {
        return $this->with(['reason' => $reason]);
    }

    /**
     * Describe the action in one plain sentence for reviewers.
     */
    public function summarize(string $summary): self
    {
        return $this->with(['summary' => $summary]);
    }

    /**
     * Expire the request if it is not fully signed in time. Accepts minutes or an interval.
     */
    public function expiresAfter(DateInterval|int $after): self
    {
        return $this->with(['expiresAfter' => self::interval($after)]);
    }

    /**
     * If the request is still open after this long, let holders of another ability sign too.
     */
    public function escalateAfter(DateInterval|int $after, string $to): self
    {
        if (trim($to) === '') {
            throw new InvalidArgumentException('Escalation needs a Gate ability to escalate to.');
        }

        return $this->with(['escalateAfter' => self::interval($after), 'escalateTo' => $to]);
    }

    /**
     * Hide argument values from reviewers. They still see that the argument exists.
     */
    public function conceal(string ...$arguments): self
    {
        return $this->with(['concealed' => array_values(array_unique([...$this->concealed, ...$arguments]))]);
    }

    private static function interval(DateInterval|int $after): DateInterval
    {
        $interval = is_int($after) ? new DateInterval('PT'.max(0, $after).'M') : $after;

        $now = CarbonImmutable::now();

        if ($now->add($interval)->lessThanOrEqualTo($now)) {
            throw new InvalidArgumentException('Approval deadlines must be in the future.');
        }

        return $interval;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function with(array $changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
    }
}

<?php

declare(strict_types=1);

namespace Countersign\Ai;

use Countersign\ProposedAction;
use Countersign\Requirement;

/**
 * Carries each guarded call's requirement from the moment the tool asks for approval to the moment the
 * agent has paused and its conversation is stored. Lives for one request or job.
 */
final class PausedCalls
{
    /** @var array<string, array{ProposedAction, Requirement}> */
    private array $calls = [];

    public function remember(string $toolCallId, ProposedAction $action, Requirement $requirement): void
    {
        $this->calls[$toolCallId] = [$action, $requirement];
    }

    /**
     * @return array{ProposedAction, Requirement}|null
     */
    public function pull(string $toolCallId): ?array
    {
        $call = $this->calls[$toolCallId] ?? null;

        unset($this->calls[$toolCallId]);

        return $call;
    }
}

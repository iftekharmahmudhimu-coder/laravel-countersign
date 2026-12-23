<?php

declare(strict_types=1);

namespace Countersign\Ai;

use Countersign\Enums\Status;
use Countersign\Ledger\Ledger;
use Countersign\Ledger\Signer;
use Countersign\Lifecycle;
use Countersign\Models\ApprovalRequest;
use Countersign\Policies;
use Countersign\ProposedAction;
use Countersign\Support\Actor;
use Countersign\Support\Canonical;
use Illuminate\Contracts\Auth\Factory as Auth;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Events\ToolApprovalRequested;
use Laravel\Ai\Events\ToolApprovalResolved;
use Laravel\Ai\Responses\Data\ToolResult;

/**
 * Turns an agent's pause into approval requests, and closes them when the pause is over.
 */
final readonly class TrackApprovals
{
    public function __construct(
        private Lifecycle $lifecycle,
        private PausedCalls $pausedCalls,
        private Policies $policies,
        private Signer $signer,
        private Ledger $ledger,
        private Auth $auth,
    ) {}

    public function requested(ToolApprovalRequested $event): void
    {
        $calls = $event->pendingApprovals->map(fn (PendingApproval $pending): array => [$pending, $this->pausedCalls->pull($pending->id)]);

        // Pauses that involve no guarded tool are the application's own business...
        if ($calls->every(fn (array $call): bool => $call[1] === null)) {
            return;
        }

        $requester = Actor::from($event->conversationUser) ?? Actor::from($this->auth->guard()->user());

        // Together, so that nobody can decide the first call before the others exist and settle the turn too early...
        $this->ledger->connection()->transaction(function () use ($calls, $event, $requester): void {
            foreach ($calls as [$pending, $guarded]) {
                // The agent resumes only when the whole turn is decided, so its unguarded calls need a decision too...
                [$action, $requirement] = $guarded ?? [
                    new ProposedAction($pending->tool, $pending->arguments),
                    $pending->reason === null ? $this->policies->default() : $this->policies->default()->because($pending->reason),
                ];

                $this->lifecycle->open($action, $requirement, $this->fingerprint($event, $pending, $action), $requester, [
                    'batch_id' => $event->invocationId,
                    'source' => 'agent',
                    'agent' => $event->agent::class,
                    'conversation_id' => $event->conversationId,
                    'tool_call_id' => $pending->id,
                ]);
            }
        }, Ledger::ATTEMPTS);
    }

    public function resolved(ToolApprovalResolved $event): void
    {
        $results = $event->toolResults->keyBy(fn (ToolResult $result): string => $result->id);

        $requests = ApprovalRequest::query()
            ->whereIn('tool_call_id', $results->keys())
            ->where('conversation_id', $event->conversationId)
            ->whereIn('status', [Status::Pending, Status::Approved])
            ->get();

        foreach ($requests as $request) {
            $result = $results[$request->tool_call_id ?? ''];

            if ($request->tool_class === null && $request->status === Status::Approved && ! $result->denied) {
                $this->lifecycle->recordOutcome($request, $result->failed);
            } else {
                $this->lifecycle->cancel($request, 'The conversation continued without this approval.');
            }
        }
    }

    private function fingerprint(ToolApprovalRequested $event, PendingApproval $pending, ProposedAction $action): string
    {
        return $this->signer->sign('call:'.Canonical::json([
            $event->conversationId ?? $event->invocationId, $pending->id, Signer::actionPayload($action),
        ]));
    }
}

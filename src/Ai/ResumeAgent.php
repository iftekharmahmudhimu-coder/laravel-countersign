<?php

declare(strict_types=1);

namespace Countersign\Ai;

use Countersign\Enums\Status;
use Countersign\Events\AgentResumed;
use Countersign\Events\AgentResumeFailed;
use Countersign\Lifecycle;
use Countersign\Models\ApprovalRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Laravel\Ai\Approvals\Decision;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Exceptions\ApprovalMismatchException;
use Throwable;

/**
 * Continues a paused conversation with the reviewers' decisions.
 */
final class ResumeAgent implements ShouldQueue
{
    use Queueable;

    /**
     * Never retried: approved actions may have run before the failure.
     */
    public int $tries = 1;

    public int $timeout;

    public function __construct(public readonly string $batchId)
    {
        $this->timeout = (int) config('countersign.resume.timeout', 300);
    }

    public function handle(AgentFactory $agents, Lifecycle $lifecycle): void
    {
        $requests = $this->requests();

        $decisions = $requests->mapWithKeys(fn (ApprovalRequest $request): array => [
            (string) $request->tool_call_id => $this->decisionFor($request),
        ]);

        try {
            $response = $agents->make($requests->firstOrFail())->prompt(Decisions::from($decisions->all()));
        } catch (ApprovalMismatchException) {
            // The user kept chatting instead of waiting, so the paused calls no longer exist...
            $requests->each(fn (ApprovalRequest $request) => $lifecycle->cancel($request, 'The conversation moved on before a decision was made.'));

            return;
        }

        event(new AgentResumed($this->requests(), $response));
    }

    public function failed(?Throwable $exception): void
    {
        event(new AgentResumeFailed($this->requests(), $exception));
    }

    private function decisionFor(ApprovalRequest $request): Decision
    {
        // Always give the model a reason: a bare rejection would end its turn without a reply to the user...
        return match ($request->status) {
            Status::Approved => Decision::approve(),
            Status::Rejected => Decision::reject('A reviewer rejected this action, so it was not performed. Reason: '.$request->outcomeReason()),
            Status::Expired => Decision::reject('This action was not performed because nobody approved it in time.'),
            default => Decision::reject('This action was not performed because its approval request is no longer open.'),
        };
    }

    /**
     * @return Collection<int, ApprovalRequest>
     */
    private function requests(): Collection
    {
        return ApprovalRequest::query()->where('batch_id', $this->batchId)->orderBy('id')->get()->toBase();
    }
}

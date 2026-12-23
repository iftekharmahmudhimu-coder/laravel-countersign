<?php

declare(strict_types=1);

namespace Countersign;

use Countersign\Ai\ResumeAgent;
use Countersign\Enums\Status;
use Countersign\Events\BatchSettled;
use Countersign\Models\ApprovalRequest;
use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * An agent can pause on several calls in one turn, and continues only when all of them are decided.
 */
final readonly class Batches
{
    public function __construct(private Dispatcher $events, private Bus $bus) {}

    public function settle(string $batchId): void
    {
        if (ApprovalRequest::query()->where('batch_id', $batchId)->where('status', Status::Pending)->exists()) {
            return;
        }

        // Only the process that sets this first goes on to resume the agent...
        $claimed = ApprovalRequest::query()->where('batch_id', $batchId)->whereNull('settled_at')->update(['settled_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        $requests = ApprovalRequest::query()->where('batch_id', $batchId)->orderBy('id')->get()->toBase();

        $this->events->dispatch(new BatchSettled($requests));

        if (config('countersign.resume.enabled', true)) {
            $this->resume($batchId);
        }
    }

    /**
     * Continue the agent's conversation in a queued job. Returns false when there is nothing to continue.
     */
    public function resume(string $batchId): bool
    {
        $requests = ApprovalRequest::query()->where('batch_id', $batchId)->get();

        $first = $requests->first();

        if ($first?->agent === null || $first->conversation_id === null
            || $requests->contains(fn (ApprovalRequest $request): bool => $request->isPending())
            || $requests->every(fn (ApprovalRequest $request): bool => $request->status === Status::Cancelled)) {
            return false;
        }

        $this->bus->dispatch(
            (new ResumeAgent($batchId))
                ->onConnection(config('countersign.resume.connection'))
                ->onQueue(config('countersign.resume.queue'))
        );

        return true;
    }
}

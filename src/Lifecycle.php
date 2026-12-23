<?php

declare(strict_types=1);

namespace Countersign;

use Closure;
use Countersign\Enums\EntryType;
use Countersign\Enums\Status;
use Countersign\Events\ActionBlocked;
use Countersign\Events\ActionExecuted;
use Countersign\Events\ActionFailed;
use Countersign\Events\ApprovalCancelled;
use Countersign\Events\ApprovalEscalated;
use Countersign\Events\ApprovalExpired;
use Countersign\Events\ApprovalGranted;
use Countersign\Events\ApprovalRejected;
use Countersign\Events\ApprovalRequested;
use Countersign\Events\ApprovalSigned;
use Countersign\Events\StageCompleted;
use Countersign\Exceptions\ActionNotAuthorized;
use Countersign\Exceptions\ReviewNotAllowed;
use Countersign\Ledger\Evidence;
use Countersign\Ledger\Ledger;
use Countersign\Ledger\Signer;
use Countersign\Models\ApprovalRequest;
use Countersign\Support\Actor;
use Generator;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

/**
 * Every change to an approval request happens here, inside a transaction that also writes the ledger.
 */
final readonly class Lifecycle
{
    public function __construct(
        private Ledger $ledger,
        private Evidence $evidence,
        private Signer $signer,
        private Batches $batches,
        private Gate $gate,
        private Dispatcher $events,
    ) {}

    /**
     * Open a request, or return the one already open for the same fingerprint.
     *
     * @param  array{batch_id: string, source: string, agent?: ?string, conversation_id?: ?string, tool_call_id?: ?string}  $origin
     */
    public function open(ProposedAction $action, Requirement $requirement, string $fingerprint, ?Actor $requester, array $origin): ApprovalRequest
    {
        $now = now()->toImmutable();
        $stages = array_map(fn (Stage $stage): array => $stage->toArray(), $requirement->stages);
        $actionHash = $this->signer->sign(Signer::actionPayload($action));

        $create = function () use ($action, $requirement, $fingerprint, $requester, $origin, $now, $stages, $actionHash): ApprovalRequest {
            $request = ApprovalRequest::query()->create([
                ...$origin,
                'tool' => $action->tool,
                'tool_class' => $action->toolClass,
                'arguments' => $action->arguments,
                'summary' => $requirement->summary,
                'reason' => $requirement->reason,
                'concealed' => $requirement->concealed,
                'fingerprint' => $fingerprint,
                'open_fingerprint' => $fingerprint,
                'requester_type' => $requester?->type,
                'requester_id' => $requester?->id,
                'status' => Status::Pending,
                'stages' => $stages,
                'stage' => 0,
                'escalate_to' => $requirement->escalateTo,
                'escalate_at' => $requirement->escalateAfter === null ? null : $now->add($requirement->escalateAfter),
                'expires_at' => $requirement->expiresAfter === null
                    ? $now->addMinutes((int) config('countersign.expires_after', 1440))
                    : $now->add($requirement->expiresAfter),
            ]);

            $this->ledger->append(EntryType::Requested, $request, $requester, [
                'tool' => $action->tool,
                'action_hash' => $actionHash,
                'stages' => $stages,
                'source' => $origin['source'],
                'agent' => $origin['agent'] ?? null,
            ]);

            $this->announce(new ApprovalRequested($request));

            return $request;
        };

        try {
            return $this->ledger->connection()->transaction($create, Ledger::ATTEMPTS);
        } catch (UniqueConstraintViolationException $exception) {
            return ApprovalRequest::query()->where('open_fingerprint', $fingerprint)->first() ?? throw $exception;
        }
    }

    /**
     * Sign the current stage as the given reviewer.
     *
     * @throws ReviewNotAllowed
     */
    public function approve(ApprovalRequest $request, Authenticatable $reviewer, ?string $note = null): ApprovalRequest
    {
        $this->expireIfOverdue($request);

        return $this->locked($request, function (ApprovalRequest $request) use ($reviewer, $note): void {
            $this->denyUnlessAllowed($this->signingObjection($request, $reviewer));

            $actor = $this->actor($reviewer);
            $stage = $request->currentStage();

            $this->ledger->append(EntryType::Signed, $request, $actor, array_filter([
                'stage' => $request->stage,
                'as' => $this->abilityHeldBy($request, $reviewer),
                'note' => $this->clean($note),
            ], fn (mixed $value): bool => $value !== null));

            $request->unsetRelation('entries');
            $this->announce(new ApprovalSigned($request, $actor));

            if ($request->signatures($request->stage)->count() < $stage->count) {
                return;
            }

            if (isset($request->stages[$request->stage + 1])) {
                $request->update(['stage' => $request->stage + 1]);
                $this->announce(new StageCompleted($request));

                return;
            }

            $validUntil = now()->toImmutable()->utc()->addMinutes(max(1, (int) config('countersign.grant_lifetime', 60)));

            $this->move($request, EntryType::Granted, data: ['valid_until' => $validUntil->toIso8601ZuluString()], attributes: ['expires_at' => $validUntil]);
            $this->announce(new ApprovalGranted($request));
        });
    }

    /**
     * Reject the action. One rejection is final, whatever has been signed so far.
     *
     * @throws ReviewNotAllowed
     */
    public function reject(ApprovalRequest $request, Authenticatable $reviewer, string $reason): ApprovalRequest
    {
        $this->expireIfOverdue($request);

        return $this->locked($request, function (ApprovalRequest $request) use ($reviewer, $reason): void {
            $this->denyUnlessAllowed($this->reviewObjection($request, $reviewer));
            $this->denyUnlessAllowed($this->clean($reason) === null ? 'Give a reason for the rejection.' : null);

            $this->move($request, EntryType::Rejected, $this->actor($reviewer), ['reason' => $this->clean($reason)]);
            $this->announce(new ApprovalRejected($request));
        });
    }

    /**
     * Withdraw an open request, or revoke an approval that has not been used yet.
     */
    public function cancel(ApprovalRequest $request, string $reason, ?Authenticatable $by = null): ApprovalRequest
    {
        return $this->locked($request, function (ApprovalRequest $request) use ($reason, $by): void {
            if (! $request->status->isOpen()) {
                return;
            }

            $this->move($request, EntryType::Cancelled, Actor::from($by), ['reason' => $reason]);
            $this->announce(new ApprovalCancelled($request));
        });
    }

    /**
     * Expire a request whose deadline has passed. Covers both unfinished approvals and unused ones.
     */
    public function expireIfOverdue(ApprovalRequest $request): ApprovalRequest
    {
        return $this->locked($request, function (ApprovalRequest $request): void {
            if (! $request->status->isOpen() || $request->expires_at === null || $request->expires_at->isFuture()) {
                return;
            }

            $this->move($request, EntryType::Expired, data: [
                'reason' => $request->isPending() ? 'Nobody finished approving it in time.' : 'The approval was not used in time.',
            ]);
            $this->announce(new ApprovalExpired($request));
        });
    }

    public function escalateIfDue(ApprovalRequest $request): ApprovalRequest
    {
        return $this->locked($request, function (ApprovalRequest $request): void {
            if (! $request->isPending() || $request->isOverdue() || $request->escalated_at !== null
                || $request->escalate_to === null || $request->escalate_at === null || $request->escalate_at->isFuture()) {
                return;
            }

            $this->ledger->append(EntryType::Escalated, $request, data: ['to' => $request->escalate_to]);
            $request->update(['escalated_at' => now()]);
            $this->announce(new ApprovalEscalated($request));
        });
    }

    /**
     * Run an approved action, at most once.
     *
     * If the process dies while the action is running, the request stays "executing" and is never retried
     * automatically, because nobody can know whether the action took effect.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @param  (Closure(mixed): bool)|null  $isFailure
     * @return TResult
     *
     * @throws ActionNotAuthorized
     */
    public function execute(ApprovalRequest $request, ProposedAction $action, Closure $callback, ?Closure $isFailure = null): mixed
    {
        try {
            $this->locked($request, function (ApprovalRequest $request) use ($action): void {
                $this->ledger->lock();

                $objection = $this->evidence->objection($request, $action)
                    ?? ($request->status === Status::Approved ? null : 'it is not in an approved state.');

                if ($objection !== null) {
                    throw new ActionNotAuthorized($objection);
                }

                $this->move($request, EntryType::ExecutionStarted);
            });
        } catch (ActionNotAuthorized $exception) {
            // A ledger that cannot be written must not hide why the action was stopped...
            rescue(fn () => $this->recordBlocked($action, $exception->reason, $request));

            throw $exception;
        }

        try {
            $result = $callback();
        } catch (Throwable $exception) {
            $this->finish($request, EntryType::Failed, $exception);

            throw $exception;
        }

        if ($result instanceof Generator) {
            /** @var Generator<mixed, mixed, mixed, mixed> $result */
            return $this->finishAfterStreaming($request, $result, $isFailure); // @phpstan-ignore return.type (a generator in, an equivalent generator out)
        }

        $this->finish($request, $isFailure !== null && $isFailure($result) ? EntryType::Failed : EntryType::Executed);

        return $result;
    }

    /**
     * Record the outcome of an approved call that this package does not guard, but that was paused in the same turn.
     */
    public function recordOutcome(ApprovalRequest $request, bool $failed): ApprovalRequest
    {
        return $this->locked($request, function (ApprovalRequest $request) use ($failed): void {
            if ($request->status === Status::Approved) {
                $this->move($request, $failed ? EntryType::Failed : EntryType::Executed);
                $this->announce($failed ? new ActionFailed($request) : new ActionExecuted($request));
            }
        });
    }

    public function recordBlocked(ProposedAction $action, string $reason, ?ApprovalRequest $request = null): void
    {
        $this->ledger->append(EntryType::Blocked, $request, data: ['tool' => $action->tool, 'reason' => $reason]);

        $this->announce(new ActionBlocked($action, $reason, $request));
    }

    /**
     * Explain why this person may not sign right now, or return null when they may.
     */
    public function signingObjection(ApprovalRequest $request, Authenticatable $reviewer): ?string
    {
        if (($objection = $this->reviewObjection($request, $reviewer)) !== null) {
            return $objection;
        }

        $actor = $this->actor($reviewer);

        return $request->signatures()->contains(fn ($entry): bool => $actor->is($entry->actor()))
            ? 'You have already signed this request. Someone else needs to sign next.'
            : null;
    }

    /**
     * Explain why this person may neither sign nor reject right now, or return null when they may.
     */
    public function reviewObjection(ApprovalRequest $request, Authenticatable $reviewer): ?string
    {
        if (! $request->isPending()) {
            return 'This request is no longer waiting for approval.';
        }

        if ($request->isOverdue()) {
            return 'This request has expired.';
        }

        if ($this->actor($reviewer)->is($request->requester())) {
            return 'You cannot review an action you requested yourself.';
        }

        return $this->abilityHeldBy($request, $reviewer) === null
            ? 'You do not have permission to review this request.'
            : null;
    }

    private function abilityHeldBy(ApprovalRequest $request, Authenticatable $reviewer): ?string
    {
        $gate = $this->gate->forUser($reviewer);

        foreach ($request->signingAbilities() as $ability) {
            if ($gate->allows($ability, $request)) {
                return $ability;
            }
        }

        return null;
    }

    private function denyUnlessAllowed(?string $objection): void
    {
        if ($objection !== null) {
            throw new ReviewNotAllowed($objection);
        }
    }

    private function actor(Authenticatable $person): Actor
    {
        return Actor::from($person) ?? throw new ReviewNotAllowed('Reviewers must be identifiable.');
    }

    /**
     * Run a change against a freshly locked copy of the request, then bring the caller's copy up to date.
     *
     * @param  Closure(ApprovalRequest): void  $change
     */
    private function locked(ApprovalRequest $request, Closure $change): ApprovalRequest
    {
        $fresh = $this->ledger->connection()->transaction(function () use ($request, $change): ApprovalRequest {
            /** @var ApprovalRequest $fresh */
            $fresh = ApprovalRequest::query()->lockForUpdate()->findOrFail($request->getKey());

            $change($fresh);

            return $fresh;
        }, Ledger::ATTEMPTS);

        $request->setRawAttributes($fresh->getAttributes(), sync: true);
        $request->unsetRelation('entries');

        return $request;
    }

    /**
     * Write the ledger entry and move the row to the matching status, together.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $attributes
     */
    private function move(ApprovalRequest $request, EntryType $type, ?Actor $actor = null, array $data = [], array $attributes = []): void
    {
        $status = $type->resultingStatus();

        $this->ledger->append($type, $request, $actor, $data);

        $wasPending = $request->isPending();

        $request->update([
            ...$attributes,
            'status' => $status,
            'open_fingerprint' => $status?->isOpen() ? $request->open_fingerprint : null,
            'decided_at' => $wasPending ? now() : $request->decided_at,
        ]);

        $request->unsetRelation('entries');

        if ($wasPending) {
            $batchId = $request->batch_id;

            // After the commit, so that two reviewers deciding the last two requests at once cannot both see the other as undecided...
            $this->ledger->connection()->afterCommit(fn () => $this->batches->settle($batchId)); // @phpstan-ignore method.notFound
        }
    }

    private function finish(ApprovalRequest $request, EntryType $type, ?Throwable $exception = null): void
    {
        // The action has already happened, so a failure to record it must not look like a failure of the action...
        rescue(fn () => $this->locked($request, function (ApprovalRequest $request) use ($type, $exception): void {
            if ($request->status !== Status::Executing) {
                return;
            }

            $this->move($request, $type, data: $exception === null ? [] : ['exception' => $exception::class]);
            $this->announce($type === EntryType::Failed ? new ActionFailed($request, $exception) : new ActionExecuted($request));
        }));
    }

    /**
     * @param  Generator<mixed, mixed, mixed, mixed>  $results
     * @param  (Closure(mixed): bool)|null  $isFailure
     * @return Generator<mixed, mixed, mixed, mixed>
     */
    private function finishAfterStreaming(ApprovalRequest $request, Generator $results, ?Closure $isFailure): Generator
    {
        $failed = false;

        try {
            foreach ($results as $key => $result) {
                $failed = $failed || ($isFailure !== null && $isFailure($result));

                yield $key => $result;
            }
        } catch (Throwable $exception) {
            $this->finish($request, EntryType::Failed, $exception);

            throw $exception;
        }

        $this->finish($request, $failed ? EntryType::Failed : EntryType::Executed);

        return $results->getReturn();
    }

    /**
     * Dispatch an event once the change it describes is committed.
     */
    private function announce(object $event): void
    {
        $this->ledger->connection()->afterCommit(fn () => $this->events->dispatch($event)); // @phpstan-ignore method.notFound
    }

    private function clean(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, 2000);
    }
}

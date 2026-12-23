<?php

declare(strict_types=1);

namespace Countersign\Ledger;

use Carbon\CarbonImmutable;
use Countersign\Enums\EntryType;
use Countersign\Models\ApprovalRequest;
use Countersign\Models\LedgerEntry;
use Countersign\ProposedAction;
use Illuminate\Support\Collection;

/**
 * Decides from signed ledger entries alone whether an action may run.
 */
final readonly class Evidence
{
    public function __construct(private Ledger $ledger, private Signer $signer) {}

    /**
     * Explain why the action may not run, or return null when it is fully authorized.
     */
    public function objection(ApprovalRequest $request, ProposedAction $action): ?string
    {
        /** @var Collection<int, LedgerEntry> $entries */
        $entries = LedgerEntry::query()->where('request_id', $request->id)->orderBy('sequence')->get()->toBase();

        if ($entries->contains(fn (LedgerEntry $entry): bool => ! $this->ledger->isAuthentic($entry))) {
            return 'its approval record failed an integrity check.';
        }

        $requested = $entries->first();

        if ($requested === null || $requested->type !== EntryType::Requested) {
            return 'there is no authentic record of an approval request.';
        }

        // Without this, deleting the "already used" entry would let an approval be used twice...
        if (! $this->ledger->isCompleteSince($requested)) {
            return 'entries are missing from the approval ledger.';
        }

        $terms = $requested->details();

        if (! $this->signer->verify(Signer::actionPayload($action), (string) ($terms['action_hash'] ?? ''))) {
            return 'the arguments differ from the ones that were submitted for approval.';
        }

        foreach ($entries as $entry) {
            $ended = match ($entry->type) {
                EntryType::Rejected => 'it was rejected.',
                EntryType::Cancelled => 'the approval request was cancelled.',
                EntryType::Expired => 'the approval expired.',
                EntryType::ExecutionStarted => 'this approval has already been used.',
                default => null,
            };

            if ($ended !== null) {
                return $ended;
            }
        }

        if (! $this->isFullySigned($requested, $entries)) {
            return 'it has not been approved.';
        }

        $granted = $entries->first(fn (LedgerEntry $entry): bool => $entry->type === EntryType::Granted);

        if ($granted === null) {
            return 'it has not been approved.';
        }

        return CarbonImmutable::parse((string) ($granted->details()['valid_until'] ?? 'yesterday'))->isPast()
            ? 'the approval expired before it was used.'
            : null;
    }

    /**
     * @param  Collection<int, LedgerEntry>  $entries
     */
    private function isFullySigned(LedgerEntry $requested, Collection $entries): bool
    {
        $stages = $requested->details()['stages'] ?? null;

        if (! is_array($stages) || $stages === []) {
            return false;
        }

        // The first signature by each person counts, and the requester's never does...
        $signatures = $entries
            ->filter(fn (LedgerEntry $entry): bool => $entry->type === EntryType::Signed && $entry->actor() !== null)
            ->reject(fn (LedgerEntry $entry): bool => $entry->actor()?->is($requested->actor()) ?? true)
            ->unique(fn (LedgerEntry $entry): string => $entry->actor_type.'|'.$entry->actor_id);

        foreach ($stages as $index => $stage) {
            $signed = $signatures->filter(fn (LedgerEntry $entry): bool => ($entry->details()['stage'] ?? null) === $index)->count();

            if ($signed < max(1, (int) ($stage['count'] ?? PHP_INT_MAX))) {
                return false;
            }
        }

        return true;
    }
}

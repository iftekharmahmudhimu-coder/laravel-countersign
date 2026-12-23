<?php

declare(strict_types=1);

namespace Countersign\Ledger;

use Countersign\Enums\EntryType;
use Countersign\Enums\Status;
use Countersign\Models\ApprovalRequest;
use Countersign\Models\LedgerEntry;
use Countersign\ProposedAction;
use Throwable;

/**
 * Checks every signature and link in the ledger, and that request rows still agree with it.
 */
final readonly class Verifier
{
    private const MAX_PROBLEMS = 100;

    public function __construct(private Ledger $ledger, private Signer $signer) {}

    /**
     * @param  ?string  $anchor  A "sequence:hash" value from an earlier check, kept outside the database.
     */
    public function verify(?string $anchor = null): Verification
    {
        // Read the head first, so that entries appended while this runs are not mistaken for problems...
        $head = $this->ledger->head();

        $problems = [];
        $expected = 1;
        $previous = Ledger::GENESIS;
        $anchorSeen = $anchor === null || $anchor === '0:'.Ledger::GENESIS;

        /** @var array<string, array{status: Status, action_hash: string}> $requests */
        $requests = [];

        foreach (LedgerEntry::query()->where('sequence', '<=', $head->sequence)->lazyById(500, 'sequence') as $entry) {
            if ($entry->sequence !== $expected) {
                $problems[] = "Entries are missing before #{$entry->sequence} (expected #{$expected}).";
            } elseif (! hash_equals($previous, $entry->previous_hash)) {
                $problems[] = "Entry #{$entry->sequence} does not follow the entry before it.";
            }

            if (! $this->ledger->isAuthentic($entry)) {
                $problems[] = "Entry #{$entry->sequence} was changed or was not written by this application.";
            }

            $anchorSeen = $anchorSeen || hash_equals($anchor ?? '', $entry->sequence.':'.$entry->hash);

            if ($entry->request_id !== null) {
                if ($entry->type === EntryType::Requested) {
                    $requests[$entry->request_id]['action_hash'] = (string) ($entry->details()['action_hash'] ?? '');
                }

                if (($status = $entry->type->resultingStatus()) !== null) {
                    $requests[$entry->request_id]['status'] = $status;
                }
            }

            $expected = $entry->sequence + 1;
            $previous = $entry->hash;

            if (count($problems) >= self::MAX_PROBLEMS) {
                return $this->result($head, [...$problems, 'Stopped after '.self::MAX_PROBLEMS.' problems.']);
            }
        }

        if ($expected - 1 !== $head->sequence || ! hash_equals($head->hash, $previous)) {
            $problems[] = 'The most recent entries were removed.';
        }

        if (! $anchorSeen) {
            $problems[] = 'The ledger does not contain the anchor you supplied. It was rewound or replaced.';
        }

        return $this->result($head, [...$problems, ...$this->requestProblems($requests, $head->sequence)]);
    }

    /**
     * @param  array<string, array{status?: Status, action_hash?: string}>  $requests
     * @return list<string>
     */
    private function requestProblems(array $requests, int $checkedTo): array
    {
        $problems = [];

        foreach (ApprovalRequest::query()->lazyById(200) as $request) {
            $recorded = $requests[$request->id] ?? null;
            unset($requests[$request->id]);

            // Requests that changed while this was running are checked next time...
            if (LedgerEntry::query()->where('request_id', $request->id)->where('sequence', '>', $checkedTo)->exists()) {
                continue;
            }

            if (! isset($recorded['status'], $recorded['action_hash'])) {
                $problems[] = "Request {$request->id} has no ledger record.";

                continue;
            }

            if ($recorded['status'] !== $request->status) {
                $problems[] = "Request {$request->id} says \"{$request->status->value}\" but the ledger says \"{$recorded['status']->value}\".";
            }

            if (! $this->argumentsMatch($request, $recorded['action_hash'])) {
                $problems[] = "The stored arguments of request {$request->id} were changed.";
            }
        }

        foreach (array_keys($requests) as $id) {
            $problems[] = "Request {$id} is in the ledger but was deleted.";
        }

        return $problems;
    }

    private function argumentsMatch(ApprovalRequest $request, string $hash): bool
    {
        try {
            $action = new ProposedAction($request->tool, $request->arguments, $request->tool_class);
        } catch (Throwable) {
            return false;
        }

        return $this->signer->verify(Signer::actionPayload($action), $hash);
    }

    /**
     * @param  object{sequence: int, hash: string}  $head
     * @param  list<string>  $problems
     */
    private function result(object $head, array $problems): Verification
    {
        return new Verification($head->sequence, $head->sequence.':'.$head->hash, $problems);
    }
}

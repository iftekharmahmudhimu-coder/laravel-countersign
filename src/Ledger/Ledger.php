<?php

declare(strict_types=1);

namespace Countersign\Ledger;

use Countersign\Enums\EntryType;
use Countersign\Models\ApprovalRequest;
use Countersign\Models\LedgerEntry;
use Countersign\Support\Actor;
use Countersign\Support\Canonical;
use Illuminate\Database\ConnectionInterface;

/**
 * An append-only log in which every entry is signed and includes the previous entry's signature.
 */
final readonly class Ledger
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * How often a transaction is tried when the database reports a deadlock.
     */
    public const ATTEMPTS = 5;

    public function __construct(private Signer $signer) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function append(EntryType $type, ?ApprovalRequest $request, ?Actor $actor = null, array $data = []): LedgerEntry
    {
        return $this->connection()->transaction(function () use ($type, $request, $actor, $data): LedgerEntry {
            $head = $this->lock();

            $entry = new LedgerEntry([
                'sequence' => $head->sequence + 1,
                'request_id' => $request?->id,
                'type' => $type,
                'actor_type' => $actor?->type,
                'actor_id' => $actor?->id,
                'data' => Canonical::json($data),
                'recorded_at' => now()->toImmutable()->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'previous_hash' => $head->hash,
            ]);

            $entry->hash = $this->signer->sign(self::payload($entry));
            $entry->save();

            $this->connection()->table('countersign_ledger_head')->where('id', 1)->update([
                'sequence' => $entry->sequence,
                'hash' => $entry->hash,
            ]);

            return $entry;
        }, self::ATTEMPTS);
    }

    public function isAuthentic(LedgerEntry $entry): bool
    {
        return $this->signer->verify(self::payload($entry), $entry->hash);
    }

    /**
     * @return object{sequence: int, hash: string}
     */
    public function head(): object
    {
        $head = $this->connection()->table('countersign_ledger_head')->where('id', 1)->first();

        return (object) ['sequence' => (int) ($head->sequence ?? 0), 'hash' => (string) ($head->hash ?? self::GENESIS)];
    }

    /**
     * Whether no entry is missing between the given one and the end of the ledger. Call while holding the lock.
     */
    public function isCompleteSince(LedgerEntry $entry): bool
    {
        $head = $this->head();

        return LedgerEntry::query()->where('sequence', '>=', $entry->sequence)->count() === $head->sequence - $entry->sequence + 1
            && LedgerEntry::query()->whereKey($head->sequence)->value('hash') === $head->hash;
    }

    public function connection(): ConnectionInterface
    {
        return (new LedgerEntry)->getConnection();
    }

    /**
     * Lock the ledger until the surrounding transaction ends.
     *
     * Writers queue up on this one row, so two entries can never claim the same place in the chain. Always
     * lock the request row first, then the ledger, so that writers cannot deadlock.
     *
     * @return object{sequence: int, hash: string}
     */
    public function lock(): object
    {
        $table = fn () => $this->connection()->table('countersign_ledger_head');

        // Normally created by the migration. An upsert takes the row lock straight away, so simultaneous first writers cannot deadlock...
        if (! $table()->where('id', 1)->exists()) {
            $table()->upsert([['id' => 1, 'sequence' => 0, 'hash' => self::GENESIS]], ['id'], ['id']);
        }

        $head = $table()->where('id', 1)->lockForUpdate()->first();

        return (object) ['sequence' => (int) ($head->sequence ?? 0), 'hash' => (string) ($head->hash ?? self::GENESIS)];
    }

    private static function payload(LedgerEntry $entry): string
    {
        return 'entry:'.Canonical::json([
            $entry->sequence,
            $entry->previous_hash,
            $entry->request_id,
            $entry->type->value,
            $entry->actor_type,
            $entry->actor_id,
            $entry->data,
            $entry->recorded_at,
        ]);
    }
}

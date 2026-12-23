<?php

declare(strict_types=1);

namespace Countersign\Models;

use Countersign\Enums\EntryType;
use Countersign\Exceptions\CountersignException;
use Countersign\Support\Actor;
use Illuminate\Database\Eloquent\Model;

/**
 * One signed, append-only line in the audit ledger.
 *
 * @property int $sequence
 * @property ?string $request_id
 * @property EntryType $type
 * @property ?string $actor_type
 * @property ?string $actor_id
 * @property string $data
 * @property string $recorded_at
 * @property string $previous_hash
 * @property string $hash
 */
final class LedgerEntry extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'countersign_ledger';

    protected $primaryKey = 'sequence';

    protected $guarded = [];

    protected $casts = [
        'sequence' => 'integer',
        'type' => EntryType::class,
    ];

    protected static function booted(): void
    {
        self::updating(fn () => throw new CountersignException('Ledger entries cannot be changed.'));
        self::deleting(fn () => throw new CountersignException('Ledger entries cannot be deleted.'));
    }

    public function getConnectionName(): ?string
    {
        return config('countersign.connection') ?? parent::getConnectionName();
    }

    /**
     * @return array<string, mixed>
     */
    public function details(): array
    {
        return (array) json_decode($this->data, true);
    }

    public function actor(): ?Actor
    {
        return $this->actor_type === null || $this->actor_id === null
            ? null
            : new Actor($this->actor_type, $this->actor_id);
    }
}

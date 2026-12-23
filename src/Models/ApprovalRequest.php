<?php

declare(strict_types=1);

namespace Countersign\Models;

use Carbon\CarbonImmutable;
use Countersign\Enums\EntryType;
use Countersign\Enums\Status;
use Countersign\Stage;
use Countersign\Support\Actor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An action waiting for, or decided by, human reviewers.
 *
 * This row drives the workflow and the review pages. It is not what authorizes execution: that is
 * re-derived from the signed ledger, so editing this row cannot get an action approved.
 *
 * @property string $id
 * @property string $batch_id
 * @property string $source
 * @property string $tool
 * @property ?string $tool_class
 * @property ?string $summary
 * @property ?string $reason
 * @property array<string, mixed> $arguments
 * @property list<string> $concealed
 * @property string $fingerprint
 * @property ?string $open_fingerprint
 * @property ?string $agent
 * @property ?string $conversation_id
 * @property ?string $tool_call_id
 * @property ?string $requester_type
 * @property ?string $requester_id
 * @property Status $status
 * @property list<array{ability: string, count: int}> $stages
 * @property int $stage
 * @property ?string $escalate_to
 * @property ?CarbonImmutable $escalate_at
 * @property ?CarbonImmutable $escalated_at
 * @property ?CarbonImmutable $expires_at
 * @property ?CarbonImmutable $decided_at
 * @property ?CarbonImmutable $settled_at
 * @property CarbonImmutable $created_at
 * @property-read Collection<int, LedgerEntry> $entries
 */
final class ApprovalRequest extends Model
{
    use HasUuids;

    protected $table = 'countersign_requests';

    protected $guarded = [];

    protected $casts = [
        'summary' => 'encrypted',
        'arguments' => 'encrypted:array',
        'concealed' => 'array',
        'stages' => 'array',
        'stage' => 'integer',
        'status' => Status::class,
        'escalate_at' => 'immutable_datetime',
        'escalated_at' => 'immutable_datetime',
        'expires_at' => 'immutable_datetime',
        'decided_at' => 'immutable_datetime',
        'settled_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('countersign.connection') ?? parent::getConnectionName();
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'request_id')->orderBy('sequence');
    }

    public function requester(): ?Actor
    {
        return $this->requester_type === null || $this->requester_id === null
            ? null
            : new Actor($this->requester_type, $this->requester_id);
    }

    public function currentStage(): Stage
    {
        return Stage::fromArray($this->stages[$this->stage]);
    }

    /**
     * The Gate abilities that may sign right now: the current stage's, plus the escalation ability once escalated.
     *
     * @return list<string>
     */
    public function signingAbilities(): array
    {
        return array_values(array_unique(array_filter([
            $this->currentStage()->ability,
            $this->escalated_at === null ? null : $this->escalate_to,
        ])));
    }

    /**
     * @return Collection<int, LedgerEntry>
     */
    public function signatures(?int $stage = null): Collection
    {
        return $this->entries->filter(fn (LedgerEntry $entry): bool => $entry->type === EntryType::Signed
            && ($stage === null || ($entry->details()['stage'] ?? null) === $stage));
    }

    public function isPending(): bool
    {
        return $this->status === Status::Pending;
    }

    public function isOverdue(): bool
    {
        return $this->isPending() && $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * The reviewer's or system's explanation for how the request ended.
     */
    public function outcomeReason(): ?string
    {
        $entry = $this->entries->last(fn (LedgerEntry $entry): bool => in_array(
            $entry->type, [EntryType::Rejected, EntryType::Cancelled, EntryType::Expired], true,
        ));

        $reason = $entry?->details()['reason'] ?? null;

        return is_string($reason) ? $reason : null;
    }
}

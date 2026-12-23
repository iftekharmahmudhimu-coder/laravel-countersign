<?php

declare(strict_types=1);

namespace Countersign\Enums;

enum Status: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
    case Executing = 'executing';
    case Executed = 'executed';
    case Failed = 'failed';

    /**
     * Whether the request can still lead to the action being executed.
     */
    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::Approved;
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Awaiting signatures',
            self::Approved => 'Approved, not yet run',
            self::Rejected => 'Rejected',
            self::Expired => 'Expired',
            self::Cancelled => 'Cancelled',
            self::Executing => 'Running, outcome not recorded yet',
            self::Executed => 'Approved and run',
            self::Failed => 'Approved, but the action failed',
        };
    }
}

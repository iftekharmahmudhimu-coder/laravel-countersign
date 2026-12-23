<?php

declare(strict_types=1);

namespace Countersign\Enums;

enum EntryType: string
{
    case Requested = 'requested';
    case Signed = 'signed';
    case Escalated = 'escalated';
    case Granted = 'granted';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
    case ExecutionStarted = 'execution_started';
    case Executed = 'executed';
    case Failed = 'failed';
    case Blocked = 'blocked';

    /**
     * The request status this entry moves a request to, if it moves it at all.
     */
    public function resultingStatus(): ?Status
    {
        return match ($this) {
            self::Requested => Status::Pending,
            self::Granted => Status::Approved,
            self::Rejected => Status::Rejected,
            self::Expired => Status::Expired,
            self::Cancelled => Status::Cancelled,
            self::ExecutionStarted => Status::Executing,
            self::Executed => Status::Executed,
            self::Failed => Status::Failed,
            self::Signed, self::Escalated, self::Blocked => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Requested => 'Requested',
            self::Signed => 'Signed',
            self::Escalated => 'Escalated',
            self::Granted => 'Approval granted',
            self::Rejected => 'Rejected',
            self::Expired => 'Expired',
            self::Cancelled => 'Cancelled',
            self::ExecutionStarted => 'Action started',
            self::Executed => 'Action completed',
            self::Failed => 'Action failed',
            self::Blocked => 'Unapproved attempt blocked',
        };
    }
}

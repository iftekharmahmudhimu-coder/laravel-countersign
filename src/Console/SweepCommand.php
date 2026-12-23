<?php

declare(strict_types=1);

namespace Countersign\Console;

use Countersign\Enums\Status;
use Countersign\Lifecycle;
use Countersign\Models\ApprovalRequest;
use Illuminate\Console\Command;

final class SweepCommand extends Command
{
    protected $signature = 'countersign:sweep';

    protected $description = 'Expire approval requests that ran out of time and escalate those that waited too long';

    public function handle(Lifecycle $lifecycle): int
    {
        $expired = $escalated = 0;

        $overdue = ApprovalRequest::query()
            ->whereIn('status', [Status::Pending, Status::Approved])
            ->where('expires_at', '<=', now());

        foreach ($overdue->lazyById(100) as $request) {
            // One broken request must not stop the others...
            $expired += (int) rescue(fn (): bool => $lifecycle->expireIfOverdue($request)->status === Status::Expired, false);
        }

        $waiting = ApprovalRequest::query()
            ->where('status', Status::Pending)
            ->whereNull('escalated_at')
            ->where('escalate_at', '<=', now());

        foreach ($waiting->lazyById(100) as $request) {
            $escalated += (int) rescue(fn (): bool => $lifecycle->escalateIfDue($request)->escalated_at !== null, false);
        }

        $this->components->info("Expired {$expired}, escalated {$escalated}.");

        return self::SUCCESS;
    }
}

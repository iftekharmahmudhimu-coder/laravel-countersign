<?php

declare(strict_types=1);

namespace Countersign\Console;

use Countersign\Batches;
use Countersign\Models\ApprovalRequest;
use Illuminate\Console\Command;

final class ResumeCommand extends Command
{
    protected $signature = 'countersign:resume {request : The ID of any approval request from the paused turn}';

    protected $description = 'Queue a decided agent conversation to continue, for example after a queue failure';

    public function handle(Batches $batches): int
    {
        $request = ApprovalRequest::query()->whereKey($this->argument('request'))->first();

        if ($request === null) {
            $this->components->error('There is no such approval request.');

            return self::FAILURE;
        }

        if (! $batches->resume($request->batch_id)) {
            $this->components->error('There is nothing to resume: a request is still undecided, was cancelled, or does not belong to an agent conversation.');

            return self::FAILURE;
        }

        $this->components->info('Queued. Actions that already ran will not run again.');

        return self::SUCCESS;
    }
}

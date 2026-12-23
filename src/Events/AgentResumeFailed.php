<?php

declare(strict_types=1);

namespace Countersign\Events;

use Countersign\Models\ApprovalRequest;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The agent could not continue. Check each request's status: approved actions may already have run.
 */
final readonly class AgentResumeFailed
{
    /**
     * @param  Collection<int, ApprovalRequest>  $requests
     */
    public function __construct(public Collection $requests, public ?Throwable $exception) {}
}

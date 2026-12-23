<?php

declare(strict_types=1);

namespace Countersign\Events;

use Countersign\Models\ApprovalRequest;
use Illuminate\Support\Collection;
use Laravel\Ai\Responses\AgentResponse;

/**
 * The agent continued after a decision. Use this to show its reply to the user.
 */
final readonly class AgentResumed
{
    /**
     * @param  Collection<int, ApprovalRequest>  $requests
     */
    public function __construct(public Collection $requests, public AgentResponse $response) {}
}

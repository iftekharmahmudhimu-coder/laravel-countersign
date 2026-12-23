<?php

declare(strict_types=1);

namespace Countersign\Tests\Fixtures;

use Countersign\Facades\Countersign;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

final class SupportAgent implements Agent, Conversational, HasTools
{
    use Promptable, RemembersConversations;

    public function instructions(): string
    {
        return 'Help customers.';
    }

    public function tools(): iterable
    {
        return [Countersign::tool(new RefundOrder, RefundPolicy::class), new CloseTicket];
    }
}

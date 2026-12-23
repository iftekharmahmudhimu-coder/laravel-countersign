<?php

declare(strict_types=1);

namespace Countersign\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/** Uses Laravel's own approval feature and is not guarded. */
final class CloseTicket implements Approvable, Tool
{
    use InteractsWithApprovals;

    public function description(): string
    {
        return 'Close a ticket.';
    }

    public function handle(Request $request): string
    {
        return 'Closed.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}

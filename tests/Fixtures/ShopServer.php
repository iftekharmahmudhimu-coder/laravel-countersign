<?php

declare(strict_types=1);

namespace Countersign\Tests\Fixtures;

use Countersign\Facades\Countersign;
use Laravel\Mcp\Server;

final class ShopServer extends Server
{
    protected function boot(): void
    {
        $this->tools = [self::refund()];
    }

    public static function refund(): Server\Tool
    {
        return Countersign::mcp(new RefundMcpTool, RefundPolicy::class);
    }
}

<?php

declare(strict_types=1);

namespace Countersign\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

final class RefundMcpTool extends Tool
{
    protected string $name = 'refund-order';

    protected string $description = 'Refund an order.';

    public function schema(JsonSchema $schema): array
    {
        return ['order' => $schema->string()->required(), 'amount' => $schema->number()->required()];
    }

    public function handle(Request $request): mixed
    {
        RefundOrder::$refunds[] = $request->toArray();

        if ($request->get('stream')) {
            return (function () {
                yield Response::notification('working');
                yield Response::text('Refunded.');
            })();
        }

        return $request->get('order') === 'bad' ? Response::error('No such order.') : Response::text('Refunded.');
    }
}

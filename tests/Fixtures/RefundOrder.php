<?php

declare(strict_types=1);

namespace Countersign\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use RuntimeException;

final class RefundOrder implements Tool
{
    /** @var list<array<string, mixed>> */
    public static array $refunds = [];

    public static bool $throws = false;

    public function description(): string
    {
        return 'Refund an order.';
    }

    public function handle(Request $request): string
    {
        self::$throws && throw new RuntimeException('Gateway timeout');

        self::$refunds[] = $request->toArray();

        return 'Refunded.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['order' => $schema->string()->required(), 'amount' => $schema->number()->required()];
    }
}

<?php

declare(strict_types=1);

use Countersign\Enums\Status;
use Countersign\Facades\Countersign;
use Countersign\Models\ApprovalRequest;
use Countersign\Tests\Fixtures\RefundMcpTool;
use Countersign\Tests\Fixtures\RefundOrder;
use Countersign\Tests\Fixtures\ShopServer;

beforeEach(function (): void {
    $this->customer = $this->user('Casey');
    $this->finance = $this->user('Farah', 'finance');
    $this->call = fn (array $arguments = ['order' => 'A-1', 'amount' => 900], $as = null) => ShopServer::actingAs($as ?? $this->customer)->tool(ShopServer::refund(), $arguments);
});

it('looks exactly like the tool it guards', function (): void {
    expect(ShopServer::refund()->toArray())->toBe((new RefundMcpTool)->toArray());
});

it('runs calls the policy allows', function (): void {
    ($this->call)(['order' => 'A-1', 'amount' => 20])->assertOk()->assertSee('Refunded.');
});

it('holds a call, runs it once after approval, then asks again', function (): void {
    ($this->call)()->assertHasErrors()->assertSee('NOT been performed');
    ($this->call)()->assertHasErrors();

    $request = ApprovalRequest::sole();
    Countersign::approve($request, $this->finance);

    ($this->call)()->assertOk()->assertSee('Refunded.');
    expect(RefundOrder::$refunds)->toHaveCount(1)->and($request->refresh()->status)->toBe(Status::Executed);

    ($this->call)()->assertHasErrors();
    expect(RefundOrder::$refunds)->toHaveCount(1)->and(ApprovalRequest::count())->toBe(2);
});

it('does not let one person use an approval given to another', function (): void {
    ($this->call)();
    Countersign::approve(ApprovalRequest::sole(), $this->finance);

    ($this->call)(as: $this->user('Mallory'))->assertHasErrors();

    expect(RefundOrder::$refunds)->toBe([]);
});

it('does not apply an approval to different arguments', function (): void {
    ($this->call)();
    Countersign::approve(ApprovalRequest::sole(), $this->finance);

    ($this->call)(['order' => 'A-1', 'amount' => 901])->assertHasErrors();

    expect(RefundOrder::$refunds)->toBe([]);
});

it('does not pester reviewers right after a rejection', function (): void {
    ($this->call)();
    Countersign::reject(ApprovalRequest::sole(), $this->finance, 'Not eligible.');

    ($this->call)()->assertHasErrors()->assertSee('Not eligible.');
    expect(ApprovalRequest::count())->toBe(1);

    $this->travel(61)->minutes();
    ($this->call)();
    expect(ApprovalRequest::count())->toBe(2);
});

it('does not run on an approval that was left unused for too long', function (): void {
    ($this->call)();
    $request = ApprovalRequest::sole();
    Countersign::approve($request, $this->finance);

    $this->travel(61)->minutes();
    ($this->call)()->assertHasErrors();

    expect(RefundOrder::$refunds)->toBe([])->and($request->refresh()->status)->toBe(Status::Expired);
});

it('records tool errors and streamed results correctly', function (array $arguments, Status $status): void {
    ($this->call)($arguments);
    $request = ApprovalRequest::sole();
    Countersign::approve($request, $this->finance);
    ($this->call)($arguments);

    expect($request->refresh()->status)->toBe($status);
})->with([
    'error response' => [['order' => 'bad', 'amount' => 900], Status::Failed],
    'streamed' => [['order' => 'A-1', 'amount' => 900, 'stream' => true], Status::Executed],
]);

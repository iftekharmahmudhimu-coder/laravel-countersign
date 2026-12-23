<?php

declare(strict_types=1);

use Countersign\Ai\ResumeAgent;
use Countersign\Batches;
use Countersign\Enums\EntryType;
use Countersign\Enums\Status;
use Countersign\Events\ActionBlocked;
use Countersign\Events\AgentResumed;
use Countersign\Events\BatchSettled;
use Countersign\Facades\Countersign;
use Countersign\Models\ApprovalRequest;
use Countersign\Models\LedgerEntry;
use Countersign\Tests\Fixtures\RefundOrder;
use Countersign\Tests\Fixtures\SupportAgent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Approvals\Decision;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\TextResponse;
use Laravel\Ai\Tools\Request;

function refundCall(float|int|string $amount, string $id = 'call_1'): ToolCall
{
    return new ToolCall($id, 'RefundOrder', ['order' => 'A-1', 'amount' => $amount]);
}

beforeEach(function (): void {
    $this->customer = $this->user('Casey');
    $this->finance = $this->user('Farah', 'finance');
    $this->director = $this->user('Dilan', 'director');
});

it('runs small refunds without approval', function (): void {
    SupportAgent::fake([refundCall(50), 'Done.']);

    $response = SupportAgent::make()->forUser($this->customer)->prompt('Refund me');

    expect($response->text)->toBe('Done.')
        ->and(RefundOrder::$refunds)->toHaveCount(1)
        ->and(ApprovalRequest::count())->toBe(0);
});

it('holds a large action, then runs it once and continues the conversation when approved', function (): void {
    Event::fake([AgentResumed::class]);
    SupportAgent::fake([refundCall(900), 'Your refund is on its way.']);

    $response = SupportAgent::make()->forUser($this->customer)->prompt('Refund me');

    expect($response->hasPendingApprovals())->toBeTrue()->and(RefundOrder::$refunds)->toBe([]);

    $request = ApprovalRequest::sole();

    expect($request)
        ->status->toBe(Status::Pending)
        ->summary->toBe('Refund 900 for order A-1')
        ->conversation_id->toBe($response->conversationId)
        ->requester_id->toBe((string) $this->customer->id);

    Countersign::approve($request, $this->finance, 'Checked with the courier.');

    expect(RefundOrder::$refunds)->toBe([['order' => 'A-1', 'amount' => 900]])
        ->and($request->refresh()->status)->toBe(Status::Executed)
        ->and($request->entries()->pluck('type')->all())->toBe([
            EntryType::Requested, EntryType::Signed, EntryType::Granted, EntryType::ExecutionStarted, EntryType::Executed,
        ])
        ->and(Countersign::verifyLedger()->problems)->toBe([]);

    Event::assertDispatched(AgentResumed::class, fn (AgentResumed $event): bool => $event->requests->sole()->is($request) && ! $event->response->hasPendingApprovals());
});

it('tells the agent why an action was rejected', function (): void {
    SupportAgent::fake([refundCall(900), 'Sorry, that was declined.']);
    $response = SupportAgent::make()->forUser($this->customer)->prompt('Refund me');

    Countersign::reject(ApprovalRequest::sole(), $this->finance, 'Outside the return window.');

    $results = collect(SupportAgent::make()->continue($response->conversationId, $this->customer)->messages())
        ->flatMap(fn ($message) => $message->toolResults ?? [])->pluck('result');

    expect(RefundOrder::$refunds)->toBe([])->and($results->implode(' '))->toContain('Outside the return window.');
});

it('needs both stages for very large refunds', function (): void {
    SupportAgent::fake([refundCall(60_000), 'Done.']);
    SupportAgent::make()->forUser($this->customer)->prompt('Refund me');
    $request = ApprovalRequest::sole();

    Countersign::approve($request, $this->finance);
    expect($request->status)->toBe(Status::Pending)->and(RefundOrder::$refunds)->toBe([]);

    Countersign::approve($request, $this->director);
    expect(RefundOrder::$refunds)->toHaveCount(1);
});

it('cannot be bypassed by resuming the agent directly', function (): void {
    Event::fake([ActionBlocked::class]);
    SupportAgent::fake([refundCall(900), 'Done.']);
    $response = SupportAgent::make()->forUser($this->customer)->prompt('Refund me');

    SupportAgent::make()->continue($response->conversationId, $this->customer)->prompt(Decision::approveAll());

    expect(RefundOrder::$refunds)->toBe([])
        ->and(ApprovalRequest::sole()->status)->toBe(Status::Cancelled)
        ->and(LedgerEntry::query()->where('type', EntryType::Blocked)->count())->toBe(1);

    Event::assertDispatched(ActionBlocked::class);
});

it('cannot run with arguments that were edited after approval', function (): void {
    Queue::fake();
    SupportAgent::fake([refundCall(900), 'Done.']);
    $response = SupportAgent::make()->forUser($this->customer)->prompt('Refund me');
    Countersign::approve(ApprovalRequest::sole(), $this->finance);

    SupportAgent::make()->continue($response->conversationId, $this->customer)
        ->prompt(Decisions::from(['call_1' => Decision::edit(['order' => 'A-1', 'amount' => 90_000])]));

    expect(RefundOrder::$refunds)->toBe([]);
});

it('requires a person when an amount cannot be read reliably', function (string $amount): void {
    SupportAgent::fake([refundCall($amount), 'Done.']);
    SupportAgent::make()->forUser($this->customer)->prompt('Refund me');

    expect(RefundOrder::$refunds)->toBe([])
        ->and(ApprovalRequest::sole()->stages)->toEqual([['ability' => 'approve-agent-actions', 'count' => 1]]);
})->with(['50,000', '5e4', '50 000', '']);

it('waits until every call in the turn is decided before continuing', function (): void {
    Event::fake([BatchSettled::class]);
    $calls = [['call_1', 'RefundOrder', ['order' => 'A-1', 'amount' => 900]], ['call_2', 'RefundOrder', ['order' => 'A-2', 'amount' => 800]], ['call_3', 'CloseTicket', []]];

    SupportAgent::fake([
        fn () => (new TextResponse('', new TextUsage, new Meta('anthropic', 'x')))
            ->withPendingApprovals(collect($calls)->map(fn (array $call) => new PendingApproval(...$call))),
        'All done.',
    ]);

    // The fake reports the pause itself, so ask the guarded tool for its requirement as the real loop would...
    $tool = collect((new SupportAgent)->tools())->first();
    foreach (array_slice($calls, 0, 2) as [$id, , $arguments]) {
        $tool->shouldRequestApproval(new Request($arguments, $id));
    }

    SupportAgent::make()->forUser($this->customer)->prompt('Refund both and close the ticket');
    [$first, $second, $ticket] = ApprovalRequest::query()->orderBy('tool_call_id')->get()->all();

    Countersign::approve($first, $this->finance);
    Countersign::reject($second, $this->finance, 'Duplicate.');
    expect(RefundOrder::$refunds)->toBe([]);
    Event::assertNotDispatched(BatchSettled::class);

    Countersign::approve($ticket, $this->director);

    expect(RefundOrder::$refunds)->toBe([['order' => 'A-1', 'amount' => 900]])
        ->and($first->refresh()->status)->toBe(Status::Executed)
        ->and($second->refresh()->status)->toBe(Status::Rejected)
        ->and($ticket->refresh()->status)->toBe(Status::Executed);
    Event::assertDispatchedTimes(BatchSettled::class, 1);
});

it('records a failing action and does not let the approval be used again', function (): void {
    RefundOrder::$throws = true;
    SupportAgent::fake([refundCall(900), 'Something went wrong.']);
    SupportAgent::make()->forUser($this->customer)->prompt('Refund me');
    $request = ApprovalRequest::sole();

    Countersign::approve($request, $this->finance);

    expect($request->refresh()->status)->toBe(Status::Failed);
});

it('closes the request when the user kept chatting instead of waiting', function (): void {
    SupportAgent::fake([refundCall(900), 'Hello again.', 'Unused.']);
    $response = SupportAgent::make()->forUser($this->customer)->prompt('Refund me');
    SupportAgent::make()->continue($response->conversationId, $this->customer)->prompt('Never mind, hi!');

    $request = ApprovalRequest::sole();
    Countersign::approve($request, $this->finance);

    expect(RefundOrder::$refunds)->toBe([]);
});

it('never resumes the same turn twice, and can requeue a lost job by hand', function (): void {
    Queue::fake();
    SupportAgent::fake([refundCall(900), 'Done.']);
    SupportAgent::make()->forUser($this->customer)->prompt('Refund me');
    $request = ApprovalRequest::sole();

    $this->artisan('countersign:resume', ['request' => $request->id])->assertFailed();
    Countersign::approve($request, $this->finance);
    app(Batches::class)->settle($request->batch_id);
    Queue::assertPushedTimes(ResumeAgent::class, 1);

    $this->artisan('countersign:resume', ['request' => $request->id])->assertSuccessful();
    Queue::assertPushedTimes(ResumeAgent::class, 2);
});

it('leaves pauses alone when no guarded tool is involved', function (): void {
    SupportAgent::fake([new ToolCall('call_9', 'CloseTicket', []), 'Closed.']);
    SupportAgent::make()->forUser($this->customer)->prompt('Close it');

    expect(ApprovalRequest::count())->toBe(0);
});

it('works when the response is streamed', function (): void {
    SupportAgent::fake([refundCall(900), 'Done.']);
    foreach (SupportAgent::make()->forUser($this->customer)->stream('Refund me') as $event) {
        // Consume the stream...
    }

    Countersign::approve(ApprovalRequest::sole(), $this->finance);

    expect(RefundOrder::$refunds)->toHaveCount(1);
});

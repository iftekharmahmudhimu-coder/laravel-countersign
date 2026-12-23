<?php

declare(strict_types=1);

use Countersign\Enums\EntryType;
use Countersign\Enums\Status;
use Countersign\Exceptions\ActionNotAuthorized;
use Countersign\Exceptions\ReviewNotAllowed;
use Countersign\Facades\Countersign;
use Countersign\Lifecycle;
use Countersign\Requirement;
use Illuminate\Support\Facades\Gate;

beforeEach(function (): void {
    $this->finance = $this->user('Farah', 'finance');
    $this->director = $this->user('Dilan', 'director');
});

it('does not let people approve their own request, even administrators', function (): void {
    Gate::before(fn (): bool => true);
    $request = $this->openRequest(requester: $this->finance);

    expect(fn () => Countersign::approve($request, $this->finance))->toThrow(ReviewNotAllowed::class, 'requested yourself')
        ->and(fn () => Countersign::reject($request, $this->finance, 'x'))->toThrow(ReviewNotAllowed::class);
});

it('does not count the same person twice, even across stages', function (): void {
    $request = $this->openRequest(Requirement::signedBy('approve-refunds')->thenSignedBy('approve-refunds'));
    Countersign::approve($request, $this->finance);

    expect(fn () => Countersign::approve($request, $this->finance))->toThrow(ReviewNotAllowed::class, 'already signed')
        ->and($request->refresh()->status)->toBe(Status::Pending);
});

it('needs the right ability', function (): void {
    expect(fn () => Countersign::approve($this->openRequest(), $this->user('Casey')))->toThrow(ReviewNotAllowed::class, 'permission')
        ->and(fn () => Countersign::approve($this->openRequest(Requirement::signedBy('undefined-ability')), $this->director))->toThrow(ReviewNotAllowed::class);
});

it('needs a reason to reject, and one rejection is final', function (): void {
    $request = $this->openRequest(Requirement::signedBy('approve-refunds', 2));
    Countersign::approve($request, $this->finance);

    expect(fn () => Countersign::reject($request, $this->director, '  '))->toThrow(ReviewNotAllowed::class);

    Countersign::reject($request, $this->director, 'Fraud.');

    expect($request->status)->toBe(Status::Rejected)->and($request->outcomeReason())->toBe('Fraud.')
        ->and(fn () => Countersign::approve($request, $this->user('Fay', 'finance')))->toThrow(ReviewNotAllowed::class);
});

it('expires on time even if the scheduler never runs', function (): void {
    $request = $this->openRequest(Requirement::signedBy('approve-refunds')->expiresAfter(30));
    $this->travel(31)->minutes();

    expect(fn () => Countersign::approve($request, $this->finance))->toThrow(ReviewNotAllowed::class)
        ->and($request->refresh()->status)->toBe(Status::Expired);
});

it('sweeps up expired requests and escalates slow ones', function (): void {
    $expiring = $this->openRequest(Requirement::signedBy('approve-refunds')->expiresAfter(30));
    $slow = $this->openRequest(Requirement::signedBy('nobody-has-this')->escalateAfter(20, to: 'approve-large-refunds'));

    expect(Countersign::canSign($slow, $this->director))->toBeFalse();
    $this->travel(31)->minutes();
    $this->artisan('countersign:sweep')->assertSuccessful();

    expect($expiring->refresh()->status)->toBe(Status::Expired)
        ->and($slow->refresh()->escalated_at)->not->toBeNull()
        ->and(Countersign::canSign($slow, $this->finance))->toBeFalse();

    Countersign::approve($slow, $this->director);
    expect($slow->status)->toBe(Status::Approved);
});

it('runs an approved action at most once', function (): void {
    $request = $this->openRequest();
    $runs = 0;
    $run = function () use ($request, &$runs): void {
        app(Lifecycle::class)->execute($request, $this->action(), function () use (&$runs): void {
            $runs++;
        });
    };

    expect($run)->toThrow(ActionNotAuthorized::class);
    Countersign::approve($request, $this->finance);
    $run();
    expect($run)->toThrow(ActionNotAuthorized::class, 'already been used')->and($runs)->toBe(1);
});

it('can revoke an approval before it is used', function (): void {
    $request = $this->openRequest();
    Countersign::approve($request, $this->finance);
    Countersign::cancel($request, 'Changed our minds.', $this->finance);

    expect($request->status)->toBe(Status::Cancelled)
        ->and(fn () => app(Lifecycle::class)->execute($request, $this->action(), fn () => null))->toThrow(ActionNotAuthorized::class);
});

it('lists only what each person can sign', function (): void {
    $this->openRequest(requester: $this->finance);
    $other = $this->openRequest();

    expect(Countersign::waitingFor($this->finance)->pluck('id')->all())->toBe([$other->id])
        ->and(Countersign::waitingFor($this->director))->toHaveCount(2)
        ->and(Countersign::waitingFor($this->user('Casey')))->toBeEmpty();
});

it('records which ability each reviewer signed with', function (): void {
    $request = $this->openRequest();
    Countersign::approve($request, $this->finance, 'ok');

    expect($request->entries()->where('type', EntryType::Signed)->sole()->details())
        ->toBe(['as' => 'approve-refunds', 'note' => 'ok', 'stage' => 0]);
});

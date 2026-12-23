<?php

declare(strict_types=1);

use Countersign\Facades\Countersign;
use Countersign\Models\ApprovalRequest;
use Countersign\Notifications\ApprovalNeeded;
use Countersign\Notifications\SlackWebhookChannel;
use Countersign\Requirement;
use Countersign\Tests\Fixtures\User;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    $this->finance = $this->user('Farah', 'finance');
    $this->director = $this->user('Dilan', 'director');
    Countersign::notifyUsing(fn (ApprovalRequest $request, array $abilities) => User::all()
        ->filter(fn (User $user): bool => collect($abilities)->contains(fn (string $ability): bool => $user->can($ability, $request))));
});

it('notifies the people who can sign next, but not those who already have', function (): void {
    Notification::fake();
    $request = $this->openRequest(Requirement::signedBy('approve-refunds')->thenSignedBy('approve-refunds'), $this->director);

    Notification::assertSentTo($this->finance, ApprovalNeeded::class);
    Notification::assertNotSentTo($this->director, ApprovalNeeded::class);

    $third = $this->user('Fay', 'finance');
    Countersign::approve($request, $this->finance);

    Notification::assertSentTo($third, ApprovalNeeded::class);
    Notification::assertSentToTimes($this->finance, ApprovalNeeded::class, 1);
});

it('sends to shared inboxes', function (): void {
    Notification::fake();
    config()->set('countersign.notifications.mail', 'a@example.com, b@example.com');
    $this->openRequest();

    Notification::assertSentOnDemand(ApprovalNeeded::class, fn ($notification, array $channels, AnonymousNotifiable $to): bool => $to->routes === ['mail' => ['a@example.com', 'b@example.com']]);
});

it('posts to Slack without leaking arguments or accepting injected links', function (): void {
    Http::fake();
    config()->set('countersign.notifications.slack', 'https://hooks.slack.test/x');
    $this->openRequest(Requirement::signedBy('nobody')->summarize('Refund <https://evil.test|Casey>'), arguments: ['iban' => 'GB33BUKB']);

    Http::assertSent(fn ($request): bool => str_contains($request['text'], '&lt;https://evil.test|Casey&gt;')
        && str_contains($request['text'], '/countersign/') && ! str_contains($request['text'], 'GB33BUKB'));
});

it('does not render links that an agent put into the summary', function (): void {
    $request = $this->openRequest(Requirement::signedBy('nobody')->summarize("Refund [click](https://evil.test)\n<b>x</b>"));

    $html = (string) (new ApprovalNeeded($request))->toMail($this->finance)->render();

    expect($html)->not->toContain('href="https://evil.test"')->not->toContain('<b>x</b>')->toContain('Review the request');
});

it('keeps working when a notification cannot be delivered', function (): void {
    Http::fake(['*' => Http::response('no', 500)]);
    config()->set('countersign.notifications.slack', 'https://hooks.slack.test/x');

    expect($this->openRequest()->exists)->toBeTrue();
});

it('skips messages for requests that were decided in the meantime', function (): void {
    $request = $this->openRequest();
    $notification = new ApprovalNeeded($request);
    expect($notification->shouldSend($this->finance, SlackWebhookChannel::class))->toBeTrue();

    Countersign::approve($request, $this->finance);
    expect($notification->shouldSend($this->finance, 'mail'))->toBeFalse();
});

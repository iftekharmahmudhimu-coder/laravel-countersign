<?php

declare(strict_types=1);

use Countersign\Enums\Status;
use Countersign\Requirement;

beforeEach(function (): void {
    $this->customer = $this->user('Casey');
    $this->finance = $this->user('Farah', 'finance');
});

it('needs a login', function (): void {
    $this->get('/countersign')->assertRedirect('/login');
});

it('shows reviewers their queue and lets them approve', function (): void {
    $request = $this->openRequest(Requirement::signedBy('approve-refunds')->summarize('Refund 900 to Casey'), $this->customer);

    $this->actingAs($this->finance)->get('/countersign')->assertOk()->assertSee('Refund 900 to Casey');
    $this->get("/countersign/{$request->id}")->assertOk()->assertSee('Sign and approve')->assertSee('A-1');
    $this->post("/countersign/{$request->id}/approve", ['note' => 'Fine'])->assertRedirect("/countersign/{$request->id}");

    expect($request->refresh()->status)->toBe(Status::Approved);
    $this->get("/countersign/{$request->id}")->assertOk()->assertSee('Farah')->assertSee('Fine')->assertDontSee('Sign and approve');
});

it('needs a reason to reject', function (): void {
    $request = $this->openRequest();
    $this->actingAs($this->finance)->post("/countersign/{$request->id}/reject")->assertSessionHasErrors('reason');
    $this->post("/countersign/{$request->id}/reject", ['reason' => 'No'])->assertRedirect();

    expect($request->refresh()->status)->toBe(Status::Rejected);
});

it('hides requests from people who have nothing to do with them', function (): void {
    $request = $this->openRequest();
    $this->actingAs($this->customer);

    $this->get("/countersign/{$request->id}")->assertNotFound();
    $this->post("/countersign/{$request->id}/approve")->assertNotFound();
    $this->post("/countersign/{$request->id}/withdraw")->assertNotFound();
    $this->get('/countersign/history')->assertForbidden();
});

it('lets requesters watch and withdraw but not approve', function (): void {
    $request = $this->openRequest(requester: $this->customer);
    $this->actingAs($this->customer)->get("/countersign/{$request->id}")->assertOk()->assertDontSee('Sign and approve')->assertSee('Withdraw request');
    $this->post("/countersign/{$request->id}/approve")->assertSessionHasErrors('review');
    $this->post("/countersign/{$request->id}/withdraw")->assertRedirect();

    expect($request->refresh()->status)->toBe(Status::Cancelled);
});

it('lets auditors read everything and decide nothing', function (): void {
    $request = $this->openRequest();
    $this->actingAs($this->user('Ada', 'auditor'))->get('/countersign/history')->assertOk()->assertSee('RefundOrder');
    $this->get("/countersign/{$request->id}")->assertOk()->assertDontSee('Sign and approve')->assertDontSee('Withdraw request');
});

it('escapes markup, reveals invisible characters and hides concealed values', function (): void {
    $request = $this->openRequest(Requirement::signedBy('approve-refunds')->conceal('card'), arguments: [
        'note' => "<script>alert(1)</script>\u{202E}evil", 'card' => '4242424242424242', 'nested' => ['a' => ['b' => 1]],
    ]);

    $this->actingAs($this->finance)->get("/countersign/{$request->id}")->assertOk()
        ->assertDontSee('<script>alert(1)</script>', false)
        ->assertSee('[U+202E]evil')
        ->assertDontSee('4242424242424242')
        ->assertSee('Hidden from reviewers');
});

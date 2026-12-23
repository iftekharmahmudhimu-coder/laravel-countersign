<?php

declare(strict_types=1);

use Countersign\Enums\EntryType;
use Countersign\Exceptions\ActionNotAuthorized;
use Countersign\Exceptions\CountersignException;
use Countersign\Facades\Countersign;
use Countersign\Lifecycle;
use Countersign\Models\ApprovalRequest;
use Countersign\Models\LedgerEntry;
use Countersign\Requirement;
use Illuminate\Support\Facades\DB;

/*
 * These tests play an attacker who can write to the database but does not have the signing key.
 */

beforeEach(function (): void {
    $this->finance = $this->user('Farah', 'finance');
    $this->run = fn (ApprovalRequest $request, array $arguments = ['order' => 'A-1', 'amount' => 900]) => app(Lifecycle::class)
        ->execute($request->refresh(), $this->action($arguments), fn (): string => 'ran');
});

it('ignores a status that was changed in the database', function (): void {
    $request = $this->openRequest();
    DB::table('countersign_requests')->update(['status' => 'approved']);

    expect(fn () => ($this->run)($request))->toThrow(ActionNotAuthorized::class, 'has not been approved')
        ->and(Countersign::verifyLedger()->passed())->toBeFalse();
});

it('ignores lowered requirements', function (): void {
    $request = $this->openRequest(Requirement::signedBy('approve-refunds', 2));
    DB::table('countersign_requests')->update(['stages' => json_encode([['ability' => 'approve-refunds', 'count' => 1]])]);
    Countersign::approve($request->refresh(), $this->finance);

    expect(fn () => ($this->run)($request))->toThrow(ActionNotAuthorized::class, 'has not been approved');
});

it('ignores forged signatures', function (): void {
    $request = $this->openRequest(Requirement::signedBy('approve-refunds', 2));
    Countersign::approve($request, $this->finance);
    $signature = (array) DB::table('countersign_ledger')->where('type', 'signed')->first();
    DB::table('countersign_ledger')->insert([...$signature, 'sequence' => 3, 'actor_id' => '99']);
    DB::table('countersign_requests')->update(['status' => 'approved']);

    expect(fn () => ($this->run)($request))->toThrow(ActionNotAuthorized::class, 'integrity');
});

it('does not let a used approval be replayed by erasing its use', function (bool $rewindHead): void {
    $request = $this->openRequest();
    Countersign::approve($request, $this->finance);
    ($this->run)($request);

    DB::table('countersign_ledger')->whereIn('type', ['execution_started', 'executed'])->delete();
    DB::table('countersign_requests')->update(['status' => 'approved']);
    if ($rewindHead) {
        DB::table('countersign_ledger_head')->update(['sequence' => 3]);
    }

    expect(fn () => ($this->run)($request))->toThrow(ActionNotAuthorized::class, 'missing');
})->with([false, true]);

it('detects changed, removed and reordered entries', function (Closure $tamper): void {
    Countersign::approve($this->openRequest(), $this->finance);
    $this->openRequest();
    expect(Countersign::verifyLedger()->problems)->toBe([]);

    $tamper();

    expect(Countersign::verifyLedger()->passed())->toBeFalse();
    $this->artisan('countersign:verify')->assertFailed();
})->with([
    'changed actor' => [fn () => DB::table('countersign_ledger')->where('type', 'signed')->update(['actor_id' => '42'])],
    'changed time' => [fn () => DB::table('countersign_ledger')->where('sequence', 1)->update(['recorded_at' => '2020-01-01T00:00:00.000000Z'])],
    'removed middle' => [fn () => DB::table('countersign_ledger')->where('sequence', 2)->delete()],
    'removed last' => [fn () => DB::table('countersign_ledger')->where('sequence', 4)->delete()],
    'deleted request' => [fn () => DB::table('countersign_requests')->limit(1)->delete()],
    'changed arguments' => [fn () => DB::table('countersign_requests')->update(['arguments' => encrypt('{"amount":1}', false)])],
]);

it('detects a rewound ledger with an anchor kept elsewhere', function (): void {
    $this->openRequest();
    $head = (array) DB::table('countersign_ledger_head')->first();
    $second = $this->openRequest();
    $anchor = Countersign::verifyLedger()->anchor;

    DB::table('countersign_ledger')->where('sequence', 2)->delete();
    DB::table('countersign_requests')->where('id', $second->id)->delete();
    DB::table('countersign_ledger_head')->update($head);

    expect(Countersign::verifyLedger()->passed())->toBeTrue()
        ->and(Countersign::verifyLedger($anchor)->passed())->toBeFalse();
});

it('still verifies and authorizes after the key is rotated', function (): void {
    $request = $this->openRequest();
    Countersign::approve($request, $this->finance);

    config()->set('countersign.previous_keys', [config('app.key')]);
    config()->set('countersign.key', 'base64:'.base64_encode(random_bytes(32)));

    expect(($this->run)($request))->toBe('ran')->and(Countersign::verifyLedger()->problems)->toBe([]);
});

it('refuses to change or delete entries through the model', function (): void {
    $this->openRequest();
    $entry = LedgerEntry::query()->firstOrFail();

    expect(fn () => $entry->update(['type' => EntryType::Granted]))->toThrow(CountersignException::class)
        ->and(fn () => $entry->delete())->toThrow(CountersignException::class);
});

it('keeps arguments and summaries encrypted at rest', function (): void {
    $this->openRequest(Requirement::signedBy('approve-refunds')->summarize('Refund Casey'), arguments: ['iban' => 'GB33BUKB']);

    $stored = json_encode([DB::table('countersign_requests')->get(), DB::table('countersign_ledger')->get()]);

    expect($stored)->not->toContain('GB33BUKB')->not->toContain('Refund Casey');
});

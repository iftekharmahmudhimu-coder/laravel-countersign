<?php

declare(strict_types=1);

use Countersign\Enums\EntryType;
use Countersign\Enums\Status;
use Countersign\Events\BatchSettled;
use Countersign\Exceptions\ActionNotAuthorized;
use Countersign\Exceptions\ReviewNotAllowed;
use Countersign\Facades\Countersign;
use Countersign\Lifecycle;
use Countersign\Models\ApprovalRequest;
use Countersign\Models\LedgerEntry;
use Countersign\Requirement;
use Countersign\Tests\Fixtures\User;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/*
 * Forks real processes that race each other on a real database server. SQLite has no row locks, so these
 * only run when DB_CONNECTION is mysql or pgsql.
 */

/**
 * Run the callback in several processes at the same moment, and return how many of them returned true.
 *
 * @param  Closure(int): bool  $callback
 */
function race(int $processes, Closure $callback): int
{
    DB::purge();
    $start = microtime(true) + 0.3;
    $children = [];

    for ($i = 0; $i < $processes; $i++) {
        $pid = pcntl_fork();

        if ($pid === 0) {
            try {
                DB::connection()->getPdo();
                usleep((int) max(0, ($start - microtime(true)) * 1_000_000));
                $code = $callback($i) ? 0 : 1;
            } catch (Throwable $exception) {
                fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
                $code = 2;
            }

            // Leave without running the parent's shutdown handlers...
            posix_kill(posix_getpid(), $code === 0 ? SIGUSR1 : ($code === 1 ? SIGUSR2 : SIGKILL));
        }

        $children[] = $pid;
    }

    $won = 0;

    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        expect(pcntl_wtermsig($status))->not->toBe(SIGKILL, 'A process failed unexpectedly.');
        $won += pcntl_wtermsig($status) === SIGUSR1 ? 1 : 0;
    }

    return $won;
}

beforeEach(function (): void {
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb', 'pgsql'], true) || ! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Needs MySQL or PostgreSQL, and the pcntl extension.');
    }

    // Leave the transaction that RefreshDatabase opened: other processes could not see anything inside it...
    DB::rollBack();

    // ...and drop the test transaction manager with it, which runs after-commit callbacks before the commit.
    $this->app->instance('db.transactions', new DatabaseTransactionsManager);
    DB::purge();

    DB::table('countersign_requests')->delete();
    DB::table('countersign_ledger')->delete();
    DB::table('countersign_ledger_head')->delete();
    DB::table('users')->delete();

    $this->reviewers = collect(range(1, 8))->map(fn (int $i): User => $this->user("Reviewer {$i}", 'finance'));
});

afterEach(function (): void {
    if (in_array(DB::getDriverName(), ['mysql', 'mariadb', 'pgsql'], true)) {
        expect(Countersign::verifyLedger()->problems)->toBe([]);
        DB::beginTransaction();
    }
});

it('runs an approved action once however many processes try', function (): void {
    $request = $this->openRequest();
    Countersign::approve($request, $this->reviewers[0]);

    $ran = race(8, function () use ($request): bool {
        try {
            return app(Lifecycle::class)->execute($request, $this->action(), fn (): bool => true);
        } catch (ActionNotAuthorized) {
            return false;
        }
    });

    expect($ran)->toBe(1)->and($request->refresh()->status)->toBe(Status::Executed);
});

it('counts simultaneous signatures exactly', function (): void {
    $request = $this->openRequest(Requirement::signedBy('approve-refunds', 3));

    $signed = race(8, function (int $i) use ($request): bool {
        try {
            Countersign::approve($request, $this->reviewers[$i]);

            return true;
        } catch (ReviewNotAllowed) {
            return false;
        }
    });

    expect($signed)->toBe(3)
        ->and($request->refresh()->status)->toBe(Status::Approved)
        ->and(LedgerEntry::query()->where('type', EntryType::Granted)->count())->toBe(1);
});

it('counts one person clicking twice as one signature', function (): void {
    $request = $this->openRequest(Requirement::signedBy('approve-refunds', 2));

    $signed = race(6, function () use ($request): bool {
        try {
            Countersign::approve($request, $this->reviewers[0]);

            return true;
        } catch (ReviewNotAllowed) {
            return false;
        }
    });

    expect($signed)->toBe(1)->and($request->refresh()->status)->toBe(Status::Pending);
});

it('settles a turn exactly once when its last requests are decided together', function (): void {
    $requests = collect(range(0, 5))->map(fn (): ApprovalRequest => $this->openRequest());
    ApprovalRequest::query()->update(['batch_id' => (string) Str::uuid7()]);

    $settled = race(6, function (int $i) use ($requests): bool {
        $won = false;
        Event::listen(BatchSettled::class, function () use (&$won): void {
            $won = true;
        });
        Countersign::approve($requests[$i], $this->reviewers[$i]);

        return $won;
    });

    expect($settled)->toBe(1);
});

it('opens one request for the same call sent many times at once', function (): void {
    race(8, fn (): bool => app(Lifecycle::class)->open(
        $this->action(), Requirement::signedBy('approve-refunds'), str_repeat('a', 64), null,
        ['batch_id' => (string) Str::uuid7(), 'source' => 'mcp'],
    )->exists);

    expect(ApprovalRequest::count())->toBe(1);
});

it('keeps the ledger intact under unrelated parallel work', function (): void {
    $finished = race(8, function (int $i): bool {
        for ($n = 0; $n < 10; $n++) {
            $request = $this->openRequest();
            Countersign::approve($request, $this->reviewers[$i]);
            app(Lifecycle::class)->execute($request, $this->action(), fn (): bool => true);
        }

        return true;
    });

    expect($finished)->toBe(8)->and(LedgerEntry::count())->toBe(8 * 10 * 5);
});

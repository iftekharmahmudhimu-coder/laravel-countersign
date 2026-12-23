<?php

declare(strict_types=1);

namespace Countersign\Tests;

use Countersign\CountersignServiceProvider;
use Countersign\Lifecycle;
use Countersign\Models\ApprovalRequest;
use Countersign\ProposedAction;
use Countersign\Requirement;
use Countersign\Support\Actor;
use Countersign\Tests\Fixtures\RefundOrder;
use Countersign\Tests\Fixtures\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Ai\AiServiceProvider;
use Laravel\Mcp\Server\McpServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        RefundOrder::$refunds = [];
        RefundOrder::$throws = false;

        Gate::define('approve-refunds', fn (User $user): bool => in_array($user->role, ['finance', 'director'], true));
        Gate::define('approve-large-refunds', fn (User $user): bool => $user->role === 'director');
        Gate::define('approve-agent-actions', fn (User $user): bool => $user->role === 'director');
        Gate::define('viewCountersign', fn (User $user): bool => $user->role === 'auditor');
    }

    protected function getPackageProviders($app): array
    {
        return [AiServiceProvider::class, McpServiceProvider::class, CountersignServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('ai.default', 'anthropic');
        $app['config']->set('ai.providers.anthropic.key', 'test');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../vendor/laravel/ai/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/Fixtures/migrations');
    }

    protected function defineRoutes($router): void
    {
        Route::get('/login', fn () => 'login')->name('login');
    }

    public function user(string $name, string $role = 'customer'): User
    {
        return User::query()->create(['name' => $name, 'email' => Str::slug($name).'@example.com', 'role' => $role]);
    }

    /**
     * Open a request directly, without an agent.
     */
    public function openRequest(?Requirement $requirement = null, ?User $requester = null, array $arguments = ['order' => 'A-1', 'amount' => 900]): ApprovalRequest
    {
        return app(Lifecycle::class)->open(
            $this->action($arguments), $requirement ?? Requirement::signedBy('approve-refunds'), hash('sha256', Str::random()),
            Actor::from($requester), ['batch_id' => (string) Str::uuid7(), 'source' => 'agent'],
        );
    }

    public function action(array $arguments = ['order' => 'A-1', 'amount' => 900]): ProposedAction
    {
        return new ProposedAction('RefundOrder', $arguments, RefundOrder::class);
    }
}

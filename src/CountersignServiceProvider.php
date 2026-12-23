<?php

declare(strict_types=1);

namespace Countersign;

use Countersign\Ai\AgentFactory;
use Countersign\Ai\PausedCalls;
use Countersign\Ai\TrackApprovals;
use Countersign\Console\ResumeCommand;
use Countersign\Console\SweepCommand;
use Countersign\Console\VerifyCommand;
use Countersign\Events\ApprovalEscalated;
use Countersign\Events\ApprovalRequested;
use Countersign\Events\StageCompleted;
use Countersign\Ledger\Signer;
use Countersign\Notifications\NotifyReviewers;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Events\ToolApprovalRequested;
use Laravel\Ai\Events\ToolApprovalResolved;

final class CountersignServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/countersign.php', 'countersign');

        $this->app->singleton(Countersign::class);
        $this->app->singleton(AgentFactory::class);
        $this->app->scoped(PausedCalls::class);

        $this->app->bind(Signer::class, fn (): Signer => new Signer([
            config('countersign.key') ?: config('app.key'),
            ...(array) config('countersign.previous_keys', []),
            // Lets an application move from APP_KEY to a dedicated key without invalidating its ledger...
            config('app.key'),
            ...(array) config('app.previous_keys', []),
        ]));
    }

    public function boot(Dispatcher $events): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'countersign');
        $this->registerRoutes();

        if (class_exists(ToolApprovalRequested::class)) {
            $events->listen(ToolApprovalRequested::class, [TrackApprovals::class, 'requested']);
            $events->listen(ToolApprovalResolved::class, [TrackApprovals::class, 'resolved']);
        }

        $events->listen(ApprovalRequested::class, [NotifyReviewers::class, 'requested']);
        $events->listen(StageCompleted::class, [NotifyReviewers::class, 'stageCompleted']);
        $events->listen(ApprovalEscalated::class, [NotifyReviewers::class, 'escalated']);

        if ($this->app->runningInConsole()) {
            $this->commands([SweepCommand::class, VerifyCommand::class, ResumeCommand::class]);

            $this->publishes([__DIR__.'/../config/countersign.php' => config_path('countersign.php')], 'countersign-config');
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/countersign')], 'countersign-views');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'countersign-migrations');
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (config('countersign.schedule', true)) {
                $schedule->command(SweepCommand::class)->everyMinute()->withoutOverlapping(10)->onOneServer();
            }
        });
    }

    private function registerRoutes(): void
    {
        if (! config('countersign.ui.enabled', true)) {
            return;
        }

        Route::group([
            'domain' => config('countersign.ui.domain'),
            'prefix' => config('countersign.ui.path', 'countersign'),
            'middleware' => config('countersign.ui.middleware', ['web', 'auth']),
            'as' => 'countersign.',
        ], fn () => $this->loadRoutesFrom(__DIR__.'/../routes/web.php'));
    }
}

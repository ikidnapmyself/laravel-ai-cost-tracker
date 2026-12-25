<?php

namespace Ikidnapmyself\AiCostTracker;

use Ikidnapmyself\AiCostTracker\Console\ReconcileCommand;
use Ikidnapmyself\AiCostTracker\Console\RetrySettlementsCommand;
use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AiCostTrackerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ai-cost-tracker.php', 'ai-cost-tracker');

        $this->app->bind(UsageGate::class, function (Application $app): UsageGate {
            $class = $app->make(Repository::class)->get('ai-cost-tracker.gate');
            $gate = is_string($class) ? $app->make($class) : null;

            return $gate instanceof UsageGate ? $gate : throw new InvalidArgumentException('ai-cost-tracker.gate must be a class that implements '.UsageGate::class.'.');
        });

        $this->app->bind(Tracker::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/ai-cost-tracker.php' => config_path('ai-cost-tracker.php')], 'ai-cost-tracker-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'ai-cost-tracker-migrations');

            $this->commands([ReconcileCommand::class, RetrySettlementsCommand::class]);
        }
    }
}

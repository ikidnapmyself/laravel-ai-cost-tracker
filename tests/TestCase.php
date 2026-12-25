<?php

namespace Ikidnapmyself\AiCostTracker\Tests;

use Ikidnapmyself\AiCostTracker\AiCostTrackerServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [AiCostTrackerServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $driver = env('DB_CONNECTION', 'sqlite');

        $app['config']->set('database.default', $driver);
        $app['config']->set("database.connections.{$driver}.database", env('DB_DATABASE', $driver === 'sqlite' ? ':memory:' : 'tracker_test'));

        foreach (['host' => 'DB_HOST', 'port' => 'DB_PORT', 'username' => 'DB_USERNAME', 'password' => 'DB_PASSWORD'] as $key => $variable) {
            if (env($variable) !== null) {
                $app['config']->set("database.connections.{$driver}.{$key}", env($variable));
            }
        }

        $app['config']->set('ai-cost-tracker.prices', [
            'anthropic' => [
                'claude-test-1.5' => ['currency' => 'USD', 'input' => 2_000, 'output' => 10_000, 'cache_read' => 200, 'cache_write' => 2_500],
            ],
            'openai' => [
                'gpt-test' => ['currency' => 'USD', 'input' => 1_000, 'output' => 4_000, 'cache_read' => 100],
            ],
        ]);

        $app->afterResolving('migrator', fn ($migrator) => $migrator->path(__DIR__.'/Support/migrations'));
    }
}

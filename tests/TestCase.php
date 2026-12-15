<?php

namespace FNP\ElHybridQueue\Tests;

use FNP\ElHybridQueue\HybridQueueServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [HybridQueueServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('queue.default', 'hybrid');
        $app['config']->set('queue.failed.driver', 'null');
        $app['config']->set('queue.connections', [
            'hybrid' => [
                'driver' => 'hybrid',
                'table' => 'jobs_hybrid',
                'queue' => 'default',
                'destination' => 'redis',
                'lookahead' => 300,
                'retry_after' => 90,
            ],
            'redis' => ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default', 'retry_after' => 90],
            'beanstalkd' => ['driver' => 'beanstalkd', 'host' => 'localhost', 'queue' => 'default', 'retry_after' => 45],
            'sqs' => [
                'driver' => 'sqs', 'key' => 'key', 'secret' => 'secret', 'region' => 'eu-west-1',
                'prefix' => 'https://sqs.eu-west-1.amazonaws.com/1', 'queue' => 'default',
            ],
            'database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
            'sync' => ['driver' => 'sync'],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/Fixtures/migrations');
    }
}

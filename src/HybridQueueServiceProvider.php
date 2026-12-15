<?php

namespace FNP\ElHybridQueue;

use FNP\ElHybridQueue\Connectors\HybridConnector;
use FNP\ElHybridQueue\Console\RelayCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\ServiceProvider;

class HybridQueueServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving('queue', function (QueueManager $manager): void {
            $manager->extend('hybrid', fn () => new HybridConnector($this->app['db'], $manager));
        });
    }

    public function boot(): void
    {
        if ( ! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([
            RelayCommand::class,
        ]);

        $this->publishesMigrations([
            __DIR__ . '/../database/migrations' => database_path('migrations'),
        ], 'hybrid-queue-migrations');

        $this->callAfterResolving(Schedule::class, $this->scheduleRelays(...));
    }

    /**
     * Schedule a relay for every hybrid connection. Overlapping runs are safe
     * because rows are reserved, so no scheduler mutex is needed.
     */
    protected function scheduleRelays(Schedule $schedule): void
    {
        foreach ($this->app['config']->get('queue.connections', []) as $name => $config) {
            if (($config['driver'] ?? null) !== 'hybrid') {
                continue;
            }

            // A missing key means the default; an explicit null or false turns scheduling off.
            $expression = array_key_exists('schedule', $config) ? $config['schedule'] : '* * * * *';

            if ($expression) {
                $schedule->command(RelayCommand::class, [$name])->cron($expression);
            }
        }
    }
}

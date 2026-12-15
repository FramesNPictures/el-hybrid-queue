<?php

namespace FNP\ElHybridQueue;

use FNP\ElHybridQueue\Connectors\HybridConnector;
use FNP\ElHybridQueue\Console\RelayCommand;
use Fnp\ElModule\ElModule;
use Fnp\ElModule\Features\ModuleConsoleCommands;
use Fnp\ElModule\Features\ModuleSchedule;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\QueueManager;

class ElHybridQueueModule extends ElModule
{
    use ModuleConsoleCommands;
    use ModuleSchedule;

    public function register(): void
    {
        parent::register();

        $this->callAfterResolving('queue', function (QueueManager $manager): void {
            $manager->extend('hybrid', fn () => new HybridConnector($this->app['db'], $manager));
        });
    }

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->publishesMigrations([
                __DIR__ . '/../database/migrations' => database_path('migrations'),
            ], 'hybrid-queue-migrations');
        }
    }

    public function defineConsoleCommands(): array
    {
        return [
            RelayCommand::class,
        ];
    }

    /**
     * Schedule a relay for every hybrid connection. Overlapping runs are safe
     * because rows are reserved, so no scheduler mutex is needed.
     */
    public function defineSchedule(Schedule $scheduler): void
    {
        foreach ($this->app['config']->get('queue.connections', []) as $name => $config) {
            if (($config['driver'] ?? null) !== 'hybrid') {
                continue;
            }

            // A missing key means the default; an explicit null or false turns scheduling off.
            $expression = array_key_exists('schedule', $config) ? $config['schedule'] : '* * * * *';

            if ($expression) {
                $scheduler->command(RelayCommand::class, [$name])->cron($expression);
            }
        }
    }
}

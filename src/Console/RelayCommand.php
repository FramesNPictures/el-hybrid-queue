<?php

namespace FNP\ElHybridQueue\Console;

use FNP\ElHybridQueue\HybridQueue;
use Illuminate\Console\Command;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Factory;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'queue:hybrid')]
class RelayCommand extends Command
{
    protected $signature = 'queue:hybrid
                            {connection?* : The hybrid queue connections to relay (default: all of them)}';

    protected $description = 'Move stored jobs that are due soon to their destination queue';

    public function handle(Factory $manager, ExceptionHandler $exceptions): int
    {
        $successful = true;

        foreach ($this->argument('connection') ?: $this->hybridConnections() as $name) {
            // A connection that is broken must not keep the others from being relayed.
            try {
                $successful = $this->relay($name, $manager, $exceptions) && $successful;
            } catch (Throwable $e) {
                $exceptions->report($e);

                $this->components->error("Could not relay [{$name}]: {$e->getMessage()}");

                $successful = false;
            }
        }

        return $successful ? self::SUCCESS : self::FAILURE;
    }

    protected function relay(string $name, Factory $manager, ExceptionHandler $exceptions): bool
    {
        $queue = $manager->connection($name);

        if ( ! $queue instanceof HybridQueue) {
            $this->components->error("Queue connection [{$name}] does not use the hybrid driver.");

            return false;
        }

        $failed = 0;

        $relayed = $queue->relay(function (Throwable $e) use ($exceptions, &$failed): void {
            $exceptions->report($e);

            $failed++;
        });

        $this->components->info("Relayed {$relayed} job(s) from [{$name}].");

        if ($failed > 0) {
            $this->components->error("Failed to relay {$failed} job(s) from [{$name}]. They will be retried.");
        }

        return $failed === 0;
    }

    /**
     * @return array<int, string>
     */
    protected function hybridConnections(): array
    {
        return collect($this->laravel['config']->get('queue.connections', []))
            ->filter(fn ($config): bool => ($config['driver'] ?? null) === 'hybrid')
            ->keys()
            ->all();
    }
}

<?php

namespace FNP\ElHybridQueue\Console;

use FNP\ElHybridQueue\HybridQueue;
use Illuminate\Console\Command;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Factory;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'hybrid-queue:relay')]
class RelayCommand extends Command
{
    protected $signature = 'hybrid-queue:relay
                            {connection?* : The hybrid queue connections to relay (default: all of them)}';

    protected $description = 'Move stored jobs that are due soon to their destination queue';

    public function handle(Factory $manager, ExceptionHandler $exceptions): int
    {
        $status = self::SUCCESS;

        foreach ($this->argument('connection') ?: $this->hybridConnections() as $name) {
            $queue = $manager->connection($name);

            if ( ! $queue instanceof HybridQueue) {
                $this->components->error("Queue connection [{$name}] does not use the hybrid driver.");

                $status = self::FAILURE;

                continue;
            }

            $failed = 0;

            $relayed = $queue->relay(function (Throwable $e) use ($exceptions, &$failed): void {
                $exceptions->report($e);

                $failed++;
            });

            $this->components->info("Relayed {$relayed} job(s) from [{$name}].");

            if ($failed > 0) {
                $this->components->error("Failed to relay {$failed} job(s) from [{$name}]. They will be retried.");

                $status = self::FAILURE;
            }
        }

        return $status;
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

<?php

namespace FNP\ElHybridQueue\Connectors;

use FNP\ElHybridQueue\HybridQueue;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Queue\Connectors\DatabaseConnector;
use InvalidArgumentException;

class HybridConnector extends DatabaseConnector
{
    public function __construct(ConnectionResolverInterface $connections, protected Factory $manager)
    {
        parent::__construct($connections);
    }

    /**
     * Establish a queue connection.
     *
     * @return HybridQueue
     */
    public function connect(array $config)
    {
        if (empty($config['destination'])) {
            throw new InvalidArgumentException('A hybrid queue connection requires a [destination] queue connection.');
        }

        return new HybridQueue(
            $this->manager,
            $config['destination'],
            (int) ($config['lookahead'] ?? 300),
            (bool) ($config['direct'] ?? true),
            $this->connections->connection($config['connection'] ?? null),
            $config['table'] ?? 'jobs_hybrid',
            $config['queue'] ?? 'default',
            $config['retry_after'] ?? 60,
            $config['after_commit'] ?? false,
        );
    }
}

<?php

namespace FNP\ElHybridQueue\Tests\Fixtures;

use Illuminate\Contracts\Redis\Factory;
use RuntimeException;

/**
 * Records the Lua calls that Laravel's RedisQueue makes to push jobs.
 */
class FakeRedis implements Factory
{
    /** @var array<string, array<int, string>> */
    public array $ready = [];

    /** @var array<string, array<int, array{int, string}>> */
    public array $delayed = [];

    /** Payloads containing this text are refused. */
    public ?string $refuse = null;

    public function connection($name = null)
    {
        return $this;
    }

    public function isCluster(): bool
    {
        return false;
    }

    public function eval($script, $numberOfKeys, ...$arguments): int
    {
        $payload = end($arguments);

        if ($this->refuse !== null && str_contains($payload, $this->refuse)) {
            throw new RuntimeException('Redis refused the job');
        }

        str_ends_with($arguments[0], ':delayed')
            ? $this->delayed[$arguments[0]][] = [$arguments[1], $payload]
            : $this->ready[$arguments[0]][] = $payload;

        return 1;
    }
}

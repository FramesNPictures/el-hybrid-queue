<?php

namespace FNP\ElHybridQueue\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class TestJob implements ShouldQueue
{
    use Queueable;

    public static array $handled = [];

    public function __construct(public string $name = 'job') {}

    public function tags(): array
    {
        return ['name:' . $this->name];
    }

    public function handle(): void
    {
        self::$handled[] = $this->name;
    }
}

<?php

namespace FNP\ElHybridQueue\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RenamedReminderJob implements ShouldQueue
{
    use Queueable;

    protected string $channel = 'mail';

    public function __construct(private string $name, public array $data = [])
    {
        $this->channel = 'sms';
    }

    public function handle(): void
    {
        TestJob::$handled[] = [static::class, $this->name, $this->channel, $this->data];
    }
}

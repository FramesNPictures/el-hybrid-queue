<?php

use FNP\ElHybridQueue\Tests\Fixtures\FakeRedis;
use FNP\ElHybridQueue\Tests\Fixtures\TestJob;
use FNP\ElHybridQueue\Tests\TestCase;
use Illuminate\Support\Facades\DB;

uses(TestCase::class)->beforeEach(function (): void {
    TestJob::$handled = [];
    $this->freezeSecond();
    $this->redis = new FakeRedis();
    $this->app->instance('redis', $this->redis);
})->in(__DIR__);

function storedJobs(): Illuminate\Support\Collection
{
    return DB::table('jobs_hybrid')->orderBy('id')->get();
}

function configureHybrid(array $config): void
{
    foreach ($config as $key => $value) {
        config()->set("queue.connections.hybrid.{$key}", $value);
    }
}

<?php

use FNP\ElHybridQueue\ElHybridQueueModule;
use FNP\ElHybridQueue\Tests\Fixtures\TestJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $migration = require __DIR__ . '/../database/migrations/2026_01_01_000000_create_jobs_hybrid_table.php';

    // A second table with the same structure.
    Schema::rename('jobs_hybrid', 'jobs_hybrid_reports');
    Schema::table('jobs_hybrid_reports', function ($table): void {
        $table->dropIndex('jobs_hybrid_queue_index');
        $table->dropIndex('jobs_hybrid_available_at_index');
    });
    $migration->up();

    config()->set('queue.connections.hybrid-reports', [
        'driver' => 'hybrid',
        'table' => 'jobs_hybrid_reports',
        'queue' => 'reports',
        'destination' => 'database',
        'lookahead' => 60,
        'schedule' => '*/5 * * * *',
    ]);

    TestJob::dispatch('mail')->delay(now()->addDay());
    TestJob::dispatch('report')->onConnection('hybrid-reports')->delay(now()->addDay());
});

it('keeps the jobs of each connection in its own table', function (): void {
    expect(DB::table('jobs_hybrid')->pluck('queue')->all())->toBe(['default'])
        ->and(DB::table('jobs_hybrid_reports')->pluck('queue')->all())->toBe(['reports']);
});

it('relays all connections to their own destination', function (): void {
    $this->travel(1)->days();
    $this->artisan('queue:hybrid')->assertSuccessful();

    expect(DB::table('jobs_hybrid')->count())->toBe(0)
        ->and(DB::table('jobs_hybrid_reports')->count())->toBe(0)
        ->and($this->redis->ready['queues:default'])->toHaveCount(1)
        ->and(DB::table('jobs')->pluck('queue')->all())->toBe(['reports']);
});

it('uses the lookahead of each connection', function (): void {
    $this->travel(86400 - 120)->seconds();
    $this->artisan('queue:hybrid')->assertSuccessful();

    expect(DB::table('jobs_hybrid')->count())->toBe(0)
        ->and(DB::table('jobs_hybrid_reports')->count())->toBe(1);
});

it('relays only the given connections', function (): void {
    $this->travel(1)->days();
    $this->artisan('queue:hybrid', ['connection' => ['hybrid-reports']])->assertSuccessful();

    expect(DB::table('jobs_hybrid')->count())->toBe(1)
        ->and(DB::table('jobs_hybrid_reports')->count())->toBe(0);
});

it('relays the other connections when one is broken', function (): void {
    Schema::drop('jobs_hybrid');

    $this->travel(1)->days();
    $this->artisan('queue:hybrid')->assertFailed();

    expect(DB::table('jobs_hybrid_reports')->count())->toBe(0);
});

it('schedules each connection separately', function (): void {
    app()->forgetInstance(Schedule::class);
    app()->getProvider(ElHybridQueueModule::class)->defineSchedule(app(Schedule::class));

    expect(collect(app(Schedule::class)->events())->pluck('expression')->all())->toBe(['* * * * *', '*/5 * * * *']);
});

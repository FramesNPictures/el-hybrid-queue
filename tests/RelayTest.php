<?php

use FNP\ElHybridQueue\Tests\Fixtures\TestJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

it('only moves jobs that are due within the lookahead', function (): void {
    TestJob::dispatch('soon')->delay(now()->addDay());
    TestJob::dispatch('far')->delay(now()->addMonth());
    $payload = storedJobs()[0]->payload;

    $this->artisan('hybrid-queue:relay')->assertSuccessful();
    expect(storedJobs())->toHaveCount(2);

    $this->travel(86400 - 120)->seconds();
    $this->artisan('hybrid-queue:relay')->assertSuccessful();

    expect(storedJobs())->toHaveCount(1)
        ->and($this->redis->delayed['queues:default:delayed'])->toBe([
            [now()->addSeconds(120)->getTimestamp(), $payload],
        ]);
});

it('moves overdue jobs without a delay', function (): void {
    TestJob::dispatch()->delay(now()->addDay());

    $this->travel(2)->days();
    $this->artisan('hybrid-queue:relay')->assertSuccessful();

    expect(storedJobs())->toBeEmpty()
        ->and($this->redis->ready['queues:default'])->toHaveCount(1);
});

it('moves more jobs than fit in one chunk', function (): void {
    foreach (range(1, 250) as $i) {
        TestJob::dispatch("job-{$i}")->delay(now()->addDay());
    }

    $this->travel(1)->days();
    $this->artisan('hybrid-queue:relay')->assertSuccessful();

    expect(storedJobs())->toBeEmpty()
        ->and($this->redis->ready['queues:default'])->toHaveCount(250);
});

it('keeps jobs that could not be moved and retries them after retry_after', function (): void {
    TestJob::dispatch('poison')->delay(now()->addDay());
    TestJob::dispatch('fine')->delay(now()->addDay());
    $this->travel(1)->days();

    $this->redis->refuse = 'poison';
    $this->artisan('hybrid-queue:relay')->assertFailed();
    expect(storedJobs())->toHaveCount(1)
        ->and($this->redis->ready['queues:default'])->toHaveCount(1);

    $this->redis->refuse = null;
    $this->artisan('hybrid-queue:relay')->assertSuccessful();
    expect(storedJobs())->toHaveCount(1);

    $this->travel(90)->seconds();
    $this->artisan('hybrid-queue:relay')->assertSuccessful();
    expect(storedJobs())->toBeEmpty()
        ->and($this->redis->ready['queues:default'])->toHaveCount(2);
});

it('leaves rows reserved by another relay alone', function (): void {
    TestJob::dispatch()->delay(now()->addDay());
    $this->travel(1)->days();
    DB::table('jobs_hybrid')->update(['reserved_at' => now()->getTimestamp()]);

    $this->artisan('hybrid-queue:relay')->assertSuccessful();

    expect(storedJobs())->toHaveCount(1)->and($this->redis->ready)->toBeEmpty();
});

it('fails for connections that are not hybrid', function (): void {
    $this->artisan('hybrid-queue:relay', ['connection' => ['database']])->assertFailed();
});

it('runs jobs end to end with a worker', function (string $connection): void {
    configureHybrid(['destination' => 'database']);

    TestJob::dispatch('later')->delay(now()->addWeek());
    TestJob::dispatch('now');

    $this->artisan('queue:work', ['connection' => $connection, '--stop-when-empty' => true, '--sleep' => 0]);
    expect(TestJob::$handled)->toBe(['now']);

    $this->travel(1)->weeks();
    $this->artisan('hybrid-queue:relay');
    $this->artisan('queue:work', ['connection' => $connection, '--stop-when-empty' => true, '--sleep' => 0]);

    expect(TestJob::$handled)->toBe(['now', 'later'])->and(Queue::size())->toBe(0);
})->with(['hybrid', 'database']);

describe('schedule', function (): void {
    $events = fn () => collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains($event->command, 'hybrid-queue:relay'))->values();

    $reschedule = function (): void {
        app()->forgetInstance(Schedule::class);
        app()->getProvider(FNP\ElHybridQueue\ElHybridQueueModule::class)->defineSchedule(app(Schedule::class));
    };

    it('relays every minute by default', function () use ($events): void {
        expect($events())->toHaveCount(1)
            ->and($events()[0]->expression)->toBe('* * * * *')
            ->and($events()[0]->command)->toContain('hybrid-queue:relay')->toContain('hybrid');
    });

    it('uses the configured cron expression', function () use ($events, $reschedule): void {
        configureHybrid(['schedule' => '*/5 * * * *']);
        $reschedule();

        expect($events()[0]->expression)->toBe('*/5 * * * *');
    });

    it('can be turned off', function () use ($events, $reschedule): void {
        configureHybrid(['schedule' => null]);
        $reschedule();

        expect($events())->toBeEmpty();
    });
});

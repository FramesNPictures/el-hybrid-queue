<?php

use FNP\ElHybridQueue\Tests\Fixtures\TestJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

it('sends immediate jobs straight to the destination', function (): void {
    TestJob::dispatch();

    expect(storedJobs())->toBeEmpty()
        ->and($this->redis->ready['queues:default'])->toHaveCount(1);

    // Laravel's Redis scripts fail on payloads without these.
    expect(json_decode($this->redis->ready['queues:default'][0], true))
        ->toMatchArray(['attempts' => 0])
        ->toHaveKeys(['id', 'uuid']);
});

it('sends jobs due within the lookahead to the destination with their delay', function (): void {
    TestJob::dispatch()->delay(300)->onQueue('mail');

    expect(storedJobs())->toBeEmpty()
        ->and($this->redis->delayed['queues:mail:delayed'][0][0])->toBe(now()->addSeconds(300)->getTimestamp());
});

it('stores later jobs in the database', function (): void {
    TestJob::dispatch()->delay(now()->addMonths(3))->onQueue('mail');

    expect($this->redis->delayed)->toBeEmpty()
        ->and(storedJobs())->toHaveCount(1)
        ->and(storedJobs()[0]->queue)->toBe('mail')
        ->and((int) storedJobs()[0]->available_at)->toBe(now()->addMonths(3)->getTimestamp());
});

it('stores every job when direct is disabled', function (): void {
    configureHybrid(['direct' => false]);

    TestJob::dispatch();

    expect(storedJobs())->toHaveCount(1)->and($this->redis->ready)->toBeEmpty();
});

it('splits bulk jobs by their delay', function (): void {
    Queue::bulk([new TestJob('now'), (new TestJob('later'))->delay(now()->addWeek())]);

    expect(storedJobs())->toHaveCount(1)
        ->and($this->redis->ready['queues:default'])->toHaveCount(1);
});

it('honours its own after_commit option', function (): void {
    configureHybrid(['after_commit' => true]);

    DB::transaction(function (): void {
        TestJob::dispatch();

        expect($this->redis->ready)->toBeEmpty();
    });

    expect($this->redis->ready['queues:default'])->toHaveCount(1);
});

it('adds the stored jobs to the sizes of the destination', function (): void {
    configureHybrid(['destination' => 'database']);

    TestJob::dispatch();
    TestJob::dispatch()->delay(now()->addWeek());

    expect(Queue::size())->toBe(2)
        ->and(Queue::pendingSize())->toBe(1)
        ->and(Queue::delayedSize())->toBe(1)
        ->and(Queue::clear())->toBe(2)
        ->and(Queue::size())->toBe(0);
});

it('includes both sides in queue inspection', function (): void {
    configureHybrid(['destination' => 'database']);

    TestJob::dispatch();
    TestJob::dispatch()->delay(now()->addWeek());

    expect(Queue::totalSize())->toBe(2)
        ->and(Queue::pendingJobs())->toHaveCount(1)
        ->and(Queue::allDelayedJobs())->toHaveCount(1);
})->skip(fn () => ! method_exists(Illuminate\Queue\DatabaseQueue::class, 'allDelayedJobs'), 'Laravel 13 only');

it('rejects unusable destinations', function (?string $destination): void {
    configureHybrid(['destination' => $destination]);

    TestJob::dispatch();
})->with([null, 'sync', 'hybrid'])->throws(InvalidArgumentException::class);

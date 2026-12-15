<?php

use FNP\ElHybridQueue\Tests\Fixtures\ReminderJob;
use FNP\ElHybridQueue\Tests\Fixtures\TestJob;
use Illuminate\Database\Eloquent\Relations\Relation;

beforeEach(function (): void {
    configureHybrid(['destination' => 'database']);
    config()->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
});

afterEach(fn () => Relation::morphMap([], false));

$relayAndWork = function (): void {
    test()->travel(14)->days();
    test()->artisan('queue:hybrid')->assertSuccessful();
    test()->artisan('queue:work', ['--queue' => 'default,mail', '--stop-when-empty' => true, '--sleep' => 0]);
};

it('stores and runs jobs from the dispatch helper', function () use ($relayAndWork): void {
    config()->set('queue.default', 'database');

    dispatch(new TestJob('helper'))->onConnection('hybrid')->onQueue('mail')->delay(now()->addDays(14));

    expect(storedJobs()->pluck('queue')->all())->toBe(['mail']);

    $relayAndWork();

    expect(storedJobs())->toBeEmpty()->and(TestJob::$handled)->toBe(['helper']);
});

it('stores and runs closures from the dispatch helper', function (array $morphMap) use ($relayAndWork): void {
    Relation::morphMap($morphMap, false);
    $name = 'closure';

    dispatch(function () use ($name): void {
        TestJob::$handled[] = $name;
    })->onConnection('hybrid')->delay(now()->addDays(14));

    expect(storedJobs())->toHaveCount(1);

    $relayAndWork();

    expect(storedJobs())->toBeEmpty()->and(TestJob::$handled)->toBe(['closure']);
})->with([
    'without a morph map' => [[]],
    'with a morph map' => [['reminder' => ReminderJob::class]],
]);

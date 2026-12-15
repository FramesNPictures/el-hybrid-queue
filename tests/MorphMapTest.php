<?php

use FNP\ElHybridQueue\SerializedClassNames;
use FNP\ElHybridQueue\Tests\Fixtures\EncryptedJob;
use FNP\ElHybridQueue\Tests\Fixtures\ReminderJob;
use FNP\ElHybridQueue\Tests\Fixtures\RenamedReminderJob;
use FNP\ElHybridQueue\Tests\Fixtures\TestJob;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    configureHybrid(['destination' => 'database']);
    Relation::morphMap(['reminder' => ReminderJob::class], false);
});

afterEach(fn () => Relation::morphMap([], false));

$relayAndWork = function (): void {
    test()->travel(1)->days();
    test()->artisan('queue:hybrid')->assertSuccessful();
    test()->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
};

it('stores the alias instead of the class', function (): void {
    ReminderJob::dispatch('a')->delay(now()->addDay());

    $payload = json_decode(storedJobs()[0]->payload, true);

    expect(storedJobs()[0]->payload)->not->toContain('ReminderJob')
        ->and($payload['displayName'])->toBe('reminder')
        ->and($payload['data']['commandName'])->toBe('reminder')
        ->and($payload['data']['command'])->toContain('reminder');
});

it('gives the destination the original payload', function (): void {
    configureHybrid(['destination' => 'redis']);
    $original = null;
    Queue::createPayloadUsing(fn (): array => ['float' => 1.0, 'object' => new stdClass(), 'text' => 'zażółć']);
    Event::listen(function (JobQueued $event) use (&$original): void {
        $original = $event->payload;
    });

    try {
        ReminderJob::dispatch('a')->delay(now()->addDay());
    } finally {
        Queue::createPayloadUsing(null);
    }

    $this->travel(1)->days();
    $this->artisan('queue:hybrid')->assertSuccessful();

    expect(storedJobs())->toBeEmpty()
        ->and($this->redis->ready['queues:default'])->toBe([$original]);
});

it('runs a job whose class was renamed while it was waiting', function () use ($relayAndWork): void {
    // Data that looks like serialized classes or private properties must not change.
    $data = [
        'text' => 'O:8:"reminder":0:{} ' . ReminderJob::class,
        'binary' => "\0" . ReminderJob::class . "\0name",
        "\0reminder\0key" => 'zażółć "; }',
        'nested' => [1, 1.5, true, null, (object) ['a' => 'b']],
    ];

    ReminderJob::dispatch('a', $data)->delay(now()->addDay());

    Relation::morphMap(['reminder' => RenamedReminderJob::class], false);
    $relayAndWork();

    expect(TestJob::$handled)->toEqual([[RenamedReminderJob::class, 'a', 'sms', $data]]);
});

it('renames chained jobs', function () use ($relayAndWork): void {
    configureHybrid(['lookahead' => 0]);

    Bus::chain([
        (new TestJob('first'))->delay(now()->addDay()),
        new ReminderJob('second'),
        new ReminderJob('third'),
    ])->dispatch();

    expect(storedJobs()[0]->payload)->not->toContain('ReminderJob')->toContain('TestJob');

    Relation::morphMap(['reminder' => RenamedReminderJob::class], false);
    $relayAndWork();

    expect(TestJob::$handled)->toBe([
        'first',
        [RenamedReminderJob::class, 'second', 'sms', []],
        [RenamedReminderJob::class, 'third', 'sms', []],
    ]);
});

it('supports encrypted jobs', function () use ($relayAndWork): void {
    config()->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
    Relation::morphMap(['encrypted' => EncryptedJob::class], false);
    EncryptedJob::dispatch('secret')->delay(now()->addDay());

    $command = json_decode(storedJobs()[0]->payload)->data->command;

    expect($command)->not->toStartWith('O:')
        ->and(decrypt($command))->toContain('@encrypted')->not->toContain('EncryptedJob');

    $relayAndWork();

    expect(TestJob::$handled)->toBe(['secret']);
});

it('does not touch jobs without an alias', function (): void {
    TestJob::dispatch()->delay(now()->addDay());

    expect(json_decode(storedJobs()[0]->payload, true))
        ->not->toHaveKey('morphed')
        ->toMatchArray(['displayName' => TestJob::class]);
});

it('leaves string based jobs alone', function (): void {
    Queue::later(now()->addDay(), 'Handler@run', ['command' => 'not serialized']);

    expect(json_decode(storedJobs()[0]->payload, true)['data'])->toBe(['command' => 'not serialized']);
});

it('keeps the job when its alias is gone', function (): void {
    ReminderJob::dispatch('a')->delay(now()->addDay());
    Relation::morphMap([], false);

    $this->travel(1)->days();
    $this->artisan('queue:hybrid')->assertFailed();

    expect(storedJobs())->toHaveCount(1);
});

it('reproduces every kind of serialized value', function (): void {
    $object = new ArrayObject([1, 'two' => [3.5, -0.0, INF, true, null, '', 'ż";}']]);
    $value = [$object, $object, new ReminderJob('x'), RoundingModeFixture::Up];
    $value[] = &$value[0];

    expect(SerializedClassNames::rename(serialize($value), fn ($class) => $class))->toBe(serialize($value));
});

it('rejects malformed data', function (): void {
    SerializedClassNames::rename('O:3:"Foo":1:{s:1:"a"', fn ($class) => $class);
})->throws(UnexpectedValueException::class);

enum RoundingModeFixture
{
    case Up;
}

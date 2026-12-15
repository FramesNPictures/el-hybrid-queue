<?php

use Aws\CommandInterface;
use Aws\Result;
use FNP\ElHybridQueue\Tests\Fixtures\TestJob;
use Illuminate\Queue\BeanstalkdQueue;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Connectors\RedisConnector as HorizonConnector;
use Laravel\Horizon\Events\JobPending;
use Laravel\Horizon\Events\JobPushed;
use Pheanstalk\Contract\PheanstalkManagerInterface;
use Pheanstalk\Contract\PheanstalkPublisherInterface;
use Pheanstalk\Contract\PheanstalkSubscriberInterface;

function fakeSqs(): ArrayObject
{
    $sent = new ArrayObject();

    config()->set('queue.connections.sqs.handler', function (CommandInterface $command) use ($sent) {
        $sent[] = $command->toArray();

        return GuzzleHttp\Promise\Create::promiseFor(new Result(['MessageId' => 'id']));
    });

    configureHybrid(['destination' => 'sqs', 'lookahead' => 3600]);

    return $sent;
}

it('limits the lookahead to what SQS can delay', function (): void {
    $sent = fakeSqs();

    TestJob::dispatch()->delay(901);
    expect($sent)->toHaveCount(0)->and(storedJobs())->toHaveCount(1);

    $this->travel(1)->seconds();
    $this->artisan('hybrid-queue:relay')->assertSuccessful();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]['DelaySeconds'])->toBe(900)
        ->and($sent[0]['QueueUrl'])->toEndWith('/default');
});

it('holds SQS FIFO jobs until they are due and keeps their message group', function (): void {
    $sent = fakeSqs();

    $job = (new TestJob())->onQueue('orders.fifo')->delay(60);
    $job->messageGroup = 'customer-1';
    dispatch($job);

    $this->artisan('hybrid-queue:relay')->assertSuccessful();
    expect($sent)->toHaveCount(0)->and(storedJobs())->toHaveCount(1);

    $this->travel(60)->seconds();
    $this->artisan('hybrid-queue:relay')->assertSuccessful();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]['MessageGroupId'])->toBe('customer-1')
        ->and($sent[0]['MessageDeduplicationId'])->not->toBeEmpty()
        ->and($sent[0])->not->toHaveKey('DelaySeconds');
});

it('pushes delayed jobs to beanstalkd', function (): void {
    $pheanstalk = Mockery::mock(implode(',', [
        PheanstalkManagerInterface::class, PheanstalkPublisherInterface::class, PheanstalkSubscriberInterface::class,
    ]));
    $pheanstalk->shouldReceive('useTube')->once()->withArgs(fn ($tube) => $tube->value === 'mail');
    $pheanstalk->shouldReceive('put')->once()->withArgs(
        fn ($payload, $priority, $delay, $ttr) => str_contains($payload, 'TestJob') && $delay === 120 && $ttr === 45
    );

    Queue::addConnector('beanstalkd', fn () => new class($pheanstalk) implements ConnectorInterface
    {
        public function __construct(private $pheanstalk) {}

        public function connect(array $config)
        {
            return new BeanstalkdQueue($this->pheanstalk, $config['queue'], $config['retry_after']);
        }
    });
    configureHybrid(['destination' => 'beanstalkd']);

    TestJob::dispatch()->delay(now()->addDay())->onQueue('mail');
    $this->travel(86400 - 120)->seconds();
    $this->artisan('hybrid-queue:relay')->assertSuccessful();

    expect(storedJobs())->toBeEmpty();
});

it('keeps the Horizon tags and events', function (): void {
    Event::fake([JobPending::class, JobPushed::class]);
    Queue::addConnector('redis', fn () => new HorizonConnector($this->redis));

    TestJob::dispatch('direct');
    TestJob::dispatch('stored')->delay(now()->addDay());
    $this->travel(86400 - 60)->seconds();
    $this->artisan('hybrid-queue:relay')->assertSuccessful();

    $direct = json_decode($this->redis->ready['queues:default'][0], true);
    $stored = json_decode($this->redis->delayed['queues:default:delayed'][0][1], true);

    expect($direct)->toMatchArray(['type' => 'job', 'tags' => ['name:direct'], 'id' => $direct['uuid']])
        ->and($stored)->toMatchArray(['type' => 'job', 'tags' => ['name:stored'], 'id' => $stored['uuid']]);

    Event::assertDispatched(JobPending::class, 2);
    Event::assertDispatched(JobPushed::class, 2);
    Event::assertDispatched(JobPushed::class, fn ($event) => $event->connectionName === 'redis' && $event->queue === 'default');
});

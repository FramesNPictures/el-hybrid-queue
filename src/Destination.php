<?php

namespace FNP\ElHybridQueue;

use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\BeanstalkdQueue;
use Illuminate\Queue\NullQueue;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\SqsQueue;
use Illuminate\Queue\SyncQueue;
use InvalidArgumentException;
use Laravel\Horizon\Events\JobPending;
use Laravel\Horizon\Events\JobPushed;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\RedisQueue as HorizonQueue;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\TubeName;

/**
 * Pushes already serialized payloads, with a delay, onto another queue connection.
 *
 * Laravel's queue contract can only delay job objects, not raw payloads. Creating
 * the jobs again would change their UUIDs and reload their models, so each driver's
 * own way of storing a delayed payload is used instead.
 */
class Destination
{
    /** The longest delay SQS accepts, in seconds. */
    protected const SQS_MAX_DELAY = 900;

    public function __construct(public readonly Queue $queue)
    {
        // These accept raw payloads without doing anything, which would lose the jobs.
        if ($queue instanceof SyncQueue || $queue instanceof NullQueue) {
            throw new InvalidArgumentException(
                'A hybrid queue cannot use [' . $queue::class . '] as its destination.'
            );
        }
    }

    /**
     * The longest delay, in seconds, the destination can apply. Zero means that
     * jobs can only be handed over once they are due.
     */
    public function maxDelay(): int
    {
        return match (true) {
            $this->queue instanceof RedisQueue, $this->queue instanceof BeanstalkdQueue => PHP_INT_MAX,
            $this->queue instanceof SqsQueue => self::SQS_MAX_DELAY,
            default => 0,
        };
    }

    /**
     * SQS does not support per-message delays on FIFO queues.
     */
    public function hasFifoQueues(): bool
    {
        return $this->queue instanceof SqsQueue;
    }

    /**
     * Add what the destination derives from the job object, while we still have it.
     */
    public function prepare(string $payload, mixed $job, string $queue): string
    {
        if ($this->queue instanceof HorizonQueue) {
            return (new JobPayload($payload))->prepare($job)->value;
        }

        if ($this->queue instanceof SqsQueue
            && $options = $this->queue->getQueueableOptions($job, $queue, $payload)) {
            $decoded = json_decode($payload);
            $decoded->sqsOptions = $options;

            return json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        }

        return $payload;
    }

    public function push(string $payload, string $queue, int $delay = 0): mixed
    {
        return match (true) {
            $this->queue instanceof HorizonQueue => $this->pushToHorizon($payload, $queue, $delay),
            $this->queue instanceof RedisQueue => $this->pushToRedis($payload, $queue, $delay),
            $this->queue instanceof BeanstalkdQueue => $this->pushToBeanstalkd($payload, $queue, $delay),
            $this->queue instanceof SqsQueue => $this->pushToSqs($payload, $queue, $delay),
            default => $this->queue->pushRaw($payload, $queue),
        };
    }

    protected function pushToRedis(string $payload, string $queue, int $delay): mixed
    {
        if ($delay <= 0) {
            return $this->queue->pushRaw($payload, $queue);
        }

        // laterRaw() is protected, but it is what RedisQueue::later() itself uses.
        return (fn () => $this->laterRaw($delay, $payload, $queue))->call($this->queue);
    }

    /**
     * Mirrors Horizon's later(). Its pushRaw() is avoided because it would overwrite
     * the job type, tags and silenced flag set by prepare().
     */
    protected function pushToHorizon(string $payload, string $queue, int $delay): mixed
    {
        return (function () use ($payload, $queue, $delay) {
            $this->event($this->getQueue($queue), new JobPending($payload));

            $id = $delay > 0
                ? $this->laterRaw($delay, $payload, $queue)
                : RedisQueue::pushRaw($payload, $queue);

            $this->event($this->getQueue($queue), new JobPushed($payload));

            return $id;
        })->call($this->queue);
    }

    protected function pushToBeanstalkd(string $payload, string $queue, int $delay): mixed
    {
        if ($delay <= 0) {
            return $this->queue->pushRaw($payload, $queue);
        }

        return (function () use ($payload, $queue, $delay) {
            $this->pheanstalk->useTube(new TubeName($this->getQueue($queue)));

            return $this->pheanstalk->put($payload, Pheanstalk::DEFAULT_PRIORITY, $delay, $this->timeToRun);
        })->call($this->queue);
    }

    protected function pushToSqs(string $payload, string $queue, int $delay): mixed
    {
        $options = json_decode($payload, true)['sqsOptions']
            ?? $this->queue->getQueueableOptions(null, $queue, $payload);

        if ($delay > 0) {
            $options['DelaySeconds'] = $delay;
        }

        return $this->queue->pushRaw($payload, $queue, $options);
    }
}

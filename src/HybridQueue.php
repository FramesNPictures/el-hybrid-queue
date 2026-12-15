<?php

namespace FNP\ElHybridQueue;

use Closure;
use Illuminate\Contracts\Queue\ClearableQueue;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Database\Connection;
use Illuminate\Queue\Attributes\Delay;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Throwable;

/**
 * Laravel's database queue for jobs that are due later, combined with another
 * queue connection for jobs that are due soon. Workers only ever read the latter.
 */
class HybridQueue extends DatabaseQueue
{
    /** How many rows a relay reserves at a time. */
    protected const RELAY_CHUNK = 100;

    /**
     * @param  string  $destination  Name of the queue connection that workers consume
     * @param  int  $lookahead  How many seconds before it is due a job may be moved
     * @param  bool  $direct  Whether jobs due within the lookahead skip the database
     */
    public function __construct(
        protected Factory $manager,
        protected string $destination,
        protected int $lookahead,
        protected bool $direct,
        Connection $database,
        $table,
        $default = 'default',
        $retryAfter = 60,
        $dispatchAfterCommit = false,
    ) {
        parent::__construct($database, $table, $default, $retryAfter, $dispatchAfterCommit);
    }

    /**
     * Move every job that is due within the lookahead to the destination.
     *
     * Delivery is at-least-once: a process killed between pushing a job and
     * deleting its row leaves the row to be relayed again after retry_after.
     *
     * @param  Closure(Throwable): void  $onError  Called for each job that could not be moved
     * @return int The number of jobs moved
     */
    public function relay(Closure $onError): int
    {
        $total = 0;

        do {
            $expiresAt = $this->currentTime() + $this->retryAfter;
            $records = $this->reserveDueRecords();
            $moved = 0;

            foreach ($records as $record) {
                // Another relay may take over the remaining rows from this point.
                if ($this->currentTime() >= $expiresAt) {
                    break;
                }

                try {
                    $this->destination()->push(
                        $this->morphedPayload()->toClasses($record->payload),
                        $record->queue,
                        max(0, $record->available_at - $this->currentTime()),
                    );

                    $this->database->table($this->table)->where('id', $record->id)->delete();

                    $moved++;
                } catch (Throwable $e) {
                    // The row stays reserved, so it is retried after retry_after
                    // without holding up the jobs behind it.
                    $onError($e);
                }
            }

            $total += $moved;
        } while ($moved > 0 && $records->count() === static::RELAY_CHUNK);

        return $total;
    }

    public function pop($queue = null, $index = 0)
    {
        return $this->destination()->queue->pop($this->getQueue($queue), $index);
    }

    public function bulk($jobs, $data = '', $queue = null): void
    {
        foreach ((array) $jobs as $job) {
            $delay = $this->delayOf($job);

            isset($delay)
                ? $this->later($delay, $job, $data, $queue)
                : $this->push($job, $data, $queue);
        }
    }

    public function clear($queue = null)
    {
        $destination = $this->destination()->queue;

        return parent::clear($queue)
            + ($destination instanceof ClearableQueue ? $destination->clear($this->getQueue($queue)) : 0);
    }

    public function size($queue = null)
    {
        return parent::size($queue) + $this->destination()->queue->size($this->getQueue($queue));
    }

    public function pendingSize($queue = null)
    {
        return parent::pendingSize($queue) + $this->destination()->queue->pendingSize($this->getQueue($queue));
    }

    public function delayedSize($queue = null)
    {
        return parent::delayedSize($queue) + $this->destination()->queue->delayedSize($this->getQueue($queue));
    }

    public function reservedSize($queue = null)
    {
        return parent::reservedSize($queue) + $this->destination()->queue->reservedSize($this->getQueue($queue));
    }

    public function creationTimeOfOldestPendingJob($queue = null)
    {
        return collect([
            parent::creationTimeOfOldestPendingJob($queue),
            $this->destination()->queue->creationTimeOfOldestPendingJob($this->getQueue($queue)),
        ])->filter()->min();
    }

    // The methods below only exist in the parent on Laravel 13, where they are used for queue inspection.

    public function totalSize()
    {
        return parent::totalSize() + $this->destination()->queue->totalSize();
    }

    public function totalPendingSize()
    {
        return parent::totalPendingSize() + $this->destination()->queue->totalPendingSize();
    }

    public function totalDelayedSize()
    {
        return parent::totalDelayedSize() + $this->destination()->queue->totalDelayedSize();
    }

    public function totalReservedSize()
    {
        return parent::totalReservedSize() + $this->destination()->queue->totalReservedSize();
    }

    public function pendingJobs($queue = null): Collection
    {
        return parent::pendingJobs($queue)->concat($this->destination()->queue->pendingJobs($this->getQueue($queue)));
    }

    public function delayedJobs($queue = null): Collection
    {
        return parent::delayedJobs($queue)->concat($this->destination()->queue->delayedJobs($this->getQueue($queue)));
    }

    public function reservedJobs($queue = null): Collection
    {
        return parent::reservedJobs($queue)->concat($this->destination()->queue->reservedJobs($this->getQueue($queue)));
    }

    public function allPendingJobs(): Collection
    {
        return parent::allPendingJobs()->concat($this->destination()->queue->allPendingJobs());
    }

    public function allDelayedJobs(): Collection
    {
        return parent::allDelayedJobs()->concat($this->destination()->queue->allDelayedJobs());
    }

    public function allReservedJobs(): Collection
    {
        return parent::allReservedJobs()->concat($this->destination()->queue->allReservedJobs());
    }

    /**
     * Every push, later, pushRaw and release of the parent ends up here.
     */
    protected function pushToDatabase($queue, $payload, $delay = 0, $attempts = 0)
    {
        $seconds = max(0, $this->secondsUntil($delay));
        $name = $this->getQueue($queue);

        if ($this->direct && $seconds <= $this->lookaheadFor($name)) {
            return $this->destination()->push($payload, $name, $seconds);
        }

        return parent::pushToDatabase($queue, $this->morphedPayload()->toAliases($payload), $delay, $attempts);
    }

    protected function createPayload($job, $queue, $data = '', $delay = null)
    {
        return $this->destination()->prepare(
            parent::createPayload($job, $queue, $data, $delay),
            $job,
            $queue
        );
    }

    /**
     * Redis workers need these two keys in the payload. Other drivers ignore them.
     */
    protected function createPayloadArray($job, $queue, $data = '')
    {
        $payload = parent::createPayloadArray($job, $queue, $data);

        return [...$payload, 'id' => $payload['uuid'], 'attempts' => 0];
    }

    /**
     * Reserve rows in a short transaction, so that no locks are held while
     * talking to the destination.
     */
    protected function reserveDueRecords(): Collection
    {
        return $this->database->transaction(function (): Collection {
            $now = $this->currentTime();

            $records = $this->database->table($this->table)
                ->lock($this->getLockForPopping())
                ->where('available_at', '<=', $now + $this->lookaheadFor())
                ->where(fn ($query) => $query
                    ->whereNull('reserved_at')
                    ->orWhere('reserved_at', '<=', $now - $this->retryAfter))
                ->when($this->destination()->hasFifoQueues(), fn ($query) => $query
                    ->where(fn ($query) => $query
                        ->where('available_at', '<=', $now)
                        ->orWhere('queue', 'not like', '%.fifo')))
                ->orderBy('available_at')
                ->orderBy('id')
                ->limit(static::RELAY_CHUNK)
                ->get();

            $this->database->table($this->table)
                ->whereIn('id', $records->pluck('id'))
                ->update(['reserved_at' => $now]);

            return $records;
        }, 3);
    }

    /**
     * The lookahead, limited to the delay that the destination can apply.
     */
    protected function lookaheadFor(?string $queue = null): int
    {
        $destination = $this->destination();

        if ($queue !== null && $destination->hasFifoQueues() && str_ends_with($queue, '.fifo')) {
            return 0;
        }

        return min($this->lookahead, $destination->maxDelay());
    }

    protected function destination(): Destination
    {
        if ($this->destination === $this->connectionName) {
            throw new InvalidArgumentException(
                "The hybrid queue connection [{$this->connectionName}] cannot be its own destination."
            );
        }

        return new Destination($this->manager->connection($this->destination));
    }

    protected function morphedPayload(): MorphedPayload
    {
        return new MorphedPayload($this->container);
    }

    protected function delayOf(mixed $job): mixed
    {
        if ( ! is_object($job)) {
            return null;
        }

        // Laravel 13 can also declare the delay with an attribute.
        return method_exists($this, 'getAttributeValue')
            ? $this->getAttributeValue($job, Delay::class, 'delay')
            : ($job->delay ?? null);
    }
}

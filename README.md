# El Hybrid Queue

A Laravel queue driver for jobs that are due days, weeks or months ahead.

Jobs are stored with Laravel's own database queue. Once a minute, a scheduled command moves the jobs
that are due soon to another queue connection (Redis, Beanstalkd or SQS), and your workers read only
that one. Nothing polls the database in between, and delays are not limited by the destination, such as
the 15 minutes of SQS.

```
dispatch ──┬─ due within the lookahead ───────────────► Redis / Beanstalkd / SQS ──► workers
           └─ due later ──► jobs_hybrid ──(every minute)──►┘
```

## Requirements

- PHP 8.2+
- Laravel 12 or 13
- The [Laravel scheduler](https://laravel.com/docs/scheduling#running-the-scheduler) running in production

## Installation

```bash
composer require framesnpictures/el-hybrid-queue
php artisan vendor:publish --tag=hybrid-queue-migrations
php artisan migrate
```

Add a connection to `config/queue.php`:

```php
'connections' => [

    'hybrid' => [
        'driver' => 'hybrid',
        'connection' => env('DB_QUEUE_CONNECTION'),
        'table' => 'jobs_hybrid',
        'queue' => 'default',
        'retry_after' => 90,
        'after_commit' => false,

        'destination' => env('HYBRID_QUEUE_DESTINATION', 'redis'),
        'lookahead' => (int) env('HYBRID_QUEUE_LOOKAHEAD', 300),
        'schedule' => env('HYBRID_QUEUE_SCHEDULE', '* * * * *'),
        'direct' => true,
    ],

    // 'redis' => [...], as usual
],
```

## Usage

**1. Choose when to use it.** Either make it the default connection in `.env`:

```dotenv
QUEUE_CONNECTION=hybrid
HYBRID_QUEUE_DESTINATION=redis
```

or keep your current default and pick it per job:

```php
SendRenewalReminder::dispatch($subscription)
    ->onConnection('hybrid')
    ->delay(now()->addMonths(11));
```

**2. Dispatch jobs as usual.** Delays, queue names, batches, delayed notifications and queued mail need no
special code:

```php
// Due now: goes straight to the destination
ProcessOrder::dispatch($order);

// Due in 11 months: waits in the jobs_hybrid table
SendRenewalReminder::dispatch($subscription)->delay(now()->addMonths(11));

// On a named queue
SendInvoice::dispatch($invoice)->onQueue('mail')->delay(now()->addWeeks(2));

// Notifications
$user->notify((new TrialEnding)->delay(now()->addDays(12)));
```

**3. Run the scheduler**, which moves stored jobs to the destination. In production, add Laravel's usual
cron entry:

```cron
* * * * * cd /path-to-your-project && php artisan schedule:run >> /dev/null 2>&1
```

Locally, use `php artisan schedule:work`.

**4. Run workers on the destination**, listing the queue names you dispatch to:

```bash
php artisan queue:work redis --queue=default,mail
```

### Checking that it works

```bash
php artisan schedule:list         # lists hybrid-queue:relay
php artisan hybrid-queue:relay    # moves due jobs now and prints how many
```

## Options

The first group works as in Laravel's `database` driver. `retry_after` applies to the relay, not to
your jobs: rows that could not be moved are tried again after this many seconds.

| Option | Default | Description |
| --- | --- | --- |
| `destination` | required | Name of the queue connection that jobs are moved to. |
| `lookahead` | `300` | How many seconds before it is due a job is moved. The destination holds it for the remaining time. |
| `schedule` | `* * * * *` | Cron expression for the relay. Set it to `null` to schedule `hybrid-queue:relay` yourself. |
| `direct` | `true` | Send jobs that are already due within the lookahead straight to the destination. With `false` every job is stored first, so even immediate jobs wait for the next relay. |

Keep `lookahead` comfortably longer than the interval of `schedule`. Otherwise jobs can become due
between two relays and run late.

You can define several hybrid connections. Give each its own table.

## Workers

Run workers on the destination, so that its own options and Horizon apply:

```bash
php artisan queue:work redis
```

`queue:work hybrid` also works and reads from the destination. `queue:clear hybrid` clears the given queue
in **both** the table and the destination.

Once a job has been moved, it belongs to the destination. Retries, `release()` and failed jobs are handled
there, within its limits.

## Destinations

| Destination | Notes |
| --- | --- |
| Redis | Including Horizon: tags, job types and dashboard events are kept. |
| Beanstalkd | |
| SQS | The lookahead is limited to 900 seconds, the longest delay SQS supports. |
| SQS FIFO | FIFO queues have no per-message delay, so jobs are moved once they are due and can start up to one relay interval late. Message groups and deduplication IDs are kept. |
| Other drivers | Moved once they are due, as with FIFO. `sync` and `null` are rejected. |

## Good to know

- **Jobs can run twice in rare cases.** If the relay is killed after pushing a job but before deleting its row,
  the job is pushed again. As with any Laravel queue, jobs should be idempotent.
- **Do not share the table with a `database` connection.** The relay moves every row in its table, and
  `queue:work database` would run hybrid jobs. The payloads of plain `database` jobs also lack the fields
  that Redis workers need.
- **Relaying by hand:** `php artisan hybrid-queue:relay [connection]`. Running several relays at once is safe.
  The command reports errors to your exception handler and exits with a failure if any job could not be moved.
- **Stored jobs are serialized.** As with any delayed job, renaming or changing a job class breaks the jobs already
  waiting, which matters more when they wait for months.

## Testing

```bash
composer test
composer lint
```

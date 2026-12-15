# El Hybrid Queue

[![Tests](https://github.com/FramesNPictures/el-hybrid-queue/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/FramesNPictures/el-hybrid-queue/actions/workflows/tests.yml)

A Laravel queue driver for jobs that are due days, weeks or months ahead.

Jobs are stored with Laravel's own database queue. Once a minute, a scheduled command moves the jobs
that are due soon to another queue connection (Redis, Beanstalkd or SQS), and your workers read only
that one.

```
dispatch ──┬─ due within the lookahead ───────────────► Redis / Beanstalkd / SQS ──► workers
           └─ due later ──► jobs_hybrid ──(every minute)──►┘
```

## Why a hybrid queue?

Laravel lets you delay a job by any amount of time, but none of the usual queues is a good place to keep it
for months:

| Queue | Problem with long delays |
| --- | --- |
| Redis | Every waiting job, with its full payload, stays in **memory** until it is due. A large backlog of future jobs takes up RAM for months, and jobs can be lost if Redis is flushed, evicts keys or runs without persistence. |
| SQS | A message can be delayed by **15 minutes** at most, and is kept for 14 days at most. |
| Beanstalkd | Waiting jobs are also held in **memory**, and are lost on a restart unless the binlog is enabled. |
| Database | Holds any number of jobs for any time, but every worker keeps **polling** the table, every few seconds by default, even if nothing is due for weeks. |

This package uses each for what it does well. The database holds the jobs that are far away, where storage is
cheap, durable and included in your backups. The fast queue holds only the jobs for the next few minutes, so it
stays small and its delay limit no longer matters. The table is queried once a minute, however many workers
you run.

If your delays are short and few, you do not need this package: use Redis or SQS directly.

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

Laravel's `dispatch()` helper works the same way:

```php
// On the default connection
dispatch(new SendRenewalReminder($subscription))->delay(now()->addMonths(11));

// On a specific hybrid connection and queue
dispatch(new SendRenewalReminder($subscription))
    ->onConnection('hybrid')
    ->onQueue('mail')
    ->delay(now()->addMonths(11));

// A closure
dispatch(function () use ($user) {
    $user->update(['trial_ended' => true]);
})->onConnection('hybrid')->delay(now()->addDays(14));
```

For long delays, prefer a job class over a closure. A closure's code is stored in the table, so later fixes to it do
not reach the jobs already waiting. It is also signed with your `APP_KEY`, so those jobs fail if the key changes.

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
php artisan schedule:list    # lists queue:hybrid
php artisan queue:hybrid     # moves due jobs now and prints how many
```

## Multiple hybrid queues

You can define as many hybrid connections as you need, for example to use different destinations or to keep a
busy type of job apart. Each needs its **own table**:

```php
// config/queue.php
'connections' => [

    'hybrid' => [
        'driver' => 'hybrid',
        'table' => 'jobs_hybrid',
        'queue' => 'default',
        'retry_after' => 90,
        'destination' => 'redis',
        'lookahead' => 300,
    ],

    'hybrid-reports' => [
        'driver' => 'hybrid',
        'table' => 'jobs_hybrid_reports',
        'queue' => 'reports',
        'retry_after' => 90,
        'destination' => 'sqs',
        'lookahead' => 600,
        'schedule' => '*/5 * * * *',
    ],
],
```

```php
BuildYearlyReport::dispatch()->onConnection('hybrid-reports')->delay(now()->addYear());
```

Nothing has to be registered. `queue:hybrid` finds every connection that uses the `hybrid` driver:

```bash
php artisan queue:hybrid                   # all hybrid connections
php artisan queue:hybrid hybrid-reports    # only this one
```

The scheduler runs each connection separately, at its own `schedule`. If one connection fails, the others are
still processed, and the command exits with a failure.

Do not let two connections share a table: either one would move all of the rows, to its own destination.

### Migration for another table

The published migration creates `jobs_hybrid`. For every other table, run
`php artisan make:migration create_jobs_hybrid_reports_table` and use the same structure:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jobs_hybrid_reports', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedSmallInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at')->index();
            $table->unsignedInteger('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jobs_hybrid_reports');
    }
};
```

These are the columns of Laravel's own `jobs` table. The index on `available_at` is the only addition, and keeps
the relay fast when many jobs are waiting.

## Job aliases (morph map)

A stored job normally contains its class name. That is fine for jobs that run within minutes, but here they can
wait for months. If you rename the class or move it to another namespace in the meantime, the waiting jobs fail.

Laravel solves the same problem for polymorphic relationships with the
[morph map](https://laravel.com/docs/eloquent-relationships#custom-polymorphic-types), and this package uses that
map for jobs too.

### Defining aliases

Add your jobs to the map in the `boot` method of `AppServiceProvider`, next to any models you have there:

```php
use Illuminate\Database\Eloquent\Relations\Relation;

public function boot(): void
{
    Relation::morphMap([
        'user' => \App\Models\User::class,
        'renewal-reminder' => \App\Jobs\SendRenewalReminder::class,
    ]);
}
```

There is nothing to change in the job or where you dispatch it. Aliases are optional: jobs without one are stored
with their class name. `Relation::enforceMorphMap()` works as well, and does not make aliases mandatory for jobs.

### What is stored

| In the table | Without an alias | With an alias |
| --- | --- | --- |
| `displayName`, `data.commandName` | `App\Jobs\SendRenewalReminder` | `renewal-reminder` |
| `data.command` | `O:28:"App\Jobs\SendRenewalReminder":…` | `O:17:"@renewal-reminder":…` |

When a job is moved to the destination, the alias is replaced by the class it stands for **at that time**. Workers,
Horizon and failed jobs therefore always see the real class name. Jobs that go straight to the destination are not
changed at all.

### Renaming a job

1. Make sure the alias was already defined when the waiting jobs were dispatched.
2. Rename or move the class.
3. Point the same alias to the new class, and deploy both changes together:

```php
'renewal-reminder' => \App\Jobs\Billing\RemindAboutRenewal::class,
```

### What is covered

| | |
| --- | --- |
| Jobs, including encrypted ones (`ShouldBeEncrypted`) | Yes |
| Jobs later in a chain | Yes |
| Queued notifications and mailables | Yes, if the notification or mailable has an alias |
| Queued event listeners | No, stored by class name |
| Eloquent models inside a job | By Laravel itself, after calling `Illuminate\Contracts\Database\ModelIdentifier::useMorphMap()` |

### Limits

- **Keep an alias while its jobs are waiting.** If it is removed or changed, those jobs stay in the table and are
  reported as errors on each retry until the alias is back.
- **Add aliases early.** Jobs stored before the alias was defined still contain the class name.
- **Properties are not covered.** Renaming or removing a job's property can still break the jobs already waiting.
- **Unique jobs:** Laravel bases the lock of a `ShouldBeUnique` job on its class name. After a rename, a job that is
  already waiting no longer prevents a duplicate from being dispatched, and its old lock stays in the cache until
  `uniqueFor` expires, or forever if that is not set. To avoid this, give the job a `displayName()` method that
  returns a fixed name, as Laravel then uses that for the lock.

## Options

The first group works as in Laravel's `database` driver. `retry_after` applies to the relay, not to
your jobs: rows that could not be moved are tried again after this many seconds.

| Option | Default | Description |
| --- | --- | --- |
| `destination` | required | Name of the queue connection that jobs are moved to. |
| `lookahead` | `300` | How many seconds before it is due a job is moved. The destination holds it for the remaining time. |
| `schedule` | `* * * * *` | Cron expression for the relay. Set it to `null` to schedule `queue:hybrid` yourself. |
| `direct` | `true` | Send jobs that are already due within the lookahead straight to the destination. With `false` every job is stored first, so even immediate jobs wait for the next relay. |

Keep `lookahead` comfortably longer than the interval of `schedule`. Otherwise jobs can become due
between two relays and run late.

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
- **Relaying by hand:** `php artisan queue:hybrid [connection]`. Running several relays at once is safe.
  The command reports errors to your exception handler and exits with a failure if any job could not be moved.
- **Stored jobs are serialized.** As with any delayed job, changing a job class can break the jobs already
  waiting. See [Job aliases](#job-aliases-morph-map).

## Testing

```bash
composer test
composer lint
```

## License

Released under the [MIT license](LICENCE.md).

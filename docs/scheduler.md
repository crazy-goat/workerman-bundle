# Scheduler

The scheduler runs your code again and again, on a plan.
It is like cron, but it lives inside the bundle.
You do not need a system crontab.

The scheduler is one extra process named `[Scheduler]`.
There is only one scheduler process.
It starts with `workerman:server start`, but only if at least one service has the `workerman.task` tag.

## Make a task

A task is a service of your application.
You mark it with the `#[AsTask]` attribute.

```php
<?php

use CrazyGoat\WorkermanBundle\Attribute\AsTask;

#[AsTask(name: 'Clean old files', schedule: '1 hour')]
final class CleanOldFiles
{
    public function __invoke(): void
    {
        // ...
    }
}
```

The attribute has these parameters. All of them are optional.

| Parameter | What it does |
|---|---|
| `name` | The name of the task. It is used in logs. If you do not set it, the service ID is the name. |
| `schedule` | When the task runs. See [Schedule formats](#schedule-formats). |
| `method` | The method to call. The default is `__invoke`. |
| `jitter` | A random delay in seconds. See [Jitter](#jitter). |
| `immediate` | `true` runs an interval task one time right after the start. The default is `false`. See [Run right after the start](#run-right-after-the-start). |
| `lock` | `shared` runs the task on one replica only. Without it, the task takes the local lock only. See [More than one replica](#more-than-one-replica). |

A task without a `schedule` is skipped. See [Bad or missing schedule](#bad-or-missing-schedule).

The method gets no arguments.
Ask for what you need in the constructor of the service.

## The tag in YAML

`#[AsTask]` adds the tag `workerman.task` for you.
You can add the same tag in a service file instead.
The tag has the attributes `schedule`, `method`, `jitter`, `immediate` and `lock`.

```yaml
services:
  App\Task\CleanOldFiles:
    tags:
      - { name: workerman.task, schedule: '1 hour', method: run, jitter: 30 }
```

To set the task name in YAML, use the second form of a tag.
The tag name is the key, and the attributes are the value:

```yaml
services:
  App\Task\CleanOldFiles:
    tags:
      - workerman.task: { name: 'Clean old files', schedule: '1 hour' }
```

In the first form, `name` is the name of the tag, so it cannot be the task name.
Then the task name is the service ID.

`jitter` must be a whole number of seconds from `0` to `31536000`.
The bundle turns a numeric string such as `'30'` into a number.
Any other value stops the container build, for example `'abc'`, `1.5` or `-3`. The error names the service.

The scheduler can fail to set up a task when it starts.
Then it writes a `skipped` line to the log and goes on with the other tasks.

## Schedule formats

| Format | Example | Meaning |
|---|---|---|
| Integer | `60` or `'60'` | Every 60 seconds. A string of only digits is read as seconds too, so `#[AsTask(schedule: '60')]` works. The value must be from `1` to `31536000` (one year). |
| ISO 8601 duration | `PT1M` | Every minute. |
| Relative date | `1 minute` | Every minute. It is read by PHP `DateInterval`. |
| ISO 8601 date and time | `2023-08-01T01:00:00+08:00` | One time, at this moment. |
| Cron expression | `*/1 * * * *` | Like cron. |

Notes:

- A date and time runs one time only. If the moment is in the past, the task never runs.
- An integer interval below `1` or above `31536000` seconds stops the container build with an error that names the service.
  This guard against typing errors works for the integer form only.
  An ISO 8601 duration or a relative date such as `P2Y` or `2 years` has no maximum.
  Use a cron expression for a long plan.
- A cron expression needs the package `dragonmantank/cron-expression`. Install it with `composer require dragonmantank/cron-expression`. Without it, the text is read as a relative date, and it is most likely not valid.
- Cron uses the PHP default time zone of the server. Set it with `date.timezone` in `php.ini` or with `date_default_timezone_set()`. An ISO 8601 date and time has its own offset.
- When daylight saving time ends, the clock shows one hour two times. A cron expression with a time in that hour can then run two times. For example, `30 2 * * *` in `Europe/Warsaw` runs at 02:30 summer time and again at 02:30 winter time. Use the time zone `UTC` when a task must run one time.

## A timer that fires early

The timer of a run can fire shortly before the planned time, for example after a correction of the system clock.
For a cron expression or a date, the scheduler then counts the next run from the planned time.
So one planned time does not give two runs.
This applies when the timer is less than 60 seconds early.
The scheduler stores the planned time of an early run next to the lock file of the task.
So a restart or a reload before the planned time does not repeat the run.

If the clock is set back by 60 seconds or more, the scheduler counts from the current time, as before.
A run can then repeat. This can happen with an event loop whose timers do not follow the wall clock, such as `ext-event`.

## A clock that is set back

The timers of the default event loop follow the wall clock.
When the clock is set back, the pending timer of a task waits until the old planned time.

For an interval task, the scheduler checks the clock each 5 seconds.
It acts only when the clock is more than 5 seconds behind the time at which it set the timer.
Then, when the planned time is more than one interval away, it counts one interval from the current time.
So the task waits at most one interval, its jitter and a few seconds.

The check runs only with the `select` event loop. It uses `SIGALRM` in the scheduler process, not in the processes of the tasks.
With an event loop whose timers do not follow the wall clock, such as `ext-event`, the run comes on time.
The next run then counts from the current time.

A cron expression or a date keeps its planned time.
So the task does not run two times, but it waits until the clock reaches that time.
Restart the server after a large correction, if the task must not wait.

For an interval task with `'lock' => 'shared'`, the check also moves the end of the lock hold.
The lock then ends just before the new planned time.

## Fixed-rate runs

Interval schedules are fixed-rate.
Integer, ISO 8601 duration and relative date are interval schedules.
The task runs at fixed times.
The times start when the scheduler process starts.
A reload or a restart starts them again.
A slow run does not move the next run.
If a run is very slow, the scheduler skips the missed times.
It does not run them later.

Example: the schedule is `60 seconds` and a run needs 90 seconds.
The run at second 60 starts.
The run at second 120 is skipped, because the lock is still taken (see below).
The next run is at second 180.

## Run right after the start

An interval task runs first one full interval after the scheduler starts.
Each start, reload and deploy starts this time again.
With `immediate: true`, the task runs right after the scheduler starts.
Then it runs on the interval, counted from that start.

```php
#[AsTask(schedule: '1 hour', immediate: true)]
final class RefreshCache
{
    public function __invoke(): void
    {
        // ...
    }
}
```

```yaml
services:
  App\Task\RefreshCache:
    tags:
      - workerman.task: { name: 'Refresh cache', schedule: '1 hour', immediate: true }
```

- The value must be a boolean.
- It works only with an interval schedule. With a cron expression or a date, the container build stops with an error.
- `jitter` also delays this first run. Use it when many tasks are `immediate`.
- A run of the old scheduler that still works after a reload blocks the new run, as for every task.
- `start`, `restart` and `reload` run the task again at once. In debug mode, the file monitor reloads after each code change, so the task runs after each change.
- The master starts a crashed scheduler again. The new scheduler does not run the task if the task ran less than one interval ago. It waits for the rest of the interval. So a crash loop cannot run the task in a fast loop. The scheduler keeps the time of the last run in a `workerman.task.*.immediate` file in the same directory as its lock files.

## More than one replica

The lock of a task is a local file.
It does not work across hosts: with 3 replicas, every task runs 3 times.

### Shared lock

A task with `lock: 'shared'` also takes a lock in a store that all replicas share.
Only one replica runs it.
It needs the package `symfony/lock` (`composer require symfony/lock`).

```yaml
# config/packages/framework.yaml
framework:
    lock: '%env(LOCK_DSN)%'     # for example redis://redis:6379

# config/packages/workerman.yaml
workerman:
    scheduler:
        lock_factory: lock.default.factory
```

```php
#[AsTask(schedule: '0 0 * * *', lock: 'shared')]
final class DailyReport
{
    public function __invoke(): void
    {
        // ...
    }
}
```

`lock_factory` is the service ID of a `Symfony\Component\Lock\LockFactory`.
The build stops with an error if the service does not exist, or if a task uses `shared` without `lock_factory`.
Use a store that all replicas can reach, for example Redis or a database.
`flock` and `semaphore` work on one host only.
The key of the lock comes from the service ID and the method.
So two applications must not use the same store without a separate prefix.

How it works:

- The scheduler process takes the lock before the run. It boots a second kernel for this, so the task does not use the same store connection.
- While the task runs, the scheduler refreshes the lock. The lock lives 60 seconds after the last refresh.
- After the run, the replica keeps the lock until just before its next planned time (0.1 seconds before). So a replica with another start time or a clock that is a little different does not run the task again. For a date, the lock stays 60 seconds.
- A replica that does not get the lock writes `Task "<name>" skipped. Another scheduler holds its shared lock` and waits for its next planned time.
- With an interval schedule, the replica that holds the lock keeps running the task. The guarantee is about one run per interval, not a run at a fixed second.
- With `immediate: true`, a new start does not run the task while the lock of the last run is still held.

Limits:

- If the store cannot be reached, the scheduler does not run the task. It writes `Shared lock is not available` to the log and tries again at the next planned time.
- A run can lose its lock, because the store lost the key or the refresh came too late.
  Then the scheduler writes `lost its shared lock` to the log. It does not stop the task. Another replica can then start it.
- If the scheduler stops or reloads while a task runs, nothing refreshes the lock. A task that runs more than 60 seconds longer can then start on another replica.
- If a replica dies during a run, another replica can run the task after 60 seconds, at its next planned time.
- If the replica that holds the lock dies between two runs, the other replicas wait until the lock expires.
  So you can lose one planned run.
- After a store error, the scheduler makes a new connection at most one time in 60 seconds.
- The clocks of the replicas must be nearly equal for cron and date schedules.
- A store call blocks the scheduler. Set short timeouts in the store connection.

### Turn the scheduler off on a replica

```yaml
workerman:
    scheduler:
        enabled: false
```

With `false`, the server starts no scheduler process.
The value is a boolean. The default is `true`.

To set it for each replica, use an environment variable.
Give it a default value:

```yaml
# config/services.yaml
parameters:
    env(WORKERMAN_SCHEDULER): '1'
```

Then write `enabled: '%env(bool:WORKERMAN_SCHEDULER)%'` in `workerman.yaml`.
A replica without the variable uses the default.
Without the default, the variable must be set on every replica and in every shell that runs a server command.
If it is missing, `start`, `stop` and the other server commands fail with `Environment variable not found`.
The server reads it at `start` and `restart`, and writes an `[INFO]` line to the log when it does not start the scheduler.
The `bool` processor reads a text that it does not know as `false`.
The same switch for supervised processes is [`processes.enabled`](supervisor.md#turn-the-processes-off-on-a-replica).

## Jitter

`jitter` is the largest random delay in seconds.
The scheduler adds a delay from 0 to `jitter` seconds to every run.
Use it when many tasks have the same schedule and should not all start at the same moment.

With an interval schedule, the scheduler adds the delay only to the start of one run.
The next run is counted from the planned time, not from the time with the delay.
So the delays do not add up, and the runs keep the rhythm of the interval.
Keep `jitter` smaller than the interval.
If a run starts at or after the next planned time, that planned time counts as missed and is skipped (see the fixed-rate rule above).
With a cron schedule, the times do not move.

## One run is one child process

For every run, the scheduler makes a child process with `pcntl_fork()`.
The child runs your method. Then it replaces itself with a bare `php -n -r 'exit(<code>);'` process.
So PHP does not run its shutdown steps in the child.
On the `ext-event` loop, those steps would clean up the event loop that the child got from the scheduler.
That would break the signals, the stop and the reload of the scheduler.
Destructors and `register_shutdown_function()` callbacks do not run in a task child.
The title of the child is `[Scheduler] <task name>`.
Your task cannot block the scheduler, and a crash in the task does not stop the scheduler.

Every task has a lock file.
It is in the same directory as the Workerman PID file, and its name starts with `workerman.task.`.
When `root` starts the server and the `user` cannot write to that directory, the files are in its subdirectory `workerman.scheduler`.
See [Root Start and Runtime Files](security.md#root-start-and-runtime-files).
When you change the directory of `pid_file` or its rights, do a full `stop` and then `start`.
Before a run, the scheduler takes the lock.
If the lock is not free, the last run is still going.
Then the scheduler skips this run and plans the next one.
So two runs of the same task never work at the same time on one host.
For more than one host, see [More than one replica](#more-than-one-replica).
A scheduler reload keeps the lock file of a running task.
The new scheduler leaves the task PID file in place.
So a locked file blocks the new run until the old child ends.
The next run reuses a stale file that the process owns and can open.
The scheduler rejects and logs a file that it does not own or cannot open.
The old child deletes its own file while it still holds the lock.
This also happens after `exit()` or a fatal error.
So a new run never overlaps a run that is still going.

The scheduler does not check the [reload strategies](reload-strategies.md) `exception`, `max_requests`, `memory` and `always`.
But `workerman:server reload` and a `file_monitor` reload restart it, and then the fixed times start again.

## A scheduler that cannot start

A scheduler that cannot boot the application waits before the next start.
The wait doubles after each fast failure.
See [Restart delay](supervisor.md#restart-delay).
A reload ends the wait at once.

## Bad or missing schedule

The scheduler does not stop for a bad task.
It writes one line to the log, skips the task and goes on with the other tasks.

- No schedule: `Task "<name>" skipped. Trigger has not been set`
- Bad schedule: `Task "<name>" skipped. Trigger "<schedule>" is incorrect: <reason>`

A schedule with five or six fields that is not an interval is read as a cron expression. The reason is then one of these:

- `Invalid cron expression "<schedule>"`
- `Cannot use the cron expression "<schedule>": the package "dragonmantank/cron-expression" is not installed. Run "composer require dragonmantank/cron-expression"`

When a task is planned, you see the line `Task "<name>" scheduled. Trigger: "<trigger>"`.
The scheduler reads the tasks only when it starts.
After you change a schedule, clear the cache and restart the server.

## Errors and events

If your method throws an exception, the task fails.
The scheduler dispatches two Symfony events:

- `CrazyGoat\WorkermanBundle\Event\TaskStartEvent` before the method runs.
- `CrazyGoat\WorkermanBundle\Event\TaskErrorEvent` when the method throws.

Both events have `getTaskName()` and `getServiceClass()`.
`TaskErrorEvent` also has `getError()`.

The bundle has a listener for `TaskErrorEvent`.
It writes the error to the Monolog channel `task`.
You can add your own listener, for example to send an alert.
See [Events](events.md) for details.

```php
<?php

use CrazyGoat\WorkermanBundle\Event\TaskErrorEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final class AlertOnTaskError
{
    public function __invoke(TaskErrorEvent $event): void
    {
        // $event->getTaskName(), $event->getError()
    }
}
```

A task that throws an exception is reported with `TaskErrorEvent`, and the child still exits with code 0.
A method that does not exist is reported in the same way, with `TaskErrorEvent`.
The child exits with code 1 only when the service cannot be loaded, an event listener throws,
or the task hits a fatal error.
A task that calls `exit()` itself is reported as a successful run; throw an exception instead
if the scheduler should log a failure.
The scheduler logs a child that exits with a code other than 0 or that is killed by a signal.

If `pcntl_exec` is not available, the child ends with `SIGKILL` instead. Destructors do not run then either.
The hand-off process uses `php -n`, so the `grpc` extension is not loaded there and cannot hang the exit.
See [Troubleshooting](troubleshooting.md#grpc-extension-and-fork-safety).

## Examples

A cleanup task every hour:

```php
<?php

use CrazyGoat\WorkermanBundle\Attribute\AsTask;

#[AsTask(name: 'Cleanup', schedule: 'PT1H')]
final class Cleanup
{
    public function __invoke(): void
    {
        // delete old files
    }
}
```

A report every night at 02:30, with cron:

```php
<?php

use CrazyGoat\WorkermanBundle\Attribute\AsTask;

#[AsTask(name: 'Nightly report', schedule: '30 2 * * *', method: 'build')]
final class NightlyReport
{
    public function build(): void
    {
        // build and send the report
    }
}
```

A task with jitter, in YAML:

```yaml
services:
  App\Task\SyncPrices:
    tags:
      - { name: workerman.task, schedule: '*/5 * * * *', jitter: 60 }
```

This task runs every 5 minutes. Each run starts up to 60 seconds late.

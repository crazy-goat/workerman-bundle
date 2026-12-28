# Supervisor

The supervisor runs your own long-running code next to the HTTP server.
Examples are a queue consumer or a loop that reads a stream.
The bundle keeps this code alive.
When it ends, the bundle starts it again.

Each supervised process is a Workerman worker named `[Process] <name>`.
`<name>` is the `name` of the process. Without a `name`, it is the service ID.
`status` shows this name. Two processes with the same `name` also have the same worker name.
The processes start with `workerman:server start`.
The server needs at least one service with the `workerman.process` tag, or the supervisor does not start.

## Make a process

A process is a service of your application.
You mark it with the `#[AsProcess]` attribute.

```php
<?php

use CrazyGoat\WorkermanBundle\Attribute\AsProcess;

#[AsProcess(name: 'Queue consumer', processes: 2)]
final class QueueConsumer
{
    public function __invoke(): void
    {
        // read the queue in a loop
    }
}
```

The attribute has these parameters. All of them are optional.

| Parameter | What it does |
|---|---|
| `name` | The name of the process. It is used in logs. If you do not set it, the service ID is the name. |
| `processes` | How many copies run at the same time. The default is `1`. A value of `0` or less means the service is skipped. |
| `method` | The method to call. The default is `__invoke`. |
| `restartDelay` | The first wait before a restart, in seconds. It overrides `workerman.restart.delay` for this process. |
| `maxRestartDelay` | The longest wait before a restart, in seconds. It overrides `workerman.restart.max_delay` for this process. |
| `async` | Runs the process on the [event loop](#processes-on-the-event-loop). The default is `false`. |

The method gets no arguments, unless `async` is `true`.
Ask for what you need in the constructor of the service.

## The tag in YAML

`#[AsProcess]` adds the tag `workerman.process` for you.
You can add the same tag in a service file instead.
The tag has the attributes `name`, `processes`, `method`, `restart_delay`, `max_restart_delay` and `async`.

```yaml
services:
  App\Process\QueueConsumer:
    tags:
      - { name: workerman.process, processes: 2, method: run }
```

To set the process name in YAML, use the second form of a tag.
The tag name is the key, and the attributes are the value:

```yaml
services:
  App\Process\QueueConsumer:
    tags:
      - workerman.process: { name: 'Queue consumer', processes: 2 }
```

In the first form, `name` is the name of the tag, so it cannot be the process name.
Then the process name is the service ID.

Write `processes` as a number, not as a string.
Write `async` as `true` or `false`, not as a string.

## Turn the processes off on a replica

A replica can serve only HTTP:

```yaml
workerman:
    processes:
        enabled: false
```

With `false`, the server starts no supervised process.
The value is a boolean. The default is `true`.

To set it for each replica, use an environment variable: `enabled: '%env(bool:WORKERMAN_PROCESSES)%'`.
Give the variable a default.
In `config/services.yaml`, set the parameter `env(WORKERMAN_PROCESSES)` to `'1'`.
The [scheduler page](scheduler.md#turn-the-scheduler-off-on-a-replica) shows the same setup in YAML.
A replica without the variable uses the default.
Without the default, the variable must be set on every replica and in every shell that runs a server command.
If it is missing, `start`, `stop` and the other server commands fail with `Environment variable not found`.
The server reads it at `start` and `restart`, and writes an `[INFO]` line to the log when it does not start the processes.
The `bool` processor reads a text that it does not know as `false`.
It does not stop [Messenger consumers](messenger.md). For them, set `processes: 0`.
The same switch for tasks is [`scheduler.enabled`](scheduler.md#turn-the-scheduler-off-on-a-replica).

## What happens when the method ends

Every process runs your method one time, in the worker.
This section and the next tell about a process without `async`.
The method is expected to run forever.
If it returns, the bundle writes the log line `Process "<name>" (service: <id>::<method>) finished unexpectedly`.
Then the process exits with code 1, and Workerman starts a new process.
With the default configuration there is no pause between restarts.
Turn on the [restart delay](#restart-delay) to add one.

If your method throws an exception, it is the same.
The bundle catches the exception and reports it with `ProcessErrorEvent`.
Then the method counts as ended, and the process starts again.

So a method that returns or fails at once is started again and again, many times a second.
Turn on the restart delay, or add a `sleep()` or wait for new work inside your loop.
A `sleep()` is fine here, because the process has no HTTP requests to serve.
A signal can end a `sleep()` early, for example at a stop or a reload.
If you need the full wait, check the time in your loop.
The signal does not end your method.
If the method still runs after `stop_timeout`, Workerman kills the process.

The bundle also writes the log line `[Process] "<name>" started` each time a process starts.

## Processes on the event loop

Set `async: true` to use timers and connections of Workerman in a process.
The method gets the `Workerman\Worker` of the process.
It sets up the timers and the connections, and then it returns.
The event loop keeps the process alive.

```php
<?php

use CrazyGoat\WorkermanBundle\Attribute\AsProcess;
use Workerman\Timer;
use Workerman\Worker;

#[AsProcess(name: 'Heartbeat', async: true)]
final class Heartbeat
{
    public function __invoke(Worker $worker): void
    {
        $timer = Timer::add(1.0, function (): void {
            // small work every second
        });

        $worker->onWorkerStop = function () use ($timer): void {
            // save the state; this callback must not block or wait
            Timer::del($timer);
        };
    }
}
```

In YAML:

```yaml
services:
  App\Process\Heartbeat:
    tags:
      - workerman.process: { name: 'Heartbeat', async: true }
```

Do not block in a callback. During a `sleep()` or a long call, no other timer or connection runs.
A stop signal ends a `sleep()` early, but it does not end the callback.
Workerman handles the stop only after the callback returns.

### Errors

If the method throws before it returns, the process behaves as without `async`.
The event loop does not run.

After the method has returned, one rule applies to each exception that a callback of a timer or
of a connection does not catch:

1. The bundle dispatches `ProcessErrorEvent`.
2. The process ends with the exit code 250. If the `grpc` extension is loaded, it ends with `SIGKILL` instead.
3. Workerman starts a new process.

Before it ends, the process does the steps of [stop and reload](#stop-and-reload-on-the-event-loop).
It does not wait for data that a connection has not sent yet.

The [restart delay](#restart-delay) is off by default.
So a process whose timer fails at once starts again at once, many times a second.
Turn on the restart delay to prevent this.

Catch the exception in the callback if the process must stay.
The first exception ends the process. A later exception in the same moment goes only to the Workerman log.
The rule does not cover a callback that you give to the event loop directly, with
`Worker::$globalEvent->onReadable()` or `onWritable()`. Catch all exceptions there.

### Stop and reload on the event loop

A stop, a reload and their graceful forms (`-g`) end the process at once:

1. The bundle calls `$worker->onWorkerStop`, if your method has set it. An exception in it is reported with `ProcessErrorEvent`.
2. The bundle closes all TCP and Unix socket connections of the process. Their `onClose` callbacks run.
3. The bundle removes all timers, so a timer that reconnects does not run.

A graceful stop or reload also waits until the closed connections have sent their buffered data.
It does not wait for a closed connection that your service still holds in a property.
`graceful_stop_timeout` limits a graceful stop. A graceful reload has no time limit.

A stop that arrives while your method still runs takes effect after the method returns.
If the method does not return, the master kills the process when `stop_timeout` is over,
or when `graceful_stop_timeout` is over for a graceful stop.

The tests of the bundle run these rules on the `select` loop. They did not run on the `event` loop.
Do not set `$worker->onWorkerReload`: the bundle uses it to reset the restart delay.

## Restart delay

The restart delay stops a broken process from starting again many times a second.
It works for supervised processes, the scheduler and HTTP workers that exit fast,
for example when the kernel boot fails.

A worker that cannot boot the application waits also with `delay: 0`.
This applies to HTTP workers, supervised processes, the scheduler and Messenger consumers.
The first wait is 1 second, and it doubles up to `max_delay`.
The log then has a line such as `[ERROR] Process "Queue consumer" cannot start, the worker tries again later.`
The line of the scheduler names `Worker "scheduler"`.
With `delay: 0`, a successful boot resets the counter. So a method that ends later starts again at once, as before.
With `delay` above `0`, each fast exit counts, also an exit of the scheduler after its boot.
A task that fails runs in its own child process, so it does not delay the scheduler.

```yaml
# config/packages/workerman.yaml
workerman:
    restart:
        delay: 1              # first wait in seconds; 0 turns the backoff off (default)
        max_delay: 60         # the wait doubles up to this many seconds
        max_failures: 10      # write one "unhealthy" log line after this many fast failures
        healthy_after: 30     # a run this long resets the counter
```

The bundle keeps one small state file for each process slot.
The files are in `restart/` in the directory of the PID file (`var/run/restart/` by default).
The file holds the failure count, the last start time and whether the unhealthy line was written.
The master creates `restart/` before it forks the workers.
It gives the directory to the configured `user` and `group`.
So the workers can write it after they drop their privileges.

The master does this when the server has an HTTP server, a Messenger consumer or a restart delay above `0`.
In other cases a worker creates `restart/` when it can.

When root starts the server, root uses the `restart/` directory only if no other user can redirect it:

- In a PID directory that only root can change, root creates `restart/` and gives it to `user`/`group`.
  No symlink of another user can be part of the path.
- In a PID directory that another user can change, root creates `restart/` as the configured `user`.
  `restart/` must belong to that user.

The delay works only if the workers can use `restart/`:

- Workers of a `user` other than root must be able to write it.
- Workers of root need a `restart/` that root owns and that no other user can write.

In all other cases the server runs without the restart delay.
A worker that cannot boot then waits a fixed time of 5 seconds before it exits.
`start` and `restart` write a `[WARN]` line to the log that says why.
This also applies when a user other than root cannot write `restart/`.

With `user` or `group` set, the bundle adds the search permission (`x`) for the group and for others to the
PID directory. It does not remove a permission.

- The first start does not wait.
- After one fast failure the next start waits `delay` seconds.
- The wait doubles after each fast failure, up to `max_delay`.
- A run at least `healthy_after` seconds long resets the counter.
- After `max_failures` fast failures the bundle writes one line per worker slot, for example
  `Process "Queue consumer" is unhealthy: 10 fast restarts`.
  The line is written once, not on every restart.
- Set `delay: 0` to keep the old behaviour. `max_failures: 0` turns the line off.
- `healthy_after: 0` treats every start as healthy, so the backoff never waits.
  A `max_delay` smaller than `delay` is raised to `delay`.
- A planned reload sets the failure count of the slot to zero.
  A planned reload is a manual reload, a file monitor reload or a reload strategy.
  So the bundle does not call a healthy worker unhealthy.

A process can set its own first and maximum wait with `restartDelay` and
`maxRestartDelay`, or with the tag attributes `restart_delay` and
`max_restart_delay`. The global `max_failures` and `healthy_after` still apply.

The child waits in short sleeps and calls `pcntl_signal_dispatch()` between them.
So a stop or reload ends the waiting child at once.

## Errors and events

The supervisor dispatches two Symfony events:

- `CrazyGoat\WorkermanBundle\Event\ProcessStartEvent` before the method runs.
- `CrazyGoat\WorkermanBundle\Event\ProcessErrorEvent` when the method throws.

Both events have `getProcessName()` and `getServiceClass()`.
`ProcessErrorEvent` also has `getError()`.

The bundle has a listener for `ProcessErrorEvent`.
It writes the error to the Monolog channel `process`.
See [Events](events.md) for details.

## Stop and reload

This section tells about a process without `async`.

Your method runs inside the start of the worker and does not return.
So the worker cannot react to the stop and reload signals.
After `workerman:server stop` or `workerman:server reload`, the master kills the process with `SIGKILL` when `stop_timeout` seconds are over.
The default is 2 seconds.
Destructors and shutdown functions do not run.
After a reload, the process starts again.

Do not use the graceful option `-g` with `stop`, `restart` or `reload` when you have supervised processes.
A graceful `stop` or `restart` ends after `graceful_stop_timeout` (default 30 seconds).
Then the master kills the worker with `SIGKILL`.
Keep `graceful_stop_timeout` close to `stop_timeout` for such apps.
A graceful `reload` (`-g`, `SIGUSR2`) has no time limit and can hang.
Use a reload without `-g`.
See [#911](https://github.com/crazy-goat/workerman-bundle/issues/911).
The `graceful_sigterm` option has the same time limit as a graceful stop.

Save the state of your work often, because the process can be killed at any time.
The supervisor does not use the [reload strategies](reload-strategies.md).

## gRPC and SIGKILL

If the `grpc` extension is loaded, a process that ends is stopped with `SIGKILL` and does not run destructors.
See [Troubleshooting](troubleshooting.md#grpc-extension-and-fork-safety).

## Examples

A queue consumer with two copies:

```php
<?php

use CrazyGoat\WorkermanBundle\Attribute\AsProcess;

#[AsProcess(name: 'Queue consumer', processes: 2, method: 'consume')]
final class QueueConsumer
{
    public function consume(): void
    {
        while (true) {
            // take one message and handle it
        }
    }
}
```

A long loop with a sleep, in YAML:

```yaml
services:
  App\Process\PriceWatcher:
    tags:
      - workerman.process: { name: 'Price watcher', method: watch }
```

```php
<?php

final class PriceWatcher
{
    public function watch(): void
    {
        while (true) {
            // read the prices and save them
            sleep(5);
        }
    }
}
```

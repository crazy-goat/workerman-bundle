# Messenger consumers

The bundle can run the consumers of Symfony Messenger next to the HTTP server.
Then you do not need a separate supervisord or systemd unit for `messenger:consume`.

Each consumer process runs the command `messenger:consume` of your application.
So a message is handled as with that command:

- The retry strategy and the failure transport work.
- The services are reset after each message.
- Your listeners for Messenger events and console events run.
- `messenger:stop-workers` stops the consumers, and they start again.

The consumers run only in their own processes.
HTTP workers do not consume messages.
The consumer processes use the CLI runtime mode, unless you set `APP_RUNTIME_MODE`.

## Install

```bash
composer require symfony/messenger
```

Configure your transports in `framework.messenger`.
If the `workerman.messenger` block is set and `symfony/messenger` is not installed, `start` stops with an error.

## Configure

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        failure_transport: failed
        transports:
            async: '%env(MESSENGER_TRANSPORT_DSN)%'
            failed: 'doctrine://default?queue_name=failed'
        routing:
            'App\Message\SendInvoice': async
```

```yaml
# config/packages/workerman.yaml
workerman:
    messenger:
        - transports: [async]
          processes: 2
          limit: 1000          # messages, then the process starts again
          memory_limit: 128M
          time_limit: 3600     # seconds
        - transports: [scheduler_default]
          processes: 1
```

Each item of the list starts its own processes.
The process name is `[Messenger]` and the transport names, for example `[Messenger] async`.
`workerman:server status` shows this name.

| Key | `messenger:consume` | What it does |
|-----|---------------------|--------------|
| `transports` | arguments | Required. The transport names, in the order of priority. |
| `processes` | none | The number of processes. The default is `1`. `0` starts no process. |
| `limit` | `--limit` | The process ends after this number of messages. |
| `memory_limit` | `--memory-limit` | The process ends when it uses more memory, for example `128M`. |
| `time_limit` | `--time-limit` | The process ends after this number of seconds. |
| `failure_limit` | `--failure-limit` | The process ends after this number of failed messages. |
| `sleep` | `--sleep` | The wait in seconds when the transports are empty. |
| `bus` | `--bus` | The bus that gets the received messages. |
| `queues` | `--queues` | Consume only from these queues. The transport must support queues. |

The other options of `messenger:consume` are not available.

An unknown transport name stops the build of the container, and the error shows the known names.

### Environment variables

You can use `%env()%` values.
For a number, use the `int` processor, for example `processes: '%env(int:CONSUMERS)%'`.
The bundle does the check of these values at `start` and `restart`.

## Symfony Scheduler

A schedule is a transport. Its name is `scheduler_` and the name of the schedule.

```bash
composer require symfony/scheduler
```

```php
<?php

use App\Message\SendReport;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

#[AsSchedule]
final class ReportSchedule implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        return (new Schedule())->add(RecurringMessage::every('1 hour', new SendReport()));
    }
}
```

```yaml
workerman:
    messenger:
        - transports: [scheduler_default]
          processes: 1
```

Use one process for a schedule.
With more processes, each process sends the message, unless the schedule uses a lock.
See the Symfony documentation about the `lock()` and `stateful()` methods of a schedule.

The bundle also has its own [scheduler](scheduler.md), which does not need Messenger.

## When a process ends

A process that ends after `limit`, `memory_limit`, `time_limit`, `failure_limit` or `messenger:stop-workers` starts again at once.
This is not a failure.

A failure is one of these:

- The consumer throws an error, for example because the transport is not reachable.
- The process ends in less than one second and it got no message.
  An example is a `memory_limit` that is lower than the memory of your application.

After a failure the process waits one second, and then the [restart delay](supervisor.md#restart-delay) applies.
The delay doubles after each fast failure, up to `restart.max_delay`.
For consumers the first delay is at least one second, also when `restart.delay` is `0`.
The Workerman log has one line for each failure, for example `[Messenger] async failed: [...]`.

## Stop and reload

A consumer gets the signal and finishes the current message. Then it ends.
It does not take the next message.

| Action | How long the current message can run |
|--------|--------------------------------------|
| `stop`, `restart`, `reload` | `stop_timeout` seconds (default `2`). |
| `stop -g`, `restart -g` | `graceful_stop_timeout` seconds (default `30`). |
| `reload -g` | No limit. |

After this time the master kills the process with `SIGKILL`.
The message is not acknowledged.
The transport delivers it again, as its settings say.
For example, the Doctrine transport waits for `redeliver_timeout`.
So make your handlers safe to run two times.

If your messages take more than two seconds, set a longer `stop_timeout`.
`stop_timeout` also applies to the HTTP workers.

A reload stops the processes one after the other.
The file monitor reload also reloads the consumers.

A signal can end a `sleep()` or a system call in your handler early, as with `messenger:consume`.

The [reload strategies](reload-strategies.md) do not apply to consumers.
Use `limit`, `memory_limit` and `time_limit`.

## Output

The command writes its usual messages to the output of the server.
In daemon mode they go to `stdout_file`.
The bundle cannot set the verbosity of the command; the `SHELL_VERBOSITY` environment variable does.

# Events

The HTTP workers, the scheduler and the supervisor send Symfony events.
You can listen to them, for example to send an alert when a task fails.
The events are sent on the normal Symfony event dispatcher, so you use them like all other Symfony events.

## The events

| Event | Sent | Methods |
|---|---|---|
| `CrazyGoat\WorkermanBundle\Event\WorkerStartedEvent` | When an HTTP worker has booted the kernel. | `getServerName()`, `getWorkerId()` |
| `CrazyGoat\WorkermanBundle\Event\WorkerStoppingEvent` | When an HTTP worker stops. | `getServerName()`, `getWorkerId()` |
| `CrazyGoat\WorkermanBundle\Event\TaskStartEvent` | Before a scheduled task method runs. | `getTaskName()`, `getServiceClass()` |
| `CrazyGoat\WorkermanBundle\Event\TaskErrorEvent` | When a scheduled task method throws. | `getTaskName()`, `getServiceClass()`, `getError()` |
| `CrazyGoat\WorkermanBundle\Event\ProcessStartEvent` | Before a supervised process method runs. | `getProcessName()`, `getServiceClass()` |
| `CrazyGoat\WorkermanBundle\Event\ProcessErrorEvent` | When a supervised process method throws. | `getProcessName()`, `getServiceClass()`, `getError()`, `setError()` |

The task or process name is the `name` of the attribute.
If you did not set a name, it is the service ID.
`getServiceClass()` is the class of the service.
`getError()` is the exception that was thrown.

See [Scheduler](scheduler.md) and [Supervisor](supervisor.md) for how tasks and processes run.

## When an event is sent

The start event is sent after the service is created and just before your method is called.
The error event is sent when your method throws any `Throwable`.
It is also sent when the configured method does not exist on the service.
The exception is caught and not thrown again.

- For a task, the child process still ends with exit code 0.
- For a process, the method counts as ended, and the process starts again (see [Supervisor](supervisor.md#what-happens-when-the-method-ends)).

If the service cannot be created, for example when its constructor throws, no event is sent.
The start event and the error event are both sent only after the service exists.
A task child then ends with exit code 1, and the scheduler writes a `Task "<name>" failed` line to the log.

## HTTP worker events

`getServerName()` is the `name` of the server.
`getWorkerId()` is the number of the worker in that server, from 0.
A new worker that replaces an old one has the same number.

`WorkerStartedEvent` is sent one time in each worker, after the kernel boots and before the first request.

`WorkerStoppingEvent` is sent when the worker stops: at `stop`, `restart` and `reload`, and when a
[reload strategy](reload-strategies.md) (for example `max_requests`) replaces the worker.
After the event, the worker shuts the kernel down.

A worker that stops can still [finish requests](deployment.md#a-plain-stop-or-reload).
The event comes after the last of them, so the worker never boots the kernel again after the shutdown.
With nothing to finish, the event comes at once.

A request that the signal of [`max_execution_time`](configuration.md#max-execution-time) ends sends no event.
The exception is a worker that already stops and waits to finish requests: it sends the event when it exits.

A listener that throws does not stop the worker.
The worker writes an `[ERROR]` line to the Workerman log file.
The listeners that come after it do not run for that event.
An error in the kernel shutdown is logged in the same way.

Keep these listeners short:

- The worker accepts no request while a listener runs.
- At a stop or reload that is not graceful, the worker has `stop_timeout` seconds (default 2). Then it is killed.
  When the worker finishes requests until the limit, the listeners and the kernel shutdown have only the last 0.5 seconds.
- A worker that replaces itself (reload strategy) has no such limit. A listener that hangs blocks it.

No stopping event is sent when the process is killed, ends with a fatal error or calls `exit()`.

The event does not come when the master kills the worker with `SIGKILL`.

### Example: flush a buffer before the worker stops

```php
<?php

use CrazyGoat\WorkermanBundle\Event\WorkerStoppingEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final class FlushMetrics
{
    public function __construct(private readonly MetricsBuffer $buffer)
    {
    }

    public function __invoke(WorkerStoppingEvent $event): void
    {
        $this->buffer->flush();
    }
}
```

`MetricsBuffer` is a service of your application.

## Built-in listeners

The bundle has one listener for each error event.
Both run with priority `-128`, so your listeners with the default priority `0` run before them.

- `TaskErrorEvent`: writes a `critical` log line to the Monolog channel `task`.
- `ProcessErrorEvent`: writes a `critical` log line to the Monolog channel `process`.

The log line has the name and the message of the error, and the exception in the context.
`ProcessErrorEvent` has `setError()`.
If your listener sets another error, the built-in listener logs that one.

## Example: send task errors to Sentry

```php
<?php

use CrazyGoat\WorkermanBundle\Event\TaskErrorEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final class SendTaskErrorToSentry
{
    public function __invoke(TaskErrorEvent $event): void
    {
        \Sentry\withScope(static function (\Sentry\State\Scope $scope) use ($event): void {
            $scope->setTag('task', $event->getTaskName());
            \Sentry\captureException($event->getError());
        });
    }
}
```

The same works for `ProcessErrorEvent`, with `getProcessName()`.

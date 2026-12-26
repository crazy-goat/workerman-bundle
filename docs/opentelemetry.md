# OpenTelemetry

The OpenTelemetry SDK collects spans and sends them in batches.
The bundle sends the last batch before a worker or a task process ends.
Without it, spans get lost, for example in every scheduler task.

## Packages

The bundle needs none of these packages and does not make spans.

| Package | What it does |
|---|---|
| `open-telemetry/sdk` | Collects the spans. The bundle looks for this package. |
| `open-telemetry/exporter-otlp` | Sends the spans to a collector. It also needs a PSR-18 HTTP client. |
| `open-telemetry/opentelemetry-auto-symfony` | Makes one server span for each request and reads the `traceparent` header. It needs the `opentelemetry` PHP extension. |

```bash
pecl install opentelemetry
composer require open-telemetry/sdk open-telemetry/exporter-otlp open-telemetry/opentelemetry-auto-symfony
```

Set the standard environment variables of the SDK for the server process:

```bash
OTEL_PHP_AUTOLOAD_ENABLED=true
OTEL_SERVICE_NAME=my-app
OTEL_EXPORTER_OTLP_ENDPOINT=http://collector:4318
OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf
```

Without `opentelemetry-auto-symfony`, there is no server span. You make your own spans with the OpenTelemetry API.

## Option

The option is on by default. Without `open-telemetry/sdk` it does nothing.

```yaml
workerman:
    integrations:
        opentelemetry: false
```

## When the bundle sends the spans

The bundle calls `forceFlush()` on the global tracer provider.

| Process | When |
|---|---|
| HTTP worker | At stop and reload, and when a [reload strategy](reload-strategies.md) replaces the worker. |
| Scheduler task | When the task ends, also after an exception, `exit()` or a fatal error. |
| Supervised process | When the method returns or throws. |
| Messenger consumer | When the consumer ends. |
| Scheduler | Before it starts a task process, and when it stops. |

The scheduler starts each task in a copy of its own process.
It sends its spans first, so the task does not send them a second time.

## Time limit

A slow collector must not stop a worker.
The time limit for this work is [`stop_timeout`](configuration.md) seconds (default 2, at least 1).
When the limit ends, the process is killed with the signal `SIGALRM` (14).
The spans that were not sent are lost.

- The Workerman log shows `exit with status 14` for a worker.
- It shows `was killed by signal 14` for a task.
- An HTTP worker can have open connections at this moment, for example after `stop -g`. They are closed.

One send has no time limit: the send of the scheduler before it starts a task.
A kill there would stop the scheduler.
The timeout of your exporter applies, for example `OTEL_EXPORTER_OTLP_TIMEOUT` (milliseconds).
Set it to a small value.

The limit does not apply to the sends that the SDK does itself while the process runs.

If the send throws an exception, the bundle writes an `[ERROR]` line with the exception class to the Workerman log file.
The process then ends as usual.

## Limits

- A supervised process whose method does not return is killed at stop. Its last spans are lost. Call `forceFlush()` in your loop.
- A process that is killed from outside sends nothing.
- The bundle sends only spans. It does not send the metrics and the logs of the SDK. A scheduler task loses them.
- The bundle knows only the global tracer provider. A provider that you keep in your own service is not flushed.
- The gRPC exporter has known problems in a process that was copied from another process. Use OTLP over HTTP with the scheduler.

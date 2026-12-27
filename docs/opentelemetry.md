# OpenTelemetry

The OpenTelemetry SDK collects spans and sends them in batches.
The bundle sends the last batch before a worker or a task process ends.
Without this, you lose spans, for example in every scheduler task.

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

`open-telemetry/sdk` and its packages bring two Composer plugins. Your application must allow them.
Without `tbachert/spi`, the SDK can fail to find a component, for example an exporter.

```bash
composer config allow-plugins.tbachert/spi true
composer config allow-plugins.php-http/discovery true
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
It also does nothing when the SDK has no tracer provider, for example without `OTEL_PHP_AUTOLOAD_ENABLED=true`.

```yaml
workerman:
    integrations:
        opentelemetry: false
```

## When the bundle sends the spans

The bundle uses the global tracer provider.

| Process | When | Method |
|---|---|---|
| HTTP worker | At stop and reload, and when a [reload strategy](reload-strategies.md) replaces the worker. After the kernel shutdown. | `forceFlush()` |
| Scheduler task | When the task ends, also after an exception, `exit()` or a fatal error. | `shutdown()` |
| Scheduler | When it stops. | `shutdown()` |
| Supervised process | When the method returns or throws. | `shutdown()` |
| Supervised process with `async: true` | When it stops or reloads. | `forceFlush()` |
| Messenger consumer | When the consumer ends. | `shutdown()` |

An HTTP worker and an `async` process can still make spans after the stop begins, so they stay open.
The SDK calls `shutdown()` itself when PHP ends.

The scheduler starts each task in a copy of its own process.
A task also sends the spans that the scheduler has not sent at that moment.
So the collector can get a span of the scheduler two or more times, with the same span ID.

## Time limit

A slow collector must not stop a worker.
The [Sentry flush](configuration.md#sentry) runs at the same moments, with the same time limit.
The time limit for each send of the bundle is [`stop_timeout`](configuration.md) seconds (default 2, at least 1).
So a stop can take that much longer.
When the limit ends, the process is killed with the signal `SIGALRM` (14).
The spans that were not sent are lost.

- For a task, the Workerman log shows `sending the telemetry data took longer than stop_timeout`.
- For a worker, the log shows `exit with status 14`.
- An HTTP worker can have open connections at this moment, for example after `stop -g`. They are closed.

The limit does not apply to the sends that the SDK does itself while the process runs.
Set the timeout of your exporter to a small value, for example `OTEL_EXPORTER_OTLP_TIMEOUT` (milliseconds).

If the send throws an exception, the bundle writes an `[ERROR]` line with the exception class to the Workerman log file.
The process then ends as usual.

## Limits

- A supervised process whose method does not return is killed at stop. Its last spans are lost.
  Call `forceFlush()` in your loop, or use [`async: true`](supervisor.md#processes-on-the-event-loop).
- A process that is killed from outside sends nothing.
- The bundle sends only spans. It does not send the metrics and the logs of the SDK. A scheduler task loses them.
- The bundle knows only the global tracer provider. A provider that you keep in your own service is not flushed.
- The gRPC exporter has known problems in a process that was copied from another process. Use OTLP over HTTP with the scheduler.

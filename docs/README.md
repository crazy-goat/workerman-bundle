# Documentation

This directory contains documentation for the WorkermanBundle.

## Index

### User-facing (included in Composer dist archives)

- [README.md](README.md) — This documentation index
- [fork-differences.md](fork-differences.md) — How this fork differs from the upstream bundle
- [getting-started.md](getting-started.md) — Requirements, install, minimal config and first start
- [configuration.md](configuration.md) — Every config key and environment variable
- [commands.md](commands.md) — Every console command with its options
- [http-server.md](http-server.md) — Listen address, workers, limits, keep-alive and streamed responses
- [middlewares.md](middlewares.md) — Write and register middlewares, order, static files and their headers
- [development.md](development.md) — `dev` config, Symfony profiler and toolbar, Xdebug
- [reload-strategies.md](reload-strategies.md) — When a worker is replaced: exception, max_requests, memory, file_monitor, always and your own
- [scheduler.md](scheduler.md) — `#[AsTask]`, the `workerman.task` tag, schedule formats, fixed-rate runs, jitter, locks and errors
- [messenger.md](messenger.md) — Symfony Messenger consumers and Symfony Scheduler from config
- [request-id.md](request-id.md) — `request_id`, the `X-Request-Id` header and the logs
- [metrics.md](metrics.md) — the Prometheus endpoint and how to protect it
- [supervisor.md](supervisor.md) — `#[AsProcess]`, the `workerman.process` tag, restarts and errors
- [events.md](events.md) — HTTP worker, task and process events, built-in listeners, an error listener example
- [opentelemetry.md](opentelemetry.md) — Send the last OpenTelemetry spans before a process ends
- [extending.md](extending.md) — Tags, response strategies and where to find the other extension points
- [exceptions.md](exceptions.md) — Every exception type, when it is thrown and what you do
- [deployment.md](deployment.md) — systemd unit, deploy script, user and group, OPcache, config cache owner, Docker, Kubernetes, logs and stop time
- [reverse-proxy.md](reverse-proxy.md) — nginx and Caddy, trusted proxies, trusted hosts, HTTPS and HTTP/2, limits and keep-alive
- [logging-monitoring.md](logging-monitoring.md) — where logs go, Monolog, log rotation, the status command, health checks
- [access-log.md](access-log.md) — one log line for each request
- [health-check.md](health-check.md) — the built-in health check endpoint for probes
- [migration-from-php-fpm.md](migration-from-php-fpm.md) — what changes when an application moves from php-fpm
- [build-packaging.md](build-packaging.md) — PHAR and standalone binary packaging and the runtime environment
- [security.md](security.md) — Security hardening and trusted hosts
- [troubleshooting.md](troubleshooting.md) — Long-running worker pitfalls and mitigations
- [websocket.md](websocket.md) — Design note: WebSocket listeners are not supported yet

### Contributor-facing (in the source repository, not the dist archive)

- [workflow.md](https://github.com/crazy-goat/workerman-bundle/blob/master/docs/workflow.md) — Issue-to-merge workflow (shared across the organization)
- [release-workflow.md](https://github.com/crazy-goat/workerman-bundle/blob/master/docs/release-workflow.md) — Cutting a release (changelog PR, tag, release notes, milestone close)
- [AGENTS.md](https://github.com/crazy-goat/workerman-bundle/blob/master/AGENTS.md) — Project commands, gates and specifics for contributors and coding agents
- [helpers/](https://github.com/crazy-goat/workerman-bundle/tree/master/docs/helpers) — Contributor knowledge base (FAQ and decisions)
- [superpowers/](https://github.com/crazy-goat/workerman-bundle/tree/master/docs/superpowers) — Design and implementation plans

For bundle usage and configuration, see the [main README](../README.md);
for a short contributor checklist, see [CONTRIBUTING.md](https://github.com/crazy-goat/workerman-bundle/blob/master/CONTRIBUTING.md).
The contributor links above point to GitHub.
So they also work when you read this index from an installed dist archive.
In a source checkout, the same files are on your disk.

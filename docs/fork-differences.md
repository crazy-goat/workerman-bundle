# Differences from the upstream bundle

This page compares [crazy-goat/workerman-bundle](https://github.com/crazy-goat/workerman-bundle) (this fork) with the upstream [luzrain/workerman-bundle](https://github.com/luzrain/workerman-bundle).
The upstream column shows the upstream commit `249e3e5` of 2025-08-18.
The page lists the main differences, not all of them.

## Dependencies and compatibility

| Aspect | This fork | Upstream |
|--------|-----------|----------|
| PHP | `^8.2` | `>=8.1` |
| Symfony | `^6.4`, `^7.0` or `^8.0` | `^6.4` or `^7.0` |
| Workerman | `^5.2` | `^5.0` |
| PSR-7 bridge | Not needed | Needed (`psr/http-factory`, `psr/http-message`, `symfony/psr-http-message-bridge`) |

## HTTP

- **Middlewares.** You can add your own layers before and after the controller. See [Middlewares](middlewares.md).
- **One pipeline.** The bundle builds the middleware pipeline once. Each request uses one dispatcher object and one controller closure.
- **Static files.** `StaticFilesMiddleware` sends `ETag` and `Last-Modified` and can answer 304. It blocks dot files and risky extensions. It protects against path traversal and controls symlinks. It also works in a PHAR.
- **Response strategies.** The bundle has separate code for file, streamed and normal responses. You can add your own, see [Extending the bundle](extending.md). Upstream converts each application response to a PSR-7 response.
- **Timeouts and limits.** `connection_timeout` closes slow requests (default 120 seconds). `keepalive_timeout` closes idle connections (default 30 seconds). `body_size_cap` limits the request body of one server.
- **Trusted hosts.** `trusted_hosts` holds regex patterns. The server answers 400 to any other `Host` header.
- **Upload checks.** The bundle checks the structure of uploaded files and gives a clear error.
- **Request class.** The bundle adds `setHeader()` to the Workerman request. `withHeader()` is a deprecated alias since 0.23.0. Version 1.0 removes it.
- **Listen schemes.** You can use `http://`, `https://` and `http+unix://`. The bundle rejects `ws://` and `wss://` with a clear error.

## Workers, tasks and processes

- **Server commands.** `bin/console workerman:server` has `start`, `stop`, `restart`, `reload`, `status` and `connections`. See [Commands](commands.md).
- **Memory reload strategy.** It is off by default. It replaces a worker that uses more than `limit` bytes (default 128 MB). It tries to free memory first, when usage passes `gc_limit` (default 96 MB). `gc_cooldown` (default 60 seconds) limits how often it does that.
- **Service reset.** The bundle calls `services_resetter` after each request. Your services then start clean.
- **Reload from your code.** `Utils::reload()` replaces the current worker. `Utils::reload(reloadAllWorkers: true)` replaces all workers.
- **Scheduler.** A signal handler collects finished tasks and logs their exit codes. A file lock stops two runs of one task. It rejects a PID file that is a symlink or has another inode than the open file. Upstream ignores `SIGCHLD` and writes a plain PID file.
- **Cron detection.** The bundle asks the cron library if an expression is valid. Upstream counts the words and looks for `*`.
- **Supervisor.** When a process method returns or throws, the worker logs it and exits with code 1. Workerman then starts it again. A process with `processes` of 0 or less does not start. You can add a growing delay with `restart.delay`. See [Supervisor](supervisor.md).
- **Process checks.** The bundle reads `/proc` to detect zombie processes and to kill orphaned ones.

## Build, boot and safety

- **Packaging.** `workerman:build:phar` and `workerman:build:bin` make a PHAR or a binary. In a PHAR, the file monitor is off. See [Build and packaging](build-packaging.md).
- **Runtime directory.** `runtime_dir` and `WORKERMAN_RUNTIME_DIR` set where a PHAR or binary writes its files.
- **Cache warmup.** The server warms the cache in a child process with a time limit. You set it with `cache_warmup_timeout` or `WORKERMAN_CACHE_WARMUP_TIMEOUT`. The child reports success with `SIGKILL` and failure with `SIGTERM`. Upstream waits with no limit and does not check the result.
- **Config cache.** The bundle checks that all config sections exist before it writes the cache.
- **TLS files.** The bundle checks the certificate and key paths. It rejects symlinks.
- **Exceptions.** The bundle has its own exception types. They share one interface, so you can catch them together. Upstream has no own types. See [Exceptions](exceptions.md).

## Code quality

- The code uses `readonly` classes where they fit.
- The configuration, the services and the compiler pass are separate classes that tests can load.
- `ServerManager` is a separate service.
- `ServiceMethod` checks the service method, instead of a raw string.
- The repository has unit, integration and end-to-end tests.
- CI runs PHPStan and Rector.

## What was removed

The PSR-7 pipeline is gone. It had `WorkermanHttpMessageFactory` and the three PSR-7 packages.
The bundle now converts a Workerman request directly to a Symfony request.

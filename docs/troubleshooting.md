# Troubleshooting

Workerman keeps the Symfony kernel and the DI container alive between requests.
This makes it fast.
It also causes the most common surprises when you move from PHP-FPM.

This page lists the problems of long-running workers.
It shows how to find them and how to fix them.

## Symfony Container Reuse and Service State Pollution

### The problem

In PHP-FPM each request gets a fresh container. In Workerman the same container lives as long as the worker, often for thousands of requests. **Any service that accumulates state will carry that state into the next request.**

Commonly affected services:

- **Doctrine's `EntityManager`**: It keeps each entity that it loads in an identity map. If nothing calls `EntityManager::clear()`, later requests see old data.
- **Monolog handlers with buffering**: Memory or stream handlers that buffer log entries will grow unbounded.
- **Your services with a cache in a property**: A service that stores data of one request in a property shows it to the next request.
- **Kernel state**: The Symfony kernel itself can keep state. For example, the `request_stack` can grow if a request is not removed from it.

### Detection

- Data from one user's request appears in another user's response
- Entities that should have been updated in the database still return old values
- Monotonically growing memory usage that never drops after a response is sent

### Find the risky services

In debug mode, this command lists the shared services that change their own properties after the construction.
It skips the services that implement `ResetInterface` or have the `kernel.reset` tag, and it skips `readonly` properties.

```bash
bin/console workerman:debug:state
bin/console workerman:debug:state --namespace=App
```

The list contains hints, not errors.
A cache that does not depend on the request is safe.
See [Commands](commands.md#workermandebugstate) for what the command cannot see.

### Mitigation

- **Keep services stateless, or reset them.** Implement `Symfony\Contracts\Service\ResetInterface` in a service that keeps data of a request.
  You can also add a `reset()` method and the `kernel.reset` tag. The bundle resets these services after each request.
- **Let Doctrine clear the entity managers.** With `doctrine/doctrine-bundle`, the services reset clears each entity manager after each request.
  See [Doctrine](configuration.md#doctrine).
- **Use the `max_requests` or `always` reload strategy** as a safety net. Then the server replaces the container from time to time:
  ```yaml
  workerman:
    reload_strategy:
      max_requests:
        active: true
        requests: 1000
  ```
  See [reload strategies](reload-strategies.md) for details.

## Static and Global State That Survives Requests

### The problem

Static class properties and global variables stay between requests.
So do closures that capture variables by reference.
PHP-FPM starts each request with clean memory.
A long-running worker does not, so correct PHP-FPM code can leak state.

### Detection

- Values unexpectedly persisting across requests
- Singletons that return different results for different calls without an obvious reason
- Test code that passes in isolation but fails when run in sequence

### Mitigation

- **Avoid static state entirely** for request-scoped data.
- If you must use static properties, for example for a cache, clear them when you do not need them. Each worker has its own copy.
- **Prefer dependency injection** over global state.
- Use the `exception` reload strategy to restart the worker when an unexpected exception occurs:
  ```yaml
  workerman:
    reload_strategy:
      exception:
        active: true
  ```

## Share Data Between Workers

Each worker is a separate process with its own memory.
A static property or a service property is not visible to the other workers.

APCu gives one small store to all processes that the master process forks: HTTP workers, scheduler tasks, supervised processes and Messenger consumers.
PHP makes the APCu memory in the master process, before the fork.

### Setup

APCu is off for CLI by default. Turn it on in `php.ini`:

```ini
apc.enable_cli = 1
apc.shm_size = 32M
```

Then use `apcu_store()` and `apcu_fetch()`, or a Symfony cache pool:

```yaml
# config/packages/cache.yaml
framework:
  cache:
    pools:
      app.shared:
        adapter: cache.adapter.apcu
```

If a cache pool uses `cache.adapter.apcu` and the loaded `apcu` extension is off for CLI, `start` and `restart` write a warning to `log_file`.
The server starts in both cases:

* With `apc.enable_cli = 0`, the pool stores nothing.
* With `apc.enabled = 0`, the pool throws an exception when the application uses it.

With `apc.enable_cli = 1`, the default `cache.adapter.system` also uses APCu. All workers share its entries.

For a counter, use `apcu_inc()`. It is atomic. A read and a write through a cache pool are two steps, and two workers can lose a count.

### Limits

* A `reload` replaces the workers. The master process keeps the memory, so the data stays.
* A `restart`, or a `stop` and a `start`, ends the master process. The data is lost.
* A console command is a different process. It does not see the data of the server. For example, `cache:pool:clear app.shared` does not clear the pool of the server.
* The data is for one host. Each host and each container has its own APCu. For more than one, use Redis or a different shared store.
* The memory has a fixed size, set by `apc.shm_size`. When it is full, APCu can remove all entries. Do not keep data that you cannot make again.

## Blocking IO on the Event Loop

### The problem

Workerman is single-threaded per worker process and uses an event loop. **Any blocking call in a request handler stalls the entire worker** — no other request can be processed until the blocking call completes.

Common blocking operations:

- **`sleep()`** — this suspends the whole worker. Use Workerman's `Timer` or Symfony's scheduler instead.
- **`file_get_contents()` / `file()` on slow remote URLs** — the worker cannot accept other requests while waiting.
- **`curl_exec()`** in synchronous mode.
- **Heavy file operations** on slow disks or NFS mounts.
- **`usleep()`** — same as `sleep()` but at microsecond resolution.

### Detection

- All requests to a particular worker hang simultaneously
- The server becomes unresponsive under load
- Response times are highly variable depending on which requests land on which worker

### Mitigation

- **Set [`max_execution_time`](configuration.md#max-execution-time)** so that a stuck request cannot block a worker forever. Also set a timeout on each network call.
- **Do not use `sleep()`, `usleep()`, or `time_nanosleep()` in request handlers.** Use Workerman's `Timer::add()` or the bundle's [scheduler](scheduler.md) for periodic work.
- **Send independent HTTP requests in parallel**, for example with the async requests of Guzzle. This makes the wait shorter. The worker still blocks until you have the last response.
- **Offload slow operations** to a separate worker process running as a [supervised process](supervisor.md).
- **Increase the number of worker processes** (`processes: N`) so that other workers can handle requests while one is blocked. This treats the symptom, not the cause — still aim to fix blocking calls.
- Consider using the `php-event` extension for better event-loop performance.

## Database Connections Going Stale

### The problem

Database servers close idle connections after a timeout (`wait_timeout` in MySQL, `idle_in_transaction_session_timeout` in PostgreSQL).
A long-running worker keeps its connection open.
If it sends no query for too long, the database server closes the connection without a message.
The next query then fails with `MySQL has gone away` or a similar error.

This also affects the Doctrine `EntityManager`, because it keeps the connection.

### Detection

- Intermittent `MySQL has gone away` / `SQLSTATE[HY000] [2006]` errors
- Errors that disappear when you reload the worker (because the connection is re-established)
- `PDOException: SQLSTATE[HY000]: General error: 2006 MySQL server has gone away`

### Mitigation

- **Keep the Doctrine integration on** (the default). With `doctrine/doctrine-bundle`, the bundle checks the open connections before a request, closes the dead ones and rolls back transactions that a request left open. See [configuration.md](configuration.md#doctrine) and the `check_interval` option.
- **Use `idle_connection_ttl`.** DoctrineBundle has this option for long-running processes. It closes connections that were opened too long ago. Check the DoctrineBundle docs for your version.
- **Set `wait_timeout` for the idle time.** MySQL counts the time since the last query of a connection. A value that you raise must be longer than the longest pause of a worker.

> **Note:** The `max_requests` reload strategy does not solve this problem. It counts requests, not time, so a worker without traffic keeps its old connection.

## Opcache Caveats

### The problem

PHP's opcache caches compiled PHP files in shared memory. In a long-running worker:

1. **File-monitor reload and opcache** — The `file_monitor` strategy finds file changes and reloads the workers. The opcache setting `validate_timestamps` controls if PHP checks the files on disk. If `opcache.validate_timestamps=0` (common in production for performance), PHP never looks at the files by itself. The `file_monitor` reload and `bin/console workerman:server reload` both go through the master process, which invalidates its OPcache first (see [Deployment](deployment.md#opcache)). A worker that the server replaces alone, for example by the `always` strategy, does not get this invalidation.

2. **Development workflow** — In dev mode with `file_monitor` active, you need `opcache.validate_timestamps=1` and `opcache.revalidate_freq=0` so that code changes are picked up immediately.

3. **Memory limit** — Opcache uses shared memory of a fixed size. A large application can fill it.
Then opcache stops caching new files, and PHP compiles them each time. You get no message.

### Detection

- Code changes are not reflected after a reload (stale opcache)
- After a switch of a release symlink, `bin/console workerman:server reload` still runs the old release: use `restart` (see [Deployment](deployment.md#deploy-script))
- `opcache.status` shows a full shared memory pool

### Mitigation

- **Development** — Set in your `php.ini`:
  ```ini
  opcache.enable=1
  opcache.validate_timestamps=1
  opcache.revalidate_freq=0
  opcache.memory_consumption=256
  ```
- **Production** — If `opcache.validate_timestamps=0` for maximum performance:
  - Run `bin/console workerman:server reload` after the deploy. On a reload, the master process invalidates every script in its OPcache (`Utils::clearOpcache()`), and the new workers use that cache. See [Deployment](deployment.md#opcache).
  - Do not call `opcache_reset()` in a separate deploy script: it is another PHP process and cannot reach the OPcache of the running server.
  - Or use `bin/console workerman:server restart` (which starts a completely new set of workers) instead of `reload`.
  - Or set `opcache.validate_timestamps=1` with `opcache.revalidate_freq=2` (check every 2 seconds — acceptable for most deployments).
- **Monitor opcache memory** — Use `opcache_get_status()['memory_usage']['free_memory']` in a health-check endpoint or (for prometheus) expose it via the [symfony-opcache-metrics](https://github.com/ovrflo/symfony-opcache-metrics) bundle.
- **Use the `always` reload strategy during a deploy** only with `opcache.validate_timestamps=1`.
  The server then replaces each worker after one request, and the new worker reads the new files.

## gRPC Extension and Fork Safety

### The problem

The `grpc` PHP extension starts background threads.
The scheduler forks a child process for each task.
Such a child can **deadlock** on these threads, unless you turn fork support on.

### Symptoms

- Scheduled tasks that run in a forked child process hang indefinitely
- Worker processes become unresponsive after executing scheduled tasks
- No error logged — the process simply stops responding

### Mitigation

- **Set `GRPC_ENABLE_FORK_SUPPORT=1`** in your environment before starting the Workerman server:
  ```bash
  export GRPC_ENABLE_FORK_SUPPORT=1
  bin/console workerman:server start
  ```
  A line in the `.env` file is not enough.
  `grpc` reads the variable when PHP starts, before Symfony reads `.env`.
  Instead of the variable, you can set `grpc.enable_fork_support=1` in `php.ini`.
- **Do not set the variable to `0`.** In our tests, the server then did not start.
- **Do not create a `Grpc\Channel` before the workers start**, for example in your front controller.
  With `GRPC_ENABLE_FORK_SUPPORT=1`, the server then did not start in our tests
  (`Oops, failed to shutdown gRPC Core after fork()`).

When the `grpc` extension is loaded, `start` writes one warning to the log file.
The warning is about fork support when the environment at the start of PHP does not have `GRPC_ENABLE_FORK_SUPPORT=1`
and `php.ini` does not have `grpc.enable_fork_support=1`. A line in a `.env` file does not count.
The value `0` has its own warning.

Without fork support, a gRPC **call** in a worker can also hang.
In our tests, a call with a 200 ms deadline never returned in some workers.
The bundle cannot end such a call. Set `GRPC_ENABLE_FORK_SUPPORT=1`.
[`max_execution_time`](configuration.md) limits the time of an HTTP request, but not a call during the start of a worker.

### The other direction: shutdown hangs and SIGKILL termination

Fork support fixes the deadlock *inside* forked children.
A second grpc problem stays.
`grpc_shutdown()` runs when a PHP process exits.
It can hang with no end in a forked child.
We saw this on macOS with Homebrew PHP. A child that hangs never ends, also when its work is finished.
The supervisor cannot start such a supervised process again.
Failed runs leave live processes behind.

HTTP, scheduler, supervisor and Messenger workers can also hang when they end.
We measured this on Linux with PHP 8.4 and `ext-grpc` 1.86.0.
Without `GRPC_ENABLE_FORK_SUPPORT`, and with no gRPC channel, each worker hung in each of 20 runs:
after an exception, `max_requests`, `reload`, `reload -g`, `stop` and `stop -g`.
A worker that reloads itself then stays for ever, and no new worker starts.
With a channel in a worker, the worker crashed instead (exit status 134 or 139).
With `GRPC_ENABLE_FORK_SUPPORT=1`, no worker hung or crashed when it ended.

So when the `grpc` extension is loaded, the bundle ends each worker with **SIGKILL**, not with `exit()`.
The worker first does its usual work: `onWorkerStop` listeners, open responses, OpenTelemetry spans and shutdown functions.
Only then does it end itself.
See [`ProcessTerminator`](../src/Util/ProcessTerminator.php).
The cache warmup child also ends with SIGKILL, through `posix_kill()`.
SIGKILL skips the shutdown of all PHP modules.
A scheduler task child, on every host, replaces itself with a `php -n -r 'exit(<code>);'` process.
That process does not load `grpc`.
The child uses SIGKILL only when `pcntl_exec` is missing or fails.

- **Trade-off:** on grpc hosts, no worker runs destructors.
  Workers run their `register_shutdown_function()` callbacks first.
  A process that ends through `ProcessTerminator` (for example a supervised process whose method returns) runs neither.
  A scheduler task child runs neither, on any host.
- **Log lines on grpc hosts:** the master writes `exit with status 9` for each worker that ends, also after a normal reload.
  A log line that you write just before the end still arrives.
- **Stop and reload on grpc hosts:** prefer `stop` and `reload` without `-g` (SIGINT and SIGUSR1).
  A graceful stop is `SIGQUIT`, or `SIGTERM` with `graceful_sigterm`.
  It ends after `graceful_stop_timeout` (default 30 seconds) at the latest, with SIGKILL.
  On grpc hosts it can wait that long for children that hang in `grpc_shutdown`.
- **Daemon start:** `start -d` uses short processes that only fork the master.
  The bundle ends them with SIGKILL, on each host, so they cannot hang in `grpc_shutdown()`.
  They run no shutdown functions and no destructors.
  An older version could leave such a process, also with a zombie master under it.
  The old hung process and the running master have the same title, and both can have parent PID 1.
  The PID file holds the PID of the running master. Do not stop that process.
  The old hung process has no `WorkerMan: worker process` child.
  Stop it by hand only when both checks agree.

## Big StreamedResponse Bodies Are Cut

### The problem

A `StreamedResponse` writes all its chunks in one step of the event loop. The client cannot read in between, so the send buffer of the connection fills up. When more than about 1 MB is waiting (`maxSendBufferSize`), Workerman drops the next chunk. On a Unix socket this can occur earlier than on TCP, because the kernel buffer is smaller.

### Detection

The bundle logs a warning, `Streamed response was cut`, and closes the connection. The client sees a broken chunked body (the last chunk `0\r\n\r\n` is missing).

### Mitigation

- Do not stream big bodies with `StreamedResponse`. Use `BinaryFileResponse` for files. It sends the file in pieces and waits for the client.
- Make the response smaller, or serve the big file from a reverse proxy or a CDN.

## Sessions in a long-running worker

A worker process handles many requests, but a Symfony session belongs to one request.
The session listener opens it from the request cookie.
It saves it before the server sends the response.
`tests/SessionTest.php` sends two requests to a test server with one worker.
The request without the session cookie gets an empty session, not the value of the first request.
The test also checks that `SessionInterface::migrate()` sends a new session ID.

Keep sessions in the session storage of Symfony.
The test application uses the mock-file factory.
Do not keep request data in a global such as `$_SESSION` after the request ends.
Such data stays for the next request of the same worker.

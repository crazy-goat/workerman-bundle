# Troubleshooting

Workerman keeps the Symfony kernel and DI container alive across requests. This is the source of its performance advantage — and also the source of the most common surprises when moving from a traditional PHP-FPM setup.

This page documents the long-running worker gotchas, how to recognise them, and what to do about them.

## Symfony Container Reuse and Service State Pollution

### The problem

In PHP-FPM each request gets a fresh container. In Workerman the same container instance lives for the lifetime of the worker (potentially thousands of requests). **Any service that accumulates state will carry that state into the next request.**

Commonly affected services:

- **Doctrine's `EntityManager`**: It has an internal identity map. After the first request, entities loaded in that request remain in the identity map. Subsequent requests see stale data unless `EntityManager::clear()` is called.
- **Monolog handlers with buffering**: Memory or stream handlers that buffer log entries will grow unbounded.
- **Custom repositories / services that cache results in instance properties**: Any service that stores request-scoped data in a property will leak data between requests.
- **Kernel state**: The Symfony kernel itself can accumulate state — e.g. the `_request_stack` can grow if requests are not properly popped.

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

- **Ensure services are stateless or properly reset**. The best approach is to mark request-scoped services as `kernel.reset`-aware by implementing `Symfony\Contracts\Service\ResetInterface` (or adding a `reset()` method with the `kernel.reset` tag). Workerman calls `kernel.reset` after each request.
- **Use `EntityManager::clear()`** before each request in a middleware or event listener (or rely on the Doctrine bundle's `Doctrine\Bundle\DoctrineBundle\ManagerConfigurator` when it is correctly configured for the Workerman runtime).
- **Use the `max_requests` or `always` reload strategy** to periodically recreate the container as a safety net:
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

Static class properties, global variables, and closures that capture variables by reference persist across requests. Code that works correctly in PHP-FPM (where the process is killed after the request) can silently leak state in a long-running worker.

### Detection

- Values unexpectedly persisting across requests
- Singletons that return different results for different calls without an obvious reason
- Test code that passes in isolation but fails when run in sequence

### Mitigation

- **Avoid static state entirely** for request-scoped data.
- If you must use static properties (e.g. for a memoisation cache), ensure they are scoped per worker and cleared when no longer needed.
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
- **Use non-blocking HTTP clients** such as `React\Http\Browser` or Guzzle with the `curl` handler in parallel mode.
- **Offload slow operations** to a separate worker process running as a [supervised process](supervisor.md).
- **Increase the number of worker processes** (`processes: N`) so that other workers can handle requests while one is blocked. This treats the symptom, not the cause — still aim to fix blocking calls.
- Consider using the `php-event` extension for better event-loop performance.

## Database Connections Going Stale

### The problem

Database servers close idle connections after a timeout (`wait_timeout` in MySQL, `idle_in_transaction_session_timeout` in PostgreSQL). In a long-running worker, a DB connection opened at worker start will be silently closed by the server if no query is executed within the timeout window. The worker will then throw a `MySQL has gone away` or similar error on the next query.

This also affects Doctrine's `EntityManager` which holds a reference to the connection.

### Detection

- Intermittent `MySQL has gone away` / `SQLSTATE[HY000] [2006]` errors
- Errors that disappear when you reload the worker (because the connection is re-established)
- `PDOException: SQLSTATE[HY000]: General error: 2006 MySQL server has gone away`

### Mitigation

- **Enable the `max_requests` reload strategy** so workers are recycled before connections go stale:
  ```yaml
  workerman:
    reload_strategy:
      max_requests:
        active: true
        requests: 500
  ```
- **Use `idle_connection_ttl`.** DoctrineBundle has this option for long-running processes. It closes connections that were idle for too long. Check the DoctrineBundle docs for your version.
- **Set `wait_timeout` appropriately** on your MySQL server (at least higher than your `max_requests` × average request duration).
- **Check the connection before each request with a middleware.** It runs `SELECT 1` in a `try`/`catch`. If the query fails, it calls `close()`. Doctrine then opens a new connection on the next query:
  ```php
  use CrazyGoat\WorkermanBundle\Http\Request;
  use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
  use Doctrine\ORM\EntityManagerInterface;
  use Workerman\Protocols\Http\Response;

  final readonly class DoctrinePingMiddleware implements MiddlewareInterface
  {
      public function __construct(
          private EntityManagerInterface $entityManager,
      ) {}

      public function __invoke(Request $request, callable $next): Response
      {
          $connection = $this->entityManager->getConnection();

          try {
              $connection->executeQuery('SELECT 1');
          } catch (\Throwable) {
              // The connection is stale. Close it. Doctrine reconnects on the next query.
              $connection->close();
          }

          return $next($request);
      }
  }
  ```

## Opcache Caveats

### The problem

PHP's opcache caches compiled PHP files in shared memory. In a long-running worker:

1. **File-monitor reload vs. opcache** — When using `file_monitor` reload strategy, file changes are detected and the worker reloads. However, opcache's `validate_timestamps` setting controls whether PHP checks if files have changed on disk. If `opcache.validate_timestamps=0` (common in production for performance), PHP never looks at the files by itself. The `file_monitor` reload and `bin/console workerman:server reload` both go through the master process, which invalidates its OPcache first (see [Deployment](deployment.md#opcache)). A worker that is replaced alone, for example by the `always` strategy, does not get this invalidation.

2. **Development workflow** — In dev mode with `file_monitor` active, you need `opcache.validate_timestamps=1` and `opcache.revalidate_freq=0` so that code changes are picked up immediately.

3. **Memory exhaustion** — Opcache uses a fixed-size shared memory buffer. If your application grows significantly, opcache may run out of memory and stop caching new files, silently falling back to interpreting them.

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
- **Use the `always` reload strategy during an active deploy window** only with `opcache.validate_timestamps=1`: each worker is then replaced after one request and reads the new files.

## gRPC Extension and Fork Safety

### The problem

If you have the `grpc` PHP extension installed, it spawns internal background threads. Forking a worker process (which happens in the scheduler when tasks run in forked child processes) will **deadlock** in these extension threads unless fork support is explicitly enabled.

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
  Or add it to your `.env` file:
  ```dotenv
  GRPC_ENABLE_FORK_SUPPORT=1
  ```

The server prints a warning at start-up when the `grpc` extension is loaded
and `GRPC_ENABLE_FORK_SUPPORT` is unset.

### The other direction: shutdown hangs and SIGKILL termination

Fork support fixes the deadlock *inside* forked children, but it leaves a
second grpc hazard: `grpc_shutdown()` — which runs when a PHP process
exits — can hang indefinitely in a forked child (observed on macOS with
Homebrew PHP; the shutdown handler waits on a condition variable that
never fires). A supervised process worker or a scheduled task child that
finishes its work therefore never dies, the supervisor cannot respawn it,
and failed runs leave live processes behind.

Because of this, when the `grpc` extension is loaded the bundle terminates
worker children with **SIGKILL** instead of `exit()` (see
[`ProcessTerminator`](../src/Util/ProcessTerminator.php), which is also
used by the cache-warmup child via `posix_kill()`). SIGKILL bypasses PHP
module shutdown entirely. Scheduler task children use a separate
`php -n -r 'exit(<code>);'` hand-off, so the `grpc` extension is not loaded in
the hand-off process; SIGKILL is only their fallback when `pcntl_exec` is
unavailable or fails.

- **Trade-off:** destructors and `register_shutdown_function()` callbacks
  are skipped for supervised processes on grpc hosts, and for every scheduler
  task child (the hand-off skips PHP shutdown). Logging directly before
  termination is unaffected (it is synchronous).
- **Stop/reload on grpc hosts:** prefer *non-graceful* `stop` / `reload`
  (SIGINT/SIGUSR1). A graceful stop (`SIGQUIT`, or `SIGTERM` with
  `graceful_sigterm`) now has a `graceful_stop_timeout` SIGKILL backstop, so
  it ends, but on grpc hosts it can wait up to that timeout (default 30 s)
  for children stuck in `grpc_shutdown`.
- **Zombie master after a hung daemonize intermediate:** when the
  intermediate hangs in `grpc_shutdown()` it never reaps the SIGINTed
  master, which stays a zombie. Since issue #651 the liveness check reads
  the kernel state via `ps -o stat=` on macOS/BSD (a zombie reports state
  `Z`), so `workerman:server stop` no longer waits out the full
  `stop_timeout` in this scenario and returns success once the master is
  dead. The hung intermediate itself is still not reaped/killed on
  non-Linux; clean it up by hand if it accumulates.

## Big StreamedResponse Bodies Are Cut

### The problem

A `StreamedResponse` writes its chunks in one event-loop tick. The client cannot read in between, so the send buffer of the connection fills up. When more than about 1 MB is waiting (`maxSendBufferSize`), Workerman drops the next chunk. On a Unix socket this can occur earlier than on TCP, because the kernel buffer is smaller.

### Detection

The bundle logs a warning, `Streamed response was cut`, and closes the connection. The client sees a broken chunked body (the last chunk `0\r\n\r\n` is missing).

### Mitigation

- Do not stream big bodies with `StreamedResponse`. Use `BinaryFileResponse` for files. It sends the file in pieces and waits for the client.
- Make the response smaller, or serve the big file from a reverse proxy or a CDN.

## Sessions in a long-running worker

A worker process handles many requests, but a Symfony session is scoped to one
request: the session listener opens it from the request cookie and saves it
before the response is sent. tests/SessionTest.php runs two requests on the
same single-worker test server and asserts that a request without the session
cookie gets an empty session, not the value written by the first request. It
also checks that SessionInterface::migrate() sends a new session id.

Keep sessions on Symfony's session storage (the test app uses the mock-file
factory, as a test app should). Do not keep request data in a global such as
$_SESSION outside the request lifecycle: that is the state that would survive
into the next request on the same worker.

## Ports used by the test suite

`composer test` boots a real Workerman daemon that binds **127.0.0.1:8888**,
**127.0.0.1:9999** and **127.0.0.1:9991** by default (the last is the
middleware dispatch-contract server). `tests/App/TestPorts.php` is the single
source for the kernel, the bootstrap readiness check, the wait script and every
test client. Override a port with `WMB_PORT_HTTP`, `WMB_PORT_SECOND` or
`WMB_PORT_THIRD` (1..65535); the listen *address* is `WMB_LISTEN_ADDR`
(default `127.0.0.1`).

To run two worktrees on the same host, give the second worktree its own set and
override all three ports so no default is left behind:

```bash
WMB_PORT_HTTP=18888 WMB_PORT_SECOND=19999 WMB_PORT_THIRD=19991 composer test
```

A non-default set compiles into its own `var/cache/ports-<ports>-<address-hash>`
directory, so changing either the ports or `WMB_LISTEN_ADDR` gets a fresh
container. The default set keeps `var/cache/<env>`: after changing only
`WMB_LISTEN_ADDR` with the default ports, stop the daemon and remove
`var/cache/<env>` so the new bind address is not masked by the cached one.

"Address already in use" during `composer test` means one of the three ports
is held by a stale daemon or an unrelated service. Find and free it (replace
the ports with your `WMB_PORT_*` values when you use overrides):

```bash
lsof -i :8888 -i :9999 -i :9991   # or: ss -tlnp | grep -E '8888|9999|9991'
php tests/App/index.php stop       # stop a daemon left by an interrupted run
```

Additional knobs (parallel runs across git worktrees, ephemeral Docker port
publishing) are documented in
[CONTRIBUTING.md](../CONTRIBUTING.md#parallel-test-runs-across-git-worktrees).

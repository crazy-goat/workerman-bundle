# Configuration

This page lists every config key and every environment variable of the bundle.
All keys live under `workerman:` in `config/packages/workerman.yaml`.

## See the live reference

The bundle can print all keys with their defaults and help texts:

```bash
bin/console config:dump-reference workerman
```

> **Note:** `bin/console` is the console of your application.
> It is not the `bin/` directory of this bundle.

## Top-level keys

| Key | Type | Default | What it does |
|-----|------|---------|--------------|
| `runtime_dir` | string | `%kernel.project_dir%` | Deprecated. It has no effect and will be removed in 1.0. Use the `WORKERMAN_RUNTIME_DIR` variable to move the runtime files. See [build-packaging.md](build-packaging.md#writable-paths). |
| `user` | string or null | `null` | The Unix user name of the processes. `null` means the current user. When root starts the server, an unknown name stops the start. |
| `group` | string or null | `null` | The Unix group name of the processes. `null` means the group of `user`. When root starts the server, an unknown name stops the start. |
| `stop_timeout` | int, seconds | `2` | The time a worker gets to end after a stop or reload. Then the master kills it (not with a graceful stop, `-g`). |
| `graceful_sigterm` | bool | `false` | Treats `SIGTERM` like `SIGQUIT`: a running request may finish before the worker stops. Docker and Kubernetes send `SIGTERM`. The default keeps Workerman's fast stop. |
| `graceful_stop_timeout` | int, seconds, minimum 1 | `30` | The time a graceful stop (`SIGTERM` or `SIGQUIT`) may take before the master kills the workers with `SIGKILL`. |
| `cache_warmup_timeout` | int, seconds, minimum 1 | `30` | The maximum time to wait for the cache warmup in the forked process. The `WORKERMAN_CACHE_WARMUP_TIMEOUT` variable overrides it. |
| `status_timeout` | int, seconds | `5` | The maximum time to wait for the status file after the `status` command sends a signal. |
| `event_loop` | `auto`, `select` or `event` | `auto` | The event loop of all processes of the server. See [Event loop](#event-loop). |
| `pid_file` | string, not empty | `%kernel.project_dir%/var/run/workerman.pid` | The file that holds the PID of the master process. It must not end with `.status` or `.server-status`, the suffixes of the status file: `start` and `restart` then stop with an error. |
| `log_file` | string, not empty | `%kernel.project_dir%/var/log/workerman.log` | The Workerman log file. It must be a file path that Workerman can append to and stat: `/dev/stdout`, `/dev/stderr`, `/dev/fd/1`, `/dev/fd/2`, `/dev/tty`, `/proc/self/fd/N` and `php://...` are rejected. Run the server in the foreground to send logs to stdout. Workerman cuts the file when it is bigger than `log_file_max_size`. |
| `log_file_max_size` | int or null, bytes, minimum 0 | `null` | The size limit of `log_file`. `null` leaves the value of Workerman (`10485760`, 10 MB) or of your application. `0` never cuts the file. See [Log file size](#log-file-size). |
| `stdout_file` | string, not empty | `%kernel.project_dir%/var/log/workerman.stdout.log` | The file that gets all output (`echo`, `var_dump`) when the server runs as a daemon. |
| `max_package_size` | int, bytes | `10485760` (10 MB) | The maximum size of one request. A server can replace it with its own `body_size_cap`, which can be lower or higher. See [security.md](security.md#body_size_cap-per-server). |
| `max_send_buffer_size` | int or null, bytes, minimum 1048576 | `null` | The number of bytes that a connection can keep to send later. `null` leaves the value of Workerman (1 MB) or of your application. See [http-server.md](http-server.md#send-buffer). |
| `connection_timeout` | int, seconds, minimum 0 | `120` | The maximum time to wait for a complete request. It protects against slowloris attacks. `0` turns it off. |
| `keepalive_timeout` | int, seconds, minimum 0 | `30` | The maximum time an idle keep-alive connection stays open. `0` turns it off. |
| `response_chunk_size` | int, bytes, minimum 1 | `8192` | The chunk size of streamed responses. Values below 8192 are raised to 8192; 0 and negative values are rejected. See [http-server.md](http-server.md#files-and-streamed-responses). |
| `trusted_hosts` | list of strings | `[]` | Regular expressions for allowed `Host` headers. Write them without delimiters, for example `^example\.com$`. A request with another `Host` gets a 400 error. An empty list accepts all hosts. |
| `warm` | list of service IDs | `[]` | Services that each HTTP worker builds when it starts. See [warm](#warm). |

## Log file size

Workerman checks the size of `log_file` after each line that it writes there.
When the file is bigger than the limit, Workerman keeps the second half of the file and deletes the older lines.
It makes no backup.
It writes the kept lines to `<log_file>.tmp`, and then renames that file to `log_file`.
Thus the log gets a new file, with the owner of the process that wrote the line.
A `tail -f` stops to show new lines, and a symbolic link becomes a regular file.

```yaml
workerman:
  log_file_max_size: 0
```

With `0`, the file grows with no limit.
Use `logrotate`, or another tool, to rotate the file.
Use `0` also if you need each log line: when several processes write at the moment of a cut, Workerman can lose new lines too.
A small limit makes this more frequent.
Workerman opens the file again for each line, so the tool does not need to send a signal.

The value can come from `%env(int:NAME)%`.
It must be `0` or more.
With a negative value, `start` and `restart` stop with an error, and a server that runs continues to run. `stop` and `status` still work.
With a value that is not a number, each command stops with an error, also `stop`. Correct the variable first.
The server reads the value at `start` and `restart`.
A `reload` does not change the limit of the running server.
The `stop`, `status` and `reload` commands of the front controller write their own lines to the log. For these lines, they use the value that they read.

The limit applies only to `log_file`, not to `stdout_file`.

## Event loop

The event loop waits for sockets, timers and signals.
Each process of the server uses the loop that `event_loop` names, unless your code sets `$worker->eventLoop`.

```yaml
workerman:
  event_loop: select
```

- `auto`: Workerman chooses. It uses `event` when PHP has the `event` extension (`ext-event`), or else `select`. `ext-ev` alone does not change this. The bundle keeps a value that your application writes to `Worker::$eventLoopClass`.
- `select`: the loop that uses `stream_select()`. Use it to check if `ext-event` causes a problem.
- `event`: the loop of `ext-event`. Without the extension, `start` and `restart` stop with an error, and a server that runs continues to run.

Write the value in lower case.
An empty value (`null` or an empty string) means `auto`.
The value can come from `%env()%`.
The server reads it at `start` and `restart`.
A `reload` does not change the loop.
The `event-loop` column of the start screen and of `status` shows the loop that runs.

### The limit of `select`

`select` cannot watch a descriptor with the number 1024 or higher.
The limit applies to each process.
It applies to the descriptor number, not only to the number of connections.
Open files and database connections also use these numbers.
With such a descriptor, `stream_select()` returns `false` at once.
Workerman then handles each socket as ready, so the process can use 100% of one CPU core.
Workerman writes `System call select exceeded the maximum number of connections 1024` only when it watches more than 1024 sockets.
Thus the problem can start with no log line.
If a process needs more descriptors, use `event`.
See also [Connection limit](http-server.md#connection-limit).

## servers

`servers` is a list. Each entry is one server: one listening socket and its workers.
A worker is a child process that handles requests.
The default of `servers` is an empty list.

Example:

```yaml
workerman:
  servers:
    - name: 'Symfony webserver'
      listen: http://127.0.0.1:8080
      processes: 4
      middlewares:
        - workerman.middleware.static_files
```

| Key | Type | Default | What it does |
|-----|------|---------|--------------|
| `servers[].name` | string | required | The name of the server process. It must not be empty. |
| `servers[].listen` | string or null | `null` | The listen address, for example `http://0.0.0.0:80`. It is required. Without it, the server does not start. The value starts with a scheme. Use `http://`, `https://` or `http+unix://` (HTTP on a [Unix socket](reverse-proxy.md#unix-socket), for example `http+unix:///run/app/app.sock`). The path of a Unix socket must be absolute. For `http://` and `https://`, the host must not be empty or `*`, an IPv6 address needs brackets (for example `http://[::1]:9000`), and the port must be a number from 0 to 65535; port `0` binds a free port. A wrong host or port stops the start with an error that names the server. |
| `servers[].socket_mode` | string or null | `null` | Only for `http+unix://`. `null` means `0660`. The file mode of the socket, as a string with an octal number. A client needs write permission to connect. |
| `servers[].socket_user` | string, int or null | `null` | Only for `http+unix://`. The owner of the socket file. `null` means the `user` option when root starts the server, or else the user that starts the server. A different user needs root. |
| `servers[].socket_group` | string, int or null | `null` | Only for `http+unix://`. The group of the socket file. `null` means the `group` option when root starts the server, or else the group that the system gives. Without root, use a group of the current user. |
| `servers[].local_cert` | string or null | `null` | The path to the certificate file (PEM). `https://` needs it. The bundle rejects symbolic links. See [security.md](security.md#ssl-certificate-and-key-validation). |
| `servers[].local_pk` | string or null | `null` | The path to the private key file (PEM). `https://` needs it. The bundle rejects symbolic links. |
| `servers[].ssl_options.passphrase` | string | not set | Only for `https://`. Opens an encrypted `local_pk`. Use `%env()%`. See [security.md](security.md#more-tls-options). |
| `servers[].ssl_options.cafile` | string | not set | A PEM file with the CA certificates of your clients. The bundle rejects symbolic links. |
| `servers[].ssl_options.verify_peer` | bool | not set | `true` requires a client certificate. It needs `cafile`. |
| `servers[].ssl_options.crypto_method` | `TLSv1.2` or `TLSv1.3` | not set | The minimum TLS version. |
| `servers[].ssl_options.ciphers` | string | not set | The OpenSSL cipher list for TLS 1.2 and older. |
| `servers[].ssl_options.disable_compression` | bool | not set | Has no effect: OpenSSL does not compress. |
| `servers[].socket.backlog` | int, 1 to 2147483647 | not set | The length of the queue of new connections. Not set: the 102400 of Workerman. The kernel can cut the value. See [http-server.md](http-server.md#socket-options). |
| `servers[].socket.ipv6_v6only` | bool | not set | Only for an IPv6 address. `true`: a `[::]` listener accepts only IPv6. `false`: it also accepts IPv4. Not set: the system decides. |
| `servers[].processes` | int or null | `null` | The number of workers of this server. `null` means the number of CPUs times 2. In a container the CPU limit is used (cgroup v2 or v1), not the CPUs of the host. |
| `servers[].reuse_port` | bool | `false` | Turns on `SO_REUSEPORT`. Many processes can then use the same port. A server on a Unix socket stops with an error if this is `true`. |
| `servers[].max_connections` | int or null, minimum 1 | `null` | The maximum number of open connections of one worker. A full worker accepts no new connection until one closes. `null` means no limit. See [http-server.md](http-server.md#connection-limit). |
| `servers[].body_size_cap` | int or null, bytes, minimum 1 | `null` | The maximum request size of this server. `null` means the global `max_package_size`. |
| `servers[].proxy_protocol.enabled` | bool | `false` | Reads the PROXY protocol header (v1 and v2) that a TCP load balancer sends. The keys under `proxy_protocol` turn it on, unless `enabled` is `false`. Only for `http://`. See [http-server.md](http-server.md#proxy-protocol). |
| `servers[].proxy_protocol.trusted_sources` | list of strings | `[]` | The IP addresses or CIDR ranges of the load balancers. Required when the option is on. |
| `servers[].health_check` | string or null | `null` | A path such as `/_health`. `GET` and `HEAD` on it get 200, or 503 while the worker stops, without your app. See [health-check.md](health-check.md). |
| `servers[].access_log.path` | string or null | `null` | The file of the [access log](access-log.md). `php://stdout` and `php://stderr` work in the foreground. `null` turns the log off. `access_log: /path` is the short form. |
| `servers[].access_log.health_checks` | bool | `true` | Logs the requests that `health_check` answers. |
| `servers[].request_id` | bool | `false` | Gives each request an ID in the `X-Request-Id` header, the access log and the Monolog records. See [request-id.md](request-id.md). |
| `servers[].early_hints` | bool | `false` | Sends `103 Early Hints` when a controller calls `sendEarlyHints()`. Check your proxy first. See [http-server.md](http-server.md#early-hints-103). |
| `servers[].max_execution_time` | int, seconds, minimum 0 | `0` | The longest time for one request. `0` means no limit. See [Max execution time](#max-execution-time). |
| `servers[].hard_execution_time` | int, seconds, minimum 0 | `0` | The longest time for one request, checked by the master. `0` means no limit. See [Hard execution time](#hard-execution-time). |
| `servers[].middlewares` | list of service IDs | `[]` | The middlewares of this server. The first one is the outermost. See [middlewares.md](middlewares.md). |

`local_cert`, `local_pk` and `ssl_options` work only with `https://`.
`socket_mode`, `socket_user` and `socket_group` work only with `http+unix://`.
A server with another scheme ignores them.
`start` and `restart` then write one warning for the server to the log file.

## Max execution time

`servers[].max_execution_time` stops a request that takes too long, so that it does not block its worker forever.
It is off by default. It needs the `pcntl` functions. Without them, the worker writes a `[WARN]` line and has no limit.

```yaml
workerman:
  servers:
    - name: web
      listen: http://0.0.0.0:8080
      max_execution_time: 30
```

The time is wall-clock time in whole seconds. It covers the middlewares, the controller, a streamed response and `kernel.terminate`.

When the time is over, the worker does these steps:

1. It writes one `[ERROR]` line to the Workerman log file. The line has the server name, the method, the path without the query string and a short stack trace.
2. It answers `503 Service Unavailable` with `Connection: close`. If a part of the response was sent (also a `103 Early Hints`), it only closes the connection.
3. It tries for up to one second to write the responses that wait in a send buffer.
   In this time it also waits for the client of the `503` to close its side, so that unread input does not reset the connection.
4. It exits, and the master starts a new worker.

The log line contains the path. Do not put secrets, such as reset or invite tokens, in a path.

The limit throws no exception, so `catch (\Throwable $e)` cannot stop it. `finally` blocks do not run.
`WorkerStoppingEvent` is not sent and the kernel is not shut down. Shutdown functions and destructors run.
A worker that already stops and waits to finish requests is an exception: it sends the event and shuts the kernel down.
If they take more than 5 seconds, the system kills the worker.
Workerman also writes a `process terminated` line.

### Restart delay after an expiry

An expiry counts for the [restart delay](#restart), when `restart.delay` is above `0`.
A worker that ran at least `restart.healthy_after` seconds starts again at once.
A worker that expires sooner after its start waits `delay` seconds, and the wait doubles after each such expiry.
With `restart.delay: 0`, the new worker starts at once. Then a server where each request hangs starts a new worker about once in each limit period.

### Other requests

One worker handles one request at a time, so the other requests of this worker wait behind the slow one. When the worker exits:

- Its other connections are closed, and a response that is not fully sent after 1 second is cut.
  A client that sent a request there gets no answer, not a `503`.
  We tested 10 clients, one worker and a limit of 1 second.
  60 requests gave 12 expiries (`503`) and 12 more requests without any answer.
- Requests after the slow one on the same connection (pipelining) get no answer.
- With `reuse_port: true`, connections that wait in the queue of this worker are lost too.

Set `processes` above 1, so that other workers can answer in the meantime.

### What the limit cannot stop

PHP can act only when it has control.

- PHP code, `sleep()`, `usleep()`, `stream_select()` and `flock()` end at the limit.
- A read from a socket or an HTTP stream, `curl_exec()`, a SQLite lock wait and `shell_exec()` end only when the call itself returns.
  The limit acts after that. Many database and Redis clients read from a socket in this way.
- If such a call ends with an exception after the time is over, PHP drops the signal.
  This happens, for example, when the busy timeout of SQLite ends and PDO throws.
  The bundle then acts when the request ends: it writes the line, sends the response of the application in full and stops the worker.
  This stop is a normal one, so `WorkerStoppingEvent` is sent and the kernel is shut down.
  Code that catches the exception and never ends is not stopped.
- So set a timeout on each network and database call. A call without a timeout can still block the worker forever.

Do not use `pcntl_alarm()`, `SIGALRM` or `pcntl_async_signals()` in a request when this option is on. They replace or turn off the limit.
Stop and reload act as without this option. A call that does not return to PHP is killed when [`stop_timeout`](#top-level-keys) ends.
To end such a call without a stop, use [`hard_execution_time`](#hard-execution-time).

## Hard execution time

`max_execution_time` cannot stop a call that does not return to PHP. `servers[].hard_execution_time` can.
The master process checks the workers, and it kills a worker whose request runs too long.
It is off by default. When it is off, it costs nothing.

```yaml
workerman:
  servers:
    - name: web
      listen: http://0.0.0.0:8080
      max_execution_time: 30
      hard_execution_time: 40
```

You can use it with or without `max_execution_time`.
When both are set, `hard_execution_time` must be more than `max_execution_time`.
Keep some seconds between them, so that the `503` of the soft limit is possible.

The master looks at the workers about one time each second.
So it kills a worker up to about 2 seconds after the limit, and never before the limit.
It then does these steps:

1. It writes one `[ERROR]` line to the Workerman log file. The line has the limit, the method, the path without the query string, the server and the process ID.
2. It sends `SIGKILL` to the worker.
3. It starts a new worker.

Know these effects before you turn it on:

- The client gets a closed connection and no `503`.
- Nothing in the worker runs: no `finally` blocks, no destructors, no shutdown functions, no `kernel.terminate`, no access log line.
  A database server ends the open transaction when the connection closes.
- All other requests of this worker are lost.
- A process that the request started, for example with `shell_exec()`, is not killed.
  It can hold the connection of the client open until it ends.
- The limit covers one request in an HTTP worker. It does not cover scheduler tasks, supervised processes or Messenger consumers.
- The master uses the system clock for its one-second timer. After you set the clock back, the check waits for the same time.

The limit counts only the time in the request handler:

- Work that runs after the handler returns, for example a `Fiber` that continues later, is not watched.
- When two requests run at the same time in fibers of one worker, they share one record.
  The check can then miss a stuck request.
  It never kills because of the sum of the times of two requests, because each new request starts the time again.

Each HTTP worker writes the number, the method and the path of the running request to a small file.
The file is in the directory of `pid_file`, and the server removes its name at once.
So only that worker can write to it. The master reads the request from it, but never a process ID:
it kills only a worker that it started itself.

The cost for each request is two small writes to this file. We measured a few microseconds.
The limit also needs a `pid_file` directory in which the master can create a file.
If it cannot, the log shows a `[WARN]` line and the worker has no hard limit.

## warm

`warm` is a list of service IDs.
Each HTTP worker builds these services when it starts, before the first request.
So the first request of a new worker does not pay for them.
The default is an empty list.

```yaml
workerman:
    warm:
        - 'router'
        - 'twig'
        - 'doctrine.orm.default_entity_manager'
```

- Private services work too.
- An ID that does not exist stops the container build (for example `cache:warmup`) with an error.
- If a service throws, the worker writes an `[ERROR]` line to the Workerman log file. The worker still builds the other services and answers requests. A request that needs the broken service fails as usual.
- The worker only creates each service. A lazy service, or work that a service does later (for example, the router loads its routes), is not done.
- All workers build the services at the same time. If a service opens a database connection in its constructor, check the connection limit of the database.
- Scheduler, supervisor and Messenger processes do not use this option.

A listener of [`WorkerStartedEvent`](events.md#http-worker-events) with priority `1024` builds the services.
So your listeners with a lower priority run after it.

## integrations

All integrations are on by default. The bundle adds one only when its library is in your application.
Without it, the option does nothing.

```yaml
workerman:
    integrations:
        doctrine:
            enabled: true
            check_interval: 30
        sentry: true
        opentelemetry: true
```

| Key | Type | Default | What it does |
|-----|------|---------|--------------|
| `integrations.doctrine.enabled` | bool | `true` | Turns the [Doctrine](#doctrine) integration on. `doctrine: false` is the short form to turn it off. |
| `integrations.doctrine.check_interval` | int, seconds, minimum 0 | `30` | How old the last check of the connections must be before the next one. `0` checks before each request. |
| `integrations.sentry` | bool | `true` | Turns the [Sentry](#sentry) integration on. |
| `integrations.opentelemetry` | bool | `true` | Needs `open-telemetry/sdk`. Sends the last spans before a process ends. See [opentelemetry.md](opentelemetry.md). |

### Doctrine

Needs `doctrine/doctrine-bundle`. It works on every DBAL connection of the application.

DoctrineBundle already does these things, and the bundle does not repeat them:

- After each request, it clears each entity manager. It resets a closed entity manager, so the next request can use it.
- Its option `doctrine.dbal.idle_connection_ttl` (default 600 seconds) closes a connection that was opened too long ago, before a request.

The bundle adds a middleware, which is always the first one:

- It rolls back each transaction that is still open after the response and `kernel.terminate`, or at the latest before the next request starts. It writes a warning to the log. So the next request never sees the transaction. A streamed response sends its body before this step.
- If the rollback fails, it closes the connection. Doctrine opens it again for the next query.
- Before a request, it checks each open connection with one query (`SELECT 1` on most databases). It closes a dead connection.

The bundle does not check before every request.
It checks when the last check is `check_interval` seconds old or more.
It also checks before the request that follows an exception or a `5xx` response.
Each check is one database round trip for each open connection of the worker.

A connection that dies between two checks can still fail one request.
Set `check_interval: 0` to check before every request, if this is not acceptable.

With the DBAL option `auto_commit: false`, a transaction is always open. The bundle then rolls back after each request that used the connection.

The rollback needs a worker that handles one request at a time. All values of [`event_loop`](#event-loop) do this. If you set a Fiber event loop yourself, turn this integration off.

The bundle does not see a transaction that you start with plain SQL (`executeStatement('BEGIN')`) or on the PDO object.

The middleware and the rollback are for HTTP requests only:

- **Messenger consumers** ([messenger.md](messenger.md)) reset the entity managers after each message (DoctrineBundle does this). Messenger has the bus middlewares `doctrine_ping_connection`, `doctrine_close_connection` and `doctrine_transaction` for the connections.
- **Scheduler tasks** run in a new child process each time. Nothing stays for the next run.
- **Supervised processes** run one method for a long time. Check or close the connection in your method.

### Sentry

Needs `sentry/sentry-symfony`.

Version 5.12 or newer already starts a new Sentry context for each request at `kernel.request` and ends it after `kernel.terminate`.
So the user, the tags and the breadcrumbs of a controller do not reach the next request.

The bundle adds what is outside that window:

- It pushes a new scope before the request and pops it after the last step of the request. This covers data that a Workerman middleware or a late `kernel.terminate` listener sets. `sentry-symfony` 5 needs this: with `sentry: false`, such data can reach the next request. Version 6 separates the requests without it.
- It flushes the Sentry client before a process ends. So the buffered logs and metrics are not lost.
  This happens when an HTTP worker stops or reloads, when a scheduler task ends and when the scheduler stops.
  It also happens when a supervised process or a Messenger consumer ends.
  The time limit is `stop_timeout` seconds (at least 1). Then the process is killed with `SIGALRM`.

A supervised process whose method does not return is killed at stop. It sends nothing then.
A task runs in a copy of the scheduler process.
It drops the logs and metrics that the scheduler has not sent, so only the scheduler sends them.

With `sentry/sentry` 5, the Sentry context of the controller starts empty.
Data that a Workerman middleware sets on the scope is not in the events of the controller.
Set data for all events on the global scope.

For Messenger consumers, `sentry-symfony` has its own option `sentry.messenger`. For the errors of scheduler tasks and supervised processes, the bundle adds nothing.

## messenger

Each item of this list runs `messenger:consume` in its own processes.
See [messenger.md](messenger.md) for the behaviour.
It needs `symfony/messenger`.

| Key | Type | Default | What it does |
|-----|------|---------|--------------|
| `messenger[].transports` | list of strings | required | The transport names, in the order of priority. |
| `messenger[].processes` | int, minimum 0 | `1` | The number of processes. |
| `messenger[].limit` | int or null, minimum 1 | `null` | The process ends after this number of messages, then it starts again. |
| `messenger[].memory_limit` | int or string or null | `null` | Bytes, or a value like `128M`. |
| `messenger[].time_limit` | int or null, seconds, minimum 1 | `null` | The process ends after this time, then it starts again. |
| `messenger[].failure_limit` | int or null, minimum 1 | `null` | The process ends after this number of failed messages. |
| `messenger[].sleep` | int or null, seconds, minimum 0 | `null` | The wait when the transports are empty. `null` means the default of Messenger (1). |
| `messenger[].bus` | string or null | `null` | The bus for the received messages. |
| `messenger[].queues` | list of strings | `[]` | Consume only from these queues. |

## restart

The restart backoff slows down a process, the scheduler or an HTTP worker that fails at once.
See [supervisor.md](supervisor.md#restart-delay) for how it works and for the per-process override.
A worker that cannot boot the application waits also with `delay: 0`.
This also applies to an HTTP worker that cannot create a middleware.
The first wait is then 1 second.

| Key | Type | Default | What it does |
|-----|------|---------|--------------|
| `restart.delay` | int, seconds, minimum 0 | `0` | The first wait before a restart. The wait doubles after each fast failure. `0` turns the backoff off. |
| `restart.max_delay` | int, seconds, minimum 0 | `60` | The longest wait between restarts. A value below `delay` is raised to `delay`. |
| `restart.max_failures` | int, minimum 0 | `10` | After this many fast failures, write one "unhealthy" log line per worker slot. `0` turns the line off. |
| `restart.healthy_after` | int, seconds, minimum 0 | `30` | A run at least this long resets the failure counter. `0` treats every start as healthy and disables the backoff. |

## scheduler and processes

These keys help when the application runs on more than one host.

| Key | Type | Default | What it does |
|-----|------|---------|--------------|
| `scheduler.enabled` | bool | `true` | `false` starts no scheduler process. See [scheduler.md](scheduler.md#turn-the-scheduler-off-on-a-replica). |
| `scheduler.lock_factory` | string or null | `null` | The service ID of a `LockFactory` for tasks with `lock: 'shared'`. See [scheduler.md](scheduler.md#shared-lock). |
| `processes.enabled` | bool | `true` | `false` starts no supervised process. See [supervisor.md](supervisor.md#turn-the-processes-off-on-a-replica). |

## metrics

A Prometheus endpoint in a process of its own. See [Metrics](metrics.md), also for how to protect it.

| Key | Type | Default | Description |
|-----|------|---------|-------------|
| `metrics.enabled` | bool | `false` | Serve `/metrics`. |
| `metrics.listen` | string | `127.0.0.1:9100` | `host:port` of the endpoint. |

## x_sendfile

The server can send a file for a response with an `X-Sendfile` or `X-Accel-Redirect` header.
See [http-server.md](http-server.md#x-sendfile-and-x-accel-redirect) and the [security note](security.md#x-sendfile-and-x-accel-redirect).

| Key | Type | Default | What it does |
|-----|------|---------|--------------|
| `x_sendfile.enabled` | bool | `false` | Turns the option on. |
| `x_sendfile.header` | `X-Sendfile` or `X-Accel-Redirect` | `X-Sendfile` | The response header. For both names the value is an absolute file path. |
| `x_sendfile.roots` | list of strings | `[]` | Absolute directories. The server sends only files under them. The list must not be empty when the option is on. Each directory must exist at `start` and `restart`. A worker resolves the list when it starts. |

## reload_strategy

A reload strategy tells the server when to replace a worker with a new one.
You can use all strategies together.
Each strategy has an `active` switch.

Example:

```yaml
workerman:
  reload_strategy:
    exception:
      active: true
    max_requests:
      active: true
      requests: 1000
      dispersion: 20
    memory:
      active: true
      limit: 134217728
```

| Key | Type | Default | What it does |
|-----|------|---------|--------------|
| `reload_strategy.exception.active` | bool | `true` | Reload the worker each time an exception is thrown while it handles a request. |
| `reload_strategy.exception.allowed_exceptions` | list of class names | `Symfony\Component\HttpKernel\Exception\HttpExceptionInterface`, `Symfony\Component\Serializer\Exception\ExceptionInterface` | These exceptions do not cause a reload. |
| `reload_strategy.max_requests.active` | bool | `false` | Reload the worker after N requests. This helps against memory leaks. |
| `reload_strategy.max_requests.requests` | int, minimum 1 | `1000` | The number of requests after which the worker reloads. Must be at least 1. |
| `reload_strategy.max_requests.dispersion` | int, percent, 0 to 100 | `20` | Makes the workers reload at different times. With 1000 requests and 20 percent, a worker reloads after 800 to 1000 requests. Values outside 0 to 100 fail with a configuration error. |
| `reload_strategy.file_monitor.active` | bool | `false` | Reload all workers when a file changes. Use it in `dev` only. It works only in debug mode and not in a PHAR file. |
| `reload_strategy.file_monitor.source_dir` | list of paths | `%kernel.project_dir%/src`, `%kernel.project_dir%/config`, `%kernel.project_dir%/.env`, `%kernel.project_dir%/.env.local`, `%kernel.project_dir%/.env.local.php`, `%kernel.project_dir%/.env.%kernel.environment%`, `%kernel.project_dir%/.env.%kernel.environment%.local` | The directories and single files to watch. Your list replaces the defaults. See [reload strategies](reload-strategies.md#what-source_dir-takes). |
| `reload_strategy.file_monitor.file_pattern` | list of patterns | `*.php`, `*.yaml` | The files to watch inside the directories of `source_dir`. It does not apply to a single file. |
| `reload_strategy.file_monitor.polling_interval` | int, seconds, minimum 1 | `3` | The time between two checks. It is used only without `ext-inotify`. |
| `reload_strategy.file_monitor.max_files_per_tick` | int, minimum 1 | `500` | The maximum number of directory entries that one check looks at. It is used only without `ext-inotify`. |
| `reload_strategy.always.active` | bool | `false` | Reload the worker after each request. |
| `reload_strategy.memory.active` | bool | `false` | Reload the worker when it uses too much memory. |
| `reload_strategy.memory.limit` | int, bytes | `134217728` (128 MB) | The memory limit. The bundle measures PHP memory with `memory_get_usage()`. This is not the memory that `top` shows. |
| `reload_strategy.memory.gc_limit` | int, bytes | `100663296` (96 MB) | Above this memory, the worker runs `gc_collect_cycles()` to free memory. |
| `reload_strategy.memory.gc_cooldown` | int, seconds | `60` | The minimum time between two garbage collections. |
| `reload_strategy.ttl.active` | bool | `false` | Reload the worker after a time, also without requests. See [ttl](reload-strategies.md#ttl). |
| `reload_strategy.ttl.seconds` | int, seconds, minimum 1 | `3600` | The time from the start of a worker to its reload. |
| `reload_strategy.ttl.jitter` | int, seconds, minimum 0 | `0` | Each worker adds a random time from 0 to this value. |
| `reload_strategy.idle_ttl.active` | bool | `false` | Reload a worker that had no request for a time. See [idle_ttl](reload-strategies.md#idle_ttl). |
| `reload_strategy.idle_ttl.seconds` | int, seconds, minimum 1 | `600` | The time without a request after which the worker reloads. |

## build

The `build` keys set up the PHAR and the standalone binary.
See [build-packaging.md](build-packaging.md) for the commands and for what the keys do.

| Key | Type | Default | What it does |
|-----|------|---------|--------------|
| `build.build_dir` | string | `%kernel.project_dir%/build` | The output directory. |
| `build.kernel_class` | string | `App\Kernel` | The class name of your Symfony kernel. |
| `build.phar_filename` | string | `app.phar` | The name of the PHAR file. |
| `build.bin_filename` | string | `app.bin` | The name of the binary file. |
| `build.bin_php_version` | string or null | `null` | The PHP version of the binary. `null` means the current PHP version. |
| `build.sfx.url` | string or null | `null` | The URL to download `phpmicro.sfx` from. |
| `build.sfx.file` | string or null | `null` | The path to a local `phpmicro.sfx` file. |
| `build.sfx.sha256` | string or null | `null` | The SHA-256 digest of the SFX file. The bundle checks the download against it. |
| `build.sfx.allow_insecure` | bool | `false` | Turns off the TLS check of the download. Use it only for a local mirror. |
| `build.exclude_patterns` | list of regular expressions | `[]` | More files to leave out of the PHAR. The built-in rules always apply. |
| `build.exclude_files` | list of paths | `[]` | Files to leave out of the PHAR. The paths start at the project root. |
| `build.custom_ini` | string or null | `null` | Extra `php.ini` lines for the binary. It works in BIN mode only. |

Example:

```yaml
# config/packages/workerman.yaml
workerman:
  build:
    build_dir: '%kernel.project_dir%/build'
    kernel_class: 'App\Kernel'
    phar_filename: 'app.phar'
    bin_filename: 'app.bin'
    exclude_patterns:
      - '/\.git/'
    exclude_files:
      - '.env.local'
```

The SFX source is chosen in this order: `--sfx-file`, `build.sfx.file`, `--sfx-url`, `build.sfx.url`, the default URL.

### `build.sfx.sha256`

The expected SHA-256 digest of the `phpmicro.sfx` file, in hex.
The build checks a downloaded file against it directly after the download, **before** it extracts the file.
So the build never opens data that it did not check.
This protects against a damaged download and against a file that an attacker replaced.
Every build that downloads the file **needs** it, unless you pass [`--unsafe-no-checksum`](build-packaging.md#--unsafe-no-checksum).

The `--sfx-checksum` CLI option overrides this config value when provided.

```bash
# Obtain the checksum for a specific PHP version
curl -sL "https://download.workerman.net/php/php8.3.micro.sfx" | sha256sum
# After obtaining a trusted copy, use its checksum in a subsequent build:
php -d phar.readonly=0 bin/console workerman:build:bin --sfx-checksum="$(sha256sum /path/to/trusted.sfx | cut -d' ' -f1)"
```

Cross-reference: the `build.sfx` node in `src/DependencyInjection/ConfigurationTreeBuilder.php`.

### `build.sfx.allow_insecure`

Turns off TLS peer verification (`verify_peer`, `verify_peer_name`) for the SFX download.
It is **off by default**.
Turn it on only for a local mirror with a self-signed certificate.

The `--insecure` CLI option does the same.

What it means for security:
- An attacker on the network can change the download.
- The redirect rules stay the same (see [security.md](security.md#sfx-download-protection-redirect-scheme)). The build blocks a redirect from HTTPS to HTTP, or to another scheme.
- Always set `build.sfx.sha256` too, so the build checks the file.

Cross-reference: the `build.sfx` node in `src/DependencyInjection/ConfigurationTreeBuilder.php`.

## Deprecated keys

These keys are deprecated since version 0.9.3.
The bundle removes them in 1.0.
Use `StaticFilesMiddleware` instead.
See [security.md](security.md#static-files-protection).

| Key | Type | Default | What it does |
|-----|------|---------|--------------|
| `servers[].serve_files` | bool | `false` | Serves files from `root_dir`. |
| `servers[].root_dir` | string or null | `null` | The directory that `serve_files` serves. It [must exist](middlewares.md#the-check-of-the-root-directory). With `serve_files`, it must not be empty or `/`. |
| `servers[].static_files.allowed_extensions` | list of strings | `[]` | The allowed file extensions, without a dot. It works only with `serve_files` and `root_dir`. A `StaticFilesMiddleware` that you register as a service does not read it. It uses its constructor argument `$allowedExtensions`. |

## `%env()%` in `workerman.yaml`

Any value under `workerman:` can use a Symfony `%env()%` placeholder, so the
port or the number of workers can come from the environment:

```yaml
workerman:
  servers:
    - name: 'Symfony webserver'
      listen: 'http://0.0.0.0:%env(PORT)%'
```

The cache warmup puts the value into the placeholder.
The server also stores the names and values of the variables that it used.
When you start the server with a different value, it warms the cache again.
So the new value wins.
Processors work as in a normal container: `processes: '%env(int:WORKERS)%'` gives an integer.
The server validates the new values again.
Only a changed value starts a new warmup.
A config without `%env()%` starts from the cache.

There are two limits.
The user that starts the server must be able to write the cache directory.
If not, the new warmup stops with an error and does not keep the old values.
So warm up as that user, see [deployment.md](deployment.md#deploy-script).
If `PORT` is empty, `http://0.0.0.0:%env(PORT)%` stops the start with the invalid listen address error above.
A `file:` placeholder reads the file again only when its path changes.
If only the content changes, run `cache:clear` first.

After an upgrade from a version without this function, run `bin/console cache:warmup` one time.
An old cache file has no stored values.
So the first start cannot find a changed value.

## Environment variables

The bundle reads these variables.
Each variable is read from different places.
The "Read from" column shows the exact places.
Only `WORKERMAN_CACHE_WARMUP_TIMEOUT` and `WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE` look in `$_SERVER`, then `$_ENV`, then `getenv()`.

| Name | Default | What it does | Read from |
|------|---------|--------------|-----------|
| `WORKERMAN_RUNTIME_DIR` | not set | A writable directory for the runtime files, mainly in PHAR or BIN mode. Use the same value for each command. | `$_SERVER` |
| `WORKERMAN_CACHE_WARMUP_TIMEOUT` | not set | Seconds to wait for the cache warmup. It must be a whole number of 1 or more. It overrides `cache_warmup_timeout`. | `$_SERVER`, `$_ENV`, `getenv()` |
| `WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE` | not set | `1`, `true`, `on` or `yes` turns the owner check of the config cache, and the check of the cache directory in a root start, into a warning. This lowers security. Any other value keeps the strict check. See [security.md](security.md). | `$_SERVER`, `$_ENV`, `getenv()` |
| `GRPC_ENABLE_FORK_SUPPORT` | not set | Set it to `1` or `true` when `ext-grpc` is loaded, before PHP starts. A line in a `.env` file is not enough. `grpc.enable_fork_support=1` in `php.ini` does the same. Otherwise the server logs a warning. See [troubleshooting.md](troubleshooting.md). | `getenv()` |
| `WORKERMAN_CLEAN_START` | not set | Internal. Do not set it. In debug mode, `bin/console workerman:server start` uses it to give the start data to [its new process](development.md#the-server-process-after-a-start-with-binconsole). The new process removes it at once. | `getenv()` |
| `SYMFONY_DOTENV_VARS` | not set | Symfony sets it to the names of the variables that came from the `.env` files. In debug mode, a worker reads the files again only when it is set. See [reload strategies](reload-strategies.md#changes-in-env-files). | `$_SERVER`, `getenv()` |
| `SYMFONY_DOTENV_PATH` | not set | Newer Symfony versions set it to the path of the main `.env` file. The workers use it after a start without the bundle runtime. | `$_SERVER` |
| `APP_BUILD_DIR` | not set | The base build directory. `MicroKernelTrait` reads it and adds the environment name. The bundle uses the build directory of your kernel. When `root` runs a PHAR, the stub checks who can change it. | `$_SERVER` |
| `APP_CACHE_DIR` | not set | The base cache directory. `MicroKernelTrait` reads it and adds the environment name. The bundle uses the cache directory of your kernel. The PHAR stub sets it to `<runtime dir>/var/cache/build-<id>` if you did not set it. | `$_SERVER` |
| `APP_LOG_DIR` | not set | The log directory of Symfony. The PHAR stub sets it to `<runtime dir>/var/log` if you did not set it. | `$_SERVER` |
| `APP_RUNTIME` | not set | Set it to `CrazyGoat\WorkermanBundle\Runtime` to start the server through `public/index.php`. The PHAR stub sets it for you. | Symfony Runtime |
| `APP_RUNTIME_MODE` | `web=1&worker=1` in HTTP workers | The runtime mode of Symfony. The bundle sets this value only in an HTTP worker, and only if you did not set the variable. | `$_SERVER`, `$_ENV`, `getenv()` |
| `APP_ENV` | the environment of the build (PHAR) | The Symfony environment. | `$_SERVER` |
| `APP_DEBUG` | `false` (PHAR) | The Symfony debug mode. In PHAR mode `1`, `true`, `on` and `yes` turn debug on. Other values turn it off. | `$_SERVER` |

In PHAR and BIN mode, the server reads the `.env` files of the runtime directory. See [Runtime environment](build-packaging.md#runtime-environment).

## Full examples

A development config:

```yaml
# config/packages/workerman.yaml
workerman:
  servers:
    - name: 'Symfony webserver'
      listen: http://127.0.0.1:8080
      processes: 2

when@dev:
  workerman:
    reload_strategy:
      file_monitor:
        active: true
        source_dir:
          - '%kernel.project_dir%/src'
          - '%kernel.project_dir%/config'
          - '%kernel.project_dir%/.env'
          - '%kernel.project_dir%/.env.local'
        file_pattern: ['*.php', '*.yaml']
```

A production config:

```yaml
# config/packages/workerman.yaml
workerman:
  user: www-data
  group: www-data
  stop_timeout: 10
  trusted_hosts: ['^example\.com$']
  servers:
    - name: 'Symfony webserver'
      listen: http://0.0.0.0:8080
      reuse_port: true
      body_size_cap: 1048576

when@prod:
  workerman:
    reload_strategy:
      exception:
        active: true
      max_requests:
        active: true
        requests: 1000
        dispersion: 20
      memory:
        active: true
        limit: 134217728
        gc_limit: 100663296
        gc_cooldown: 60
```

# Upgrade Guide

This document lists breaking changes between releases and describes how to migrate from one version to another.

---

## Deprecations

The table below lists the deprecations currently carried by the bundle and
the version in which each is scheduled for removal. The removal target is
**1.0** — the next major (SemVer) version — for every entry. This is the
forward-looking view; past migrations live in the sections below.

| Deprecated since | Feature | Replacement | Removed in |
| --- | --- | --- | --- |
| 0.9.3 | `serve_files` / `root_dir` server options and the `static_files` node | `StaticFilesMiddleware`, registered as a service and listed under `middlewares` (see [docs/security.md#static-files-protection](docs/security.md#static-files-protection)) | 1.0 |
| 0.17.0 | `Utils::reboot()` | `Utils::reload()` | 1.0 |
| 0.23.0 | `Request::withHeader()` | `Request::setHeader()` | 1.0 |
| 0.38.0 | `runtime_dir` config option (it has no effect) | `WORKERMAN_RUNTIME_DIR` environment variable | 1.0 |

> When migrating `serve_files`/`root_dir` to `StaticFilesMiddleware`, note
> that the `static_files.allowed_extensions` allowlist no longer applies —
> the middleware reads its allowlist from the `$allowedExtensions` constructor
> argument instead.

---

## Upgrading to 0.44

### A root start refuses a cache that another user can change

When `root` starts the server, only `root` may be able to change the cache directory, the container files in it and each directory above it.
With debug off, the server now stops with an error if this is not so. With debug on, it writes a `[WARN]` line.

This concerns you when `root` starts the server and, for example, `var/` belongs to `www-data`. It does not matter if you set `user`.

Stop the running server before the upgrade. Then do one of these:

- Start the server as the user that owns the files.
- Make `root` the owner of the project and of all files in the cache (`chown -R`), and warm up the cache as `root`. Give the `user` only `var/log` and `var/run`.
- If you trust each user that can change the directory, set `WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE=1`.

See [docs/security.md](docs/security.md#root-start-and-the-cache).

---

## Upgrading to 0.42

### A missing static files root no longer cancels a reload

A reload with a missing static files root now replaces the workers.
Before, the old workers kept running.

The new workers send a static file request to your application until the directory is back.
Your application then gives the 404 answer.
The log file has the line `The root directory "..." of the static files middleware does not exist`.

A missing directory still stops `start` and `restart`.

If a deploy removes the directory for a short time, you get the new code at once.
The static files return when the directory is back.

`MasterWorker::configureStaticRoots()` was removed. The master does not use the roots any more.

A static files root that is a symbolic link to `/` now stops `start`.

The server now creates a lazy middleware of the `middlewares` list at start and in each worker.
An error in its constructor now stops the start, not the first request.

---

## Upgrading to 0.40

### Worker names of supervised processes

A supervised process had the worker name `[Process]`.
Now the name is `[Process] <name>`. `<name>` is the `name` of `#[AsProcess]`, or the service ID.

The name is in `status`, in `status --format=json` (`workers[].name` and `exits[].name`), in the process title and in the Workerman log.
If a script compares the name with `[Process]`, make it compare the start of the name.
The log line `[Process] "<name>" started` did not change.

---

## Upgrading to 0.39

### Front controller commands exit with code 1 when no server runs

`php public/index.php stop`, `reload`, `status` and `connections` printed `not run` and exited with code 0.
They now exit with code 1, as `bin/console workerman:server` does.
This is the same for the PHAR and BIN files when they run through the front controller.

A script that stops a server that can be down must accept the code, for example:

```bash
php public/index.php stop || true
```

### The PHAR build leaves out nested `.env` and `.git`

Before, the build left out `.env*` and `.git/` only at the project root.
Now it also leaves out, at each depth, `.env`, each name that starts with `.env.`, and `.git` (directory or file).

If your application reads such a file from the archive, for example `config/.env.dist`, give the file another name.
The `exclude_patterns` option cannot put a file back.

### `Connection: close` of the application closes the connection

Before, the server sent this header of the response but kept the connection open. A `StreamedResponse` lost the header.
Now the server sends the whole response, then it closes the connection.
If your code sets `Connection: close` but the connection must stay open, remove the header.

### Static files have no `Accept-Ranges` header

The static files middleware sent `Accept-Ranges: bytes`, but it answered a `Range` request with `200` and the whole file.
It now sends no `Accept-Ranges` header. The answer to a `Range` request does not change.

### A root start without a route cache stops

This applies when `root` starts the server with a `user`.
Before, the server started with a cold cache, and each request got status 500.
The reason: the start as `root` does not make the route cache, and the `user` cannot add it later.
Now `start` and `restart` stop with an error that names the cache directory.
With debug on, they also stop when the route cache is out of date and the `user` cannot write it.
A `restart` does not stop the running server.

Warm up the full cache as `root` before the start:

```bash
APP_ENV=prod php bin/console cache:warmup
```

The check needs a configuration cache of this version, so warm up the cache again after the update.

### Workerman 5.2.3 or newer is required

The bundle now requires `workerman/workerman: ^5.2.3`. The bundle calls `Worker::signalHandler()`. Workerman 5.2.0 to 5.2.2 declare this method `protected`, so a worker that waits for a restart, or a Messenger consumer that gets a signal, ends with an `Error`.

**Migration:** run `composer update workerman/workerman`.

---

## Upgrading to 0.38

### A scheduler or a process that cannot boot waits before the next start

Before, the scheduler started again about one time each second when the kernel could not boot.
A supervised process did the same with `restart.delay: 0`.
Now the first wait is 1 second, and it doubles up to `restart.max_delay`.
A reload ends the wait.

A server with no HTTP server, no Messenger consumer and no restart delay does not create the `restart/` directory at the start.
A worker then creates it. When it cannot, each wait is a fixed 5 seconds.

With `restart.delay` above `0`, the delay now applies to the scheduler too.
A scheduler that ends sooner than `restart.healthy_after` seconds after its start then waits before the next start.

The master still writes `exit with status 64000` for each failed start, but less often.
Change an alert that counts these lines in a period.
The log now also has an `[ERROR] ... cannot start` line with the reason.

A supervised process that cannot boot now throws `WorkerStartException`, not the exception of the application.
Its message names the class of that exception and hides passwords.
See [Restart delay](docs/supervisor.md#restart-delay).

### An empty static files root or `/` is refused

`start` and `restart` now stop with a non-zero exit code when the root directory is empty or `/`.
This applies to `root_dir` with `serve_files: true` and to `$rootDirectory` of a `StaticFilesMiddleware`.
The constructor throws `StaticFileMiddlewareException`.

Before, an empty root and `root_dir: '/'` served the files of the working directory, usually the project directory.
A `$rootDirectory` of `/` in a service served no file.

**Migration:** set the root to a directory with public files only, for example `%kernel.project_dir%/public`.
If you do not serve files, remove the middleware or `serve_files`.
If the root comes from an `%env()%` value, make sure that the variable is not empty.
The check before the start does not read such a value, so the new workers cannot start.

### `--include-tests` adds only the `tests/` directory

Before, `workerman:build:phar --include-tests` also packed `.env*`, `var/`, `build/`, `docs/`, `.git/`,
`.github/`, the configuration files of PHPUnit, PHP-CS-Fixer, PHPStan and Rector, and `*.phar` and `*.bin`
files of the project root.
Now these paths stay out, as without the option.

If your archive needs a file from one of these paths, move the file.
Put a `.env` file [into the runtime directory](docs/build-packaging.md#runtime-environment).
An archive that you built with this option can hold secrets. Build it again and delete the old file.

### A `pid_file` cannot end with `.status` or `.server-status`

The status file of a server is next to the PID file, with one of these suffixes.
So a `pid_file` with such a suffix can be the status file of another server, and one overwrites the other.

`start` and `restart` now stop with an error. Change `pid_file`, for example to a name that ends with `.pid`.
Stop the server before you change the value: `stop` with the new value does not find the old server.

### `runtime_dir` is deprecated

The `runtime_dir` option never had an effect. The bundle builds the paths of the cache and of the logs
before it reads the configuration.
The option is now deprecated, and 1.0 removes it. Delete it from your configuration.

To move the runtime files, set the `WORKERMAN_RUNTIME_DIR` environment variable.
Use the same value for the server and for each command.
To move only one file, set `pid_file`, `log_file` or `stdout_file`.

### A plain stop or reload finishes what already arrived

Before, a plain `stop`, `reload` or a reload strategy closed each connection at once.
A file download was cut, and a request that the worker had not read got no answer.
Now the worker finishes them, for at most `stop_timeout` (default 2 seconds).

- A plain stop or reload can now take up to `stop_timeout` when a client reads slowly.
  Set the stop time of your platform to at least `stop_timeout` plus 3 seconds.
- A request that the worker answers during a stop has `Connection: close`. A health check in it gets `503`.

See [a plain stop or reload](docs/deployment.md#a-plain-stop-or-reload).

### `WorkerStoppingEvent` comes after the last request

Before, a worker sent `WorkerStoppingEvent` and shut the kernel down when the stop started.
A request that came later booted the kernel again, and the worker did not shut that kernel down.
Now both happen after the last request of the stop, also at a graceful stop or reload.
With nothing to finish, they happen at once.

A listener that must act when the stop starts does not get this moment.
When the worker finishes requests until the limit, the listeners have about 0.5 seconds.

### The server ends its side first before it closes a connection

After each response with `Connection: close`, and after a health check, the server now ends its side of the connection.
It closes the connection when the client closes its side, at most 1 second later.
Before, unread input could reset the connection.

A client that does not close its side keeps the connection open for this second.
The connection counts for `max_connections` during this time.

### Log file permissions on a root start

This applies when `root` starts the server with a `user`.
A log directory that the server creates now belongs to the `user`, so the `user` can change and delete the log.
A log file of `root:root` gets the group of the `user` and group write access.
A log file with another group does not change.
If `start` writes a `[WARN]` line about the log, give the `user` write access to it.

### `status` waits for each process

`workerman:server status` now waits until each process gave its data, at most `status_timeout`.
With a busy process it takes the full time and prints a `[busy]` line.
If a script or a health check has a shorter timeout, use a longer one.

### The front controller refuses `restart -d --zero-downtime`

Before, `php public/index.php restart -d --zero-downtime` did a normal restart of a running server, with downtime.
Now it prints one line on STDERR, exits with code 1 and does not change the server.
Run `bin/console workerman:server restart -d --zero-downtime`, or remove the option.

### A command of another user says that the permission is missing

When a user cannot signal the master process, each server command now exits with code 1.
It prints `Permission denied` on STDERR or in the console error output.
Before, `bin/console` said that the master process was not alive.
Through `public/index.php`, `stop`, `reload`, `status` and `connections` could exit with code 0.
`ServerManager` methods, `isRunning()` also, now throw `ServerPermissionException` in this case.

### A refused start through `public/index.php` gives one line and exit code 1

Before, a refused check of `start`, `restart` or a server command threw an exception.
`public/index.php` then printed a trace and exited with code 255.
Now it prints the message on one line on STDERR and exits with code 1.
Change a script that expects code 255.

`ServerManager::restart()` keeps its exception types.
It now throws them before it stops the old server, with `The running server was not stopped.` at the end of the message.
A stream path in `log_file` now gives `UnusableRuntimePathException`, which is a `\RuntimeException`.

### A certificate that OpenSSL refuses stops the start

`start` and `restart` now give `local_cert`, `local_pk`, the passphrase and `ciphers` to OpenSSL before the server starts.
When OpenSSL refuses them, the command stops with a non-zero exit code.
`restart` then keeps the old server.

Before, the server started, but each TLS handshake failed.
An example is an RSA key with 1024 bits at security level 2.

**Migration:** use a certificate that your OpenSSL accepts.
To keep the old certificate, lower the security level, for example `ciphers: 'DEFAULT@SECLEVEL=0'`.
This makes TLS weaker.

### A `StreamedResponse` does not send discarded output

Before, the client also got output that your callback discarded with `ob_clean()`, `ob_end_clean()` or `ob_get_clean()`.
Now it gets only the output that you keep.

When the callback throws, the client no longer gets the part of the body that was still in the buffer.
The body is broken in both cases.

The warning `The stream callback threw after the response was cut.` no longer has the exception object in `context.exception`.
It has `exception_class`, `exception_message`, `file` and `line`.

**Migration:** to send output, do not discard it. Use `ob_flush()` before you clean a buffer.

### With `reuse_port`, the workers of a server reload in turns

This applies to a server with `reuse_port: true` and more than one worker.
The `max_requests`, `ttl` and `idle_ttl` strategies now reload one worker at a time.

- A worker can reload later than before. It waits at most 30 seconds for each worker before it.
- It serves requests during the wait. No request limit ends the wait, so it can serve many more than `max_requests.requests` requests.
- Its memory can grow during the wait. The `memory` strategy does not wait.

See [One worker at a time with reuse_port](docs/reload-strategies.md#one-worker-at-a-time-with-reuse_port).

### `start` and `restart` replace the console process with debug off too

Before, with debug off, the console process became the main process.
A reload then kept the old code of each class that the console command had loaded.
Now `bin/console workerman:server start` and `restart` replace the console process with a new PHP process, as in debug mode.
The process ID does not change. A PHAR or binary file does not change.

- Your console script runs two times. Check code that must run only one time.
- The server releases the `flock()` locks of the first run. Do not take another kind of lock in the script.
- The first process does not run its shutdown functions or its destructors.
- The server writes a `[WARN]` line to `log_file` at each start when it cannot replace the process. A reload can then keep old code. This happens when:
  - your console script does not use `vendor/autoload_runtime.php` of `symfony/runtime`,
  - `pcntl_exec()` is disabled,
  - another command starts `workerman:server`.

`restart --zero-downtime` still starts the new server from the console process.
See [The server process after a start with `bin/console`](docs/development.md#the-server-process-after-a-start-with-binconsole).

### An invalid listen host or port stops the start

`start` and `restart` now stop with an error when `servers[].listen` has a wrong host or port:
a port that is not a number, a port over 65535, no port, an empty host, `*` as the host, or an
IPv6 address without brackets. Before, a text port such as `http://127.0.0.1:abc` bound a random
port with no error, and the other values failed only when the server bound the socket.
The error names the server and shows a correct example, and `restart` keeps the old server running.

Fix the address in the config, for example `http://127.0.0.1:8080` or `http://[::1]:9000`.
Port `0` (a free port), a trailing `/` and an IPv6 zone such as `http://[::1%lo0]:8080` work as
before, and `http+unix://` addresses do not change. With `http://0.0.0.0:%env(PORT)%`, an empty
`PORT` now gives this error instead of a bind failure.

### A file of an X-Sendfile hand-off is not deleted

This applies only when a proxy in front of the server sends the files and your application calls `BinaryFileResponse::trustXSendfileTypeHeader()`.
Before, the server deleted a file with `deleteFileAfterSend()` before the proxy could read it.
Now the file stays. The documentation of Symfony describes the same behaviour.

**Migration:** delete these files yourself, for example with a scheduled task.
The `x_sendfile` option does not change. There, the server sends the file itself and then deletes it.

---

## Upgrading to 0.37

The changes about `.env` files and the cache of a build apply to a PHAR or BIN file only. Build the file again to get them.

### With `ext-grpc`, each worker ends with `SIGKILL`

This change applies only when the `grpc` extension is loaded.
Before, a worker ended with `exit()`, and `grpc` could then hang or crash the process.
Now the worker runs its `onWorkerStop` listeners, sends its open responses and runs its shutdown functions.
Then it sends `SIGKILL` to itself.

- Object destructors do not run in a worker. Move necessary work to a shutdown function or an `onWorkerStop` listener.
- The master writes `exit with status 9` to the Workerman log for each worker that ends, also after a normal reload.
  Change an alert that reads these lines.

See [troubleshooting.md](docs/troubleshooting.md#grpc-extension-and-fork-safety).

### A start that fails gives an exit code

Before, `start` and `restart` exited with code 0 when the server could not listen.
Now they exit with a code other than 0, also through `public/index.php`.
`start` through `public/index.php` when the server already runs now exits with code 1.

With `-d`, the command now waits until the master has started the workers, at most 30 seconds.

Check the scripts that run `start` or `restart`.
A supervisor with `Restart=on-failure` or `on-failure` now starts the server again after a failed start.
See [A start that fails](docs/commands.md#a-start-that-fails).

### Start checks the middlewares

`start` and `restart` create each service of the `middlewares` lists one time, before the workers start.
A constructor that throws stops the command. Before, the workers started again and again.

A service that does not implement `MiddlewareInterface` now fails the build of the container.
See [The check of the middlewares](docs/middlewares.md#the-check-of-the-middlewares).

A middleware that connects to a service in its constructor now stops `start` when that service is down.
Connect at the first request, or let the supervisor start the server again, for example with `Restart=on-failure` and `RestartSec=` in systemd, or `restart: on-failure` in Docker.
See [A dependency that starts later](docs/deployment.md#a-dependency-that-starts-later).

A worker that cannot boot now throws `WorkerStartException`. Its message hides passwords.
`restart --zero-downtime` through `public/index.php` now needs `-d` and a running server.

### In debug mode, `start` and `restart` replace the console process

Before, the console process became the main process, and a reload could keep old code.
Now `bin/console workerman:server start` and `restart` replace it with a new PHP process when debug is on.
The process ID does not change. There is no change with debug off.

- Your console script runs two times. Check code that must run only one time.
- The server releases the `flock()` locks of the first run. They stay free until the script takes them again. Do not take another kind of lock in the script.
- The first process does not run its shutdown functions or its destructors.

See [The server process after a start with `bin/console`](docs/development.md#the-server-process-after-a-start-with-binconsole).

### `.env` files next to a PHAR or BIN file are read

Before, the file ignored a `.env` file in its runtime directory.
Now it reads `.env`, `.env.local`, `.env.<APP_ENV>` and `.env.<APP_ENV>.local` there. Real environment variables win.

Before you replace the file, look for these files in the runtime directory.
Remove the values that you do not want. See [build-packaging.md](docs/build-packaging.md#environment-variables).

The command stops when other users can change one of these files.
For a command that `root` runs, `root` must own the files and each directory above them.
See [who can own the files](docs/build-packaging.md#who-can-own-the-files).

### A PHAR or BIN file does not read `.env` files again on a reload

Before, a worker of a PHAR or BIN file in debug mode read the `.env` files again on a reload.
Now it keeps the values from the start, also in debug mode.
Restart the server after you change a `.env` file.

### Each build of a PHAR or BIN file has its own cache

The default cache moved from `var/cache/<environment>` to `var/cache/build-<id>/<environment>`.
You can delete the old directory when the old server does not run.

A new build starts with an empty cache. This includes a cache pool of your application that stores files in the cache directory.
A tool that uses the path `var/cache/<environment>` needs the new path.

### `WORKERMAN_RUNTIME_DIR` applies to each command

This change applies only when you set `WORKERMAN_RUNTIME_DIR` without a PHAR or BIN file.
Before, `start` wrote the PID file into that directory, but `status` and `stop` looked in the project directory.
Now all commands use the runtime directory.

Set the same value for the server and for each command, also during the upgrade.
A command with a value that the server does not have does not find the server.

### The config cache is in the cache directory of the kernel

This change does not apply to a PHAR or BIN file.
Before, `start` read the config cache from `<runtime dir>/var/cache/<environment>`.
Now it reads it from `getCacheDir()` of your kernel, where the warm-up writes it.
`APP_CACHE_DIR` stays the first choice.
You see a difference only when your kernel overrides `getCacheDir()`, or when you set `WORKERMAN_RUNTIME_DIR`.
You can delete an old `<runtime dir>/var/cache/<environment>/workerman` directory.

### In debug mode, each start boots the kernel to build the config cache

In debug mode, `start` and `restart` now build the config cache again each time, so they take longer.
The user who starts the server must be able to write the cache directory.
A kernel that cannot boot stops the start with an error.
Before, the server could start with the old configuration.

### Output of an HTTP worker goes to the log

Before, text from `echo`, `var_dump()` or a PHP warning on the screen went to the terminal, or to `stdout_file` in daemon mode.
Now an HTTP worker catches this text.

- The worker writes one `[WARN]` line for each request with text to `log_file`, with at most 2000 bytes of the text.
- In the foreground, this line also goes to the terminal.
- In debug mode in the foreground, the terminal gets the text as it is, and `log_file` does not get it.
- The workers keep two output buffers open, so `ob_get_level()` is 2 higher than before.

**Migration:** if a tool reads this text from `stdout_file`, write it to `php://stderr` or use a logger.
See [http-server.md](docs/http-server.md#output-of-the-application) ([#1331](https://github.com/crazy-goat/workerman-bundle/issues/1331)).

### `exclude_patterns` that fail now stop the build

`workerman:build:phar` now stops with an error that names the pattern and the path when PCRE cannot finish a match. Before, the build continued and put the file into the PHAR.

The check for nested quantifiers now also refuses a pattern such as `(?<=x)(a+)+`.

**Migration:** rewrite the pattern. See [build-packaging.md](docs/build-packaging.md#exclude_patterns-regex-defence-issue-334) ([#1110](https://github.com/crazy-goat/workerman-bundle/issues/1110)).

### A graceful stop or reload closes idle connections

Before, `stop -g`, `restart -g`, `reload -g` and a stop with `graceful_sigterm` waited for idle keep-alive connections.
A connection stayed open until `keepalive_timeout`, or the master killed the worker.
Now the server closes an idle keep-alive connection within 0.1 seconds.
It closes a new connection that sends no data 1 second after the stop starts.
A request that arrives after the close gets no answer, not a `503`.
A TLS connection gets this second after its handshake ends.
A response that the worker makes while it stops has `Connection: close`.
A health check on an open connection can find it closed, and not get a `503`.
See [connections at a graceful stop or reload](docs/deployment.md#connections-at-a-graceful-stop-or-reload).

### A reload with `reuse_port` answers the queued connections

On Linux, a worker with `reuse_port: true` now answers the connections in its queue before a reload ends it.
At a plain reload, such a worker ends later than before. The master kills it after `stop_timeout`, as before.

### Status file of a `pid_file` without the `.pid` suffix

Before, the status file of such a `pid_file` was the PID file itself, so `status` removed the PID file.
Now the status file is `<pid_file>.server-status`, and the connections file is `<pid_file>.server-status.connection`.
A `pid_file` that ends with `.pid` keeps its paths.
Stop the server before the upgrade and start it after the upgrade.

If you ran `status` on the old release, `stop` can say that the server is not running.
The server still runs, because the PID file is gone or does not hold the PID.
To stop it, find the master and send it `SIGINT`:

```bash
ps -ef | grep 'WorkerMan: master process'
kill -INT <pid>
```

Then start the server again.

### Scheduled tasks under a directory that only `root` can change

This applies when `root` starts the server with a `user`, and the `user` cannot write to the directory of `pid_file`.
The task files are now in `workerman.scheduler` in that directory.

Do a full `stop` and then `start` when you move `pid_file` to such a directory, or when you change the rights of its directory.
Do not use `restart -d --zero-downtime` for this change. Otherwise, a task can run on the old and the new server.

---

## Upgrading to 0.35

### File permissions of the files of the server

The server no longer makes the PID, status, log and stdout files world-writable.
A tool that writes to one of them as a different user now needs its own permission.

A file from an earlier start can keep `root` as its owner.
The server removes the write permission of other users, and it copies the file when the account that writes cannot open it.
To get new files, stop the server and delete the old ones.

When `root` starts the server and it cannot use the PID, log or stdout file, `start` and `restart` now stop with an error.
The message names the file. See [security.md](docs/security.md#root-start-and-runtime-files).

### New ETag values for static files

The `ETag` of a static file now uses a hash of the file path that is keyed with `kernel.secret`.
Each value changes once after the upgrade. A client that sends an old value downloads the file again.

Do these checks:

1. Set `APP_SECRET` (`framework.secret`) to a long random value in production.
   The Symfony recipes for 7.2 and later leave `APP_SECRET` empty in `.env` and set it only for development.
   With an empty secret, the hash has no key, so a client can test a guess of the path.
2. Give all servers that serve the same files the same secret.
3. After you change the secret, expect new `ETag` values.

### The client address has no brackets

Before, `REMOTE_ADDR` of an IPv6 client was `[2001:db8::1]`.
An IPv4 client of a `[::]` listener was `[::ffff:192.0.2.1]`.
Now the values are `2001:db8::1` and `192.0.2.1`.
`$request->connection->getRemoteIp()` returns the same values.
`getRemoteAddress()` of the connection returns `address:port` without brackets, as with `proxy_protocol`.
A `proxy_protocol` header with an IPv4-mapped address also gives the plain IPv4 address.

Check that each `trusted_proxies` entry covers only the proxies that you use.
IPv6 and IPv4-mapped peers now match the same entries, so a broad range can match more clients than before.

Check your application in these cases:

- It removes the brackets itself. The code can stay.
- A list or a log rule contains the old form, with brackets or with `::ffff:`. Write the plain address instead.
- `trusted_proxies` contains an IPv6 proxy, `127.0.0.1` behind a `[::]` listener, or `REMOTE_ADDR`.
  Before, Symfony did not trust such a peer. Now it does, and it reads the `X-Forwarded-*` headers of that peer.

### Runtime files in a directory that another user can change

This applies only when `root` starts the server.
It applies to the PID, fingerprint, stdout, log and status files.
When a user other than `root` can change the directory of one of these files, the server now writes it with the rights of that user.
Before, it wrote the file with the rights of `root`.

The usual layout, with `var/` owned by the `user` from the config, needs no change.
On the first start:

- The files get the owner of the account that writes them.
- The server replaces a file that `root` made before, and that the account cannot write, with a copy.
- A `var/run` or `var/log` directory that `root` owns inside a `var/` of the `user` gets that user as its owner.

Check your deployment in these cases:

- A runtime file is a symlink to a file that only `root` can write, and the `user` can change the directory.
  The server removes the symlink, or stops with an error when `root` owns the symlink.
- A parent of the directory has no `x` permission for the account. The server cannot write the file.
- A symlink of another user leads to a directory that only `root` can change. Run `chown -h root:root` on the symlink.

See [security.md](docs/security.md#root-start-and-runtime-files).

### Doctrine transactions end with the request

This applies to applications with `doctrine/doctrine-bundle`.
The bundle now rolls back a transaction that an HTTP request left open, and writes a warning to the log.
Before, the transaction stayed open for the next request of the same worker.

An open connection also gets one short query before a request, at most every 30 seconds.

To get the old behavior, turn the integration off:

```yaml
workerman:
    integrations:
        doctrine: false
```

See [docs/configuration.md#doctrine](docs/configuration.md#doctrine).

---

## Upgrading to 0.34

### An unusable user or group stops the start

This applies when root starts the server.
`start` and `restart` now stop with an error if the system does not know the name in `user` or `group`,
or if the process cannot switch to the account (for example a container without `CAP_SETUID` or
`CAP_SETGID`). Before, Workerman wrote a warning and the workers ran as root. `restart` keeps the old
server running.

A numeric ID in `user` or `group` does not work, and it did not work before. Use the name. If the account
does not exist, create it. If the workers must run as root, remove `user` and `group` or set
`user: root`.

A worker that cannot switch after the start, for example at a `reload` after the account was removed, stops
the whole server and writes an `[ERROR]` line to the log.

A start as a user other than root does not change.

A `group` without a `user` works as before if the process has `CAP_SETGID`: root workers get that group.
Without this capability, the start now stops.

### The restart delay needs a state directory that is safe to use

This applies when the restart delay is on. When the workers cannot use `restart/` next to the PID file,
the server runs without the delay, and `start` and `restart` write a `[WARN]` line to the log.
For example, this happens when root runs the workers and `restart/` belongs to another user. Remove the
directory, and the next start creates it again. See [supervisor.md](docs/supervisor.md#restart-delay).

With `user` or `group` set, the bundle no longer removes permissions from the PID directory. It only adds
the search permission.

### New warning for a Unix socket directory

When root starts the server, it can write a `[WARN]` line about the directory of a Unix socket. You do
not need to do anything: the server starts and works as before. See
[security.md](docs/security.md#unix-socket-directory) to remove the warning.

### HTTP workers run in web mode

The HTTP workers now have `APP_RUNTIME_MODE=web=1&worker=1`. Before, Symfony saw them as CLI processes.
So `kernel.runtime_mode.web` and `kernel.runtime_mode.worker` are true there, and `kernel.runtime_mode.cli`
is false. Symfony then uses its web error pages, and in debug mode its default logger keeps the log
records of the request for the profiler.

After a `bin/console` start, each HTTP worker builds its own service container. It does not use the
services of the main process.

To keep the old mode, set `APP_RUNTIME_MODE=web=0`. Tasks, supervised processes and console commands do
not change.

### A missing static files root stops the start

`start` and `restart` now stop with a non-zero exit code in these cases:

- A server has `serve_files: true`, and its `root_dir` does not exist.
- A `StaticFilesMiddleware` gets its root from `_defaults.bind` or from a parent definition, and the directory does not exist.

Before, `start` continued, and the workers of that server restarted again and again. Other servers in the same configuration continued to work.

Before you upgrade, create each directory, or remove the server or the middleware that uses it ([#977](https://github.com/crazy-goat/workerman-bundle/issues/977)).

### `file_monitor` watches the `.env` files

The default `source_dir` of `file_monitor` now also has `.env`, `.env.local`, `.env.local.php`, `.env.<environment>` and `.env.<environment>.local` ([#1011](https://github.com/crazy-goat/workerman-bundle/issues/1011)). A change in one of these files reloads all workers. In debug mode, each worker now reads the `.env` files again when it starts.

An entry of `source_dir` that is a single file was ignored before. Now the server watches it. An absent entry now writes a warning to the log, except for a `.env` file.

**Migration:** none is necessary. If you set `source_dir` yourself, your list stays. Add the `.env` files to it if you want to watch them. See [reload strategies](docs/reload-strategies.md#changes-in-env-files).

### `max_requests` values are validated

`reload_strategy.max_requests.requests` must be at least 1. `dispersion` must be from 0 to 100 ([#1123](https://github.com/crazy-goat/workerman-bundle/issues/1123)). Other values now fail with a configuration error at boot. `MaxJobsRebootStrategy` throws `\InvalidArgumentException` for the same values.

**Migration:** change `requests` and `dispersion` to values in these ranges.

### `Runner` throws `CacheWarmupException` if the cache re-warm fails

`Runner::run()` now throws `CacheWarmupException` if the cache re-warm fails after an environment change ([#1040](https://github.com/crazy-goat/workerman-bundle/issues/1040)). It keeps the original failure as the previous exception. Catch `WorkermanExceptionInterface` to handle this failure with other bundle exceptions. An existing `\RuntimeException` catch still works.

---

## Upgrading to 0.33

### Workerman 5.2 or newer is required

The bundle now requires `workerman/workerman: ^5.2` instead of `^5.0`.
Workerman 5.1.4 added the 10 MB `workerman.log` cut-off
(`Worker::$logFileMaxSize`) that the logging and deployment docs describe, and
CI tests the 5.2 line. A Workerman 5.0.x install therefore behaved differently
from what the docs promised, and no test covered it.

**Migration:** run `composer update workerman/workerman` and make sure the
installed version is 5.2 or newer. If you pinned Workerman below 5.2 in your
own `composer.json`, raise the constraint. There is no code change on your
side; the bundle only calls APIs that exist in 5.2.

---

## Upgrading to 0.32

### WebSocket listeners are rejected

The bundle accepted `ws://` and `wss://` in `servers[].listen`, mapped them to the
Workerman `websocket://` protocol, but had no WebSocket handler. The handshake
succeeded and the first WebSocket message then closed the connection with a
`TypeError`. Real WebSocket support is tracked in
[#909](https://github.com/crazy-goat/workerman-bundle/issues/909).

Configuration with a WebSocket listen address now fails at startup with
`WebSocket listeners (ws://, wss://) are not supported yet in "<listen>". Use http:// or https://.`
instead of starting a server that cannot serve a single message.

**Migration:** use `http://` or `https://` for HTTP servers. There is no
drop-in replacement for a WebSocket endpoint until WebSocket support lands.
If your own code references `ListenScheme::Ws` or `ListenScheme::Wss`, remove
those references — the enum now has only `Http` and `Https`.

### Scheduler jitter and integer schedule are validated

A negative `jitter` and an integer `schedule` (or a digits-only string)
outside `1`–`31536000` seconds now fail at container build.
Before, a negative jitter was silently ignored and a too big integer
saturated to `PHP_INT_MAX`, so the task never ran.

**Migration:** set `jitter` to `0` or more, or use an integer interval from
`1` to `31536000`. For a longer plan use a cron expression, an ISO 8601
duration or a relative date, which are not capped.

### log_file rejects stream paths

`log_file` must be a file path that Workerman can append to and stat.
`/dev/stdout`, `/dev/stderr`, `/dev/fd/1`, `/dev/fd/2`, `/dev/tty`,
`/proc/self/fd/N` and `php://...` now fail at container build.
Before, `/dev/stderr` emitted a warning on every log line and `php://stderr`
wrote the lines but warned about `filesize()`.

**Migration:** remove `log_file` to use the default `var/log/workerman.log`,
or point it at a regular file. To send logs to stdout, run the server in the
foreground.

### Scheduler task children no longer run PHP shutdown

To keep the scheduler's SIGCHLD, stop and reload handling alive on the
`ext-event` loop, a task child now ends through a
`php -n -r 'exit(<code>);'` hand-off instead of `exit()` in the fork
([#1023](https://github.com/crazy-goat/workerman-bundle/issues/1023)).
Destructors and `register_shutdown_function()` callbacks registered in a task
child do not run. Put cleanup in the task method itself (for example in a
`try`/`finally`) instead of a destructor or shutdown function. A task that
calls `exit()` itself is reported as a successful run regardless of the exit
code; throw an exception instead if the scheduler should log a failure.

### response_chunk_size must be at least 1

`response_chunk_size` now defaults to 8192 bytes, the effective minimum that
the streamed response strategy already enforced. Values from 1 to 8191 are
still raised to 8192. A value of `0` or a negative value now fails at
container build; before, it was accepted and silently became 8192.

**Migration:** remove the key to use the default, or set a value of at least 1.

---

## Upgrading to 0.28

### `RebootStrategyInterface::needsPeakMemory()` removed

`RebootStrategyInterface::needsPeakMemory()` and the `memory_reset_peak_usage()` gating in `HttpRequestHandler` have been removed ([#562](https://github.com/crazy-goat/workerman-bundle/issues/562)). No shipped strategy ever returned `true` — the mechanism was dead code since its introduction in 0.17.0 ([#317](https://github.com/crazy-goat/workerman-bundle/issues/317)) — and `MemoryRebootStrategy` correctly stays on `memory_get_usage()` (emalloc), whose post-`gc_collect_cycles()` reading benefits from the GC optimization. Peak-based reloads would not benefit from that GC path (peak does not drop after collection).

**Migration:** if you implement `RebootStrategyInterface` in your own code, remove the `needsPeakMemory(): bool` method:

```php
// Before
final class MyStrategy implements RebootStrategyInterface
{
    public function shouldReboot(): bool { return false; }
    public function needsPeakMemory(): bool { return false; }
}

// After
final class MyStrategy implements RebootStrategyInterface
{
    public function shouldReboot(): bool { return false; }
}
```

If your custom strategy tracked `memory_get_peak_usage()` and relied on `HttpRequestHandler` to call `memory_reset_peak_usage()` before each request, call it yourself at the start of `shouldReboot()` (or in a middleware that runs before the reboot check):

```php
public function shouldReboot(): bool
{
    $peak = memory_get_peak_usage();
    memory_reset_peak_usage();
    return $peak > $this->limit;
}
```

### `Runner` now throws `InvalidCacheDirectoryException` for uncreatable runtime directories

`Runner::applyWorkermanConfig()` previously threw a generic `\RuntimeException` when `mkdir()` failed for a PID, log, or stdout directory. It now throws `InvalidCacheDirectoryException` ([#593](https://github.com/crazy-goat/workerman-bundle/issues/593)). The new type extends `KernelException` → `WorkermanException` → `\RuntimeException`, so callers catching `\RuntimeException` are unaffected; callers catching `WorkermanExceptionInterface` now cover this path too.

### `Runner` now throws `InvalidCacheWarmupTimeoutException` for a non-positive cache warmup timeout

`Runner::__construct()` previously threw a bare `\InvalidArgumentException` when `cacheWarmupTimeout` was less than 1. It now throws `InvalidCacheWarmupTimeoutException` ([#815](https://github.com/crazy-goat/workerman-bundle/issues/815)). The new type extends `ValidationException` → `\InvalidArgumentException`, so callers catching `\InvalidArgumentException` are unaffected; callers catching `WorkermanExceptionInterface` now cover this path too.

### `Runner::warmUpCache()` now throws `CacheWarmupException` instead of bare `\RuntimeException`

`Runner::warmUpCache()` previously threw a bare `\RuntimeException` on all seven failure paths (fork failure, waitpid failure, timeout, unexpected status, SIGTERM failure, unexpected signal, non-zero exit). It now throws `CacheWarmupException` ([#816](https://github.com/crazy-goat/workerman-bundle/issues/816)). The new type extends `KernelException` → `WorkermanException` → `\RuntimeException`, so callers catching `\RuntimeException` are unaffected; callers catching `WorkermanExceptionInterface` now cover these paths too.

### `Runner::checkStaticRoots()` now throws `InvalidStaticRootException` instead of bare `\RuntimeException`

`Runner::checkStaticRoots()` previously threw a bare `\RuntimeException` when a configured static files root directory did not exist. It now throws `InvalidStaticRootException` ([#1041](https://github.com/crazy-goat/workerman-bundle/issues/1041)). The new type extends `KernelException` → `WorkermanException` → `\RuntimeException`, so callers catching `\RuntimeException` are unaffected; callers catching `WorkermanExceptionInterface` now cover this path too.

---

## Upgrading to 0.25

### Master identification now fails closed — stop before upgrading

Since 0.25.0 the bundle verifies the identity of the Workerman master
process before sending `stop` / `reload` / `status` signals: a PID that
cannot be verified is refused instead of being signalled (issue #584,
[hardening details](docs/security.md#master-process-fingerprint-pid-file-hardening)).
Verification needs the `.fingerprint` sidecar that the new version writes
next to the pid file on every start. Servers started by older versions
have no such sidecar, and the fallback that replaces it is strictly
limited:

- On **Linux** the fallback matches the exact process title Workerman
  assigns to its master (`WorkerMan: master process ...`). It usually
  works, but fails closed when `/proc/$pid/cmdline` is unreadable
  (hidepid, master owned by another user) or on PHP >= 8.5 builds whose
  `cli_set_process_title()` does not rewrite the argv visible there.
- On **non-Linux hosts (macOS, BSD)** there is no command-line fallback
  at all: without a fingerprint file, `stop`, `reload` and `status`
  report `Cannot verify master process <pid>` (or `Workerman is not running`
  when no pid file exists), even while the server is up.

Consequence: upgrading the bundle while a server started by an older
version is still running can silently turn the control commands into
no-ops.

**Recommended upgrade path**

1. Stop the server **before** deploying the new code (with the old code
   the old identification still works).
2. Deploy and start the new version — the fingerprint sidecar is written
   automatically (foreground and daemon mode), and control commands work
   from then on.

**If you already upgraded with a running master** and the commands report
`Cannot verify master process <pid>` (the PID is alive but its identity
cannot be confirmed): recover by terminating the old master by
hand. Read the PID from the pid file, verify with
`ps -p <pid> -o pid,comm,args` that it is the process you started, and
`kill` it (never use a bare `pkill -f WorkerMan` — it would kill
unrelated Workerman applications on the host). Remove any leftover pid
file, then start the new version once. A single start restores the
control plane. If the commands report `Workerman is not running` instead,
the master is not alive — just remove the stale pid file and start.

### `start -d` returns before the master has written its pid file

`start -d` returns as soon as the double fork completes, but the pid file
— and with it the fingerprint sidecar — is written by the master process
itself a moment later (`MasterWorker::saveMasterPid()`, issue #584). A
`status`, `stop` or `reload` in that short window reports
`Workerman is not running` (no pid file yet) or
`Cannot verify master process <pid>` (pid file written but no fingerprint
sidecar yet); wait for the pid file (and its
`.fingerprint` sidecar) to appear, then retry.

### Config cache and runtime user

The other upgrade-relevant 0.25.0 change: the configuration cache file
must be owned by the process that loads it (a cache warmed up by a
different user is refused at boot). See
[Config cache and runtime user](README.md#config-cache-and-runtime-user).

---

## Upgrading to 0.24

No mandatory configuration change for **0.24.0**. Notable hardening in that
release (fingerprint sidecar for master-process identification — #327,
ReDoS guard on `exclude_patterns` — #334, middleware header-re-injection
note — #344) requires no migration.

### `RequestConverter` now throws `MalformedRequestException` (0.24.1)

`RequestConverter` throws `MalformedRequestException` (extends
`\InvalidArgumentException`, implements `ClientInputExceptionInterface`)
instead of bare `\InvalidArgumentException` for malformed client input
(control bytes in headers, invalid URI/method). A top-level
`\InvalidArgumentException` catch still catches it, but a catch that
distinguishes client errors from server faults should be narrowed:

**Before:**

```php
try {
    $request = $converter->toSymfonyRequest($workermanRequest);
} catch (\InvalidArgumentException $e) {
    // treated every InvalidArgumentException as a client error (400)
}
```

**After:**

```php
use CrazyGoat\WorkermanBundle\Exception\MalformedRequestException;

try {
    $request = $converter->toSymfonyRequest($workermanRequest);
} catch (MalformedRequestException $e) {
    // client error — return 400
} catch (\InvalidArgumentException $e) {
    // server-side misuse — return 500
}
```

`HttpRequestHandler` now maps `MalformedRequestException` (and
`FileUploadValidationException`) to **400** and wraps the whole lifecycle
in a try/catch that converts any other `Throwable` to **500** instead of
killing the worker — see #577.

---

## Upgrading to 0.23

### Config cache now refuses world-writable locations and is created with `0600`

`ConfigLoader::loadFromCache()` refuses a cache file whose containing
directory or file is world-writable, and `warmUp()` creates the file
under `umask(0077)` so it is always `0600` regardless of the surrounding
umask (#323). Deployments that warm the cache under a permissive umask
(e.g. `0000`) or on a world-writable directory now fail at boot.

**Migration:** ensure the cache directory is not world-writable and
warm the cache with a restrictive umask. Documented in
[docs/security.md#config-cache-file-protection](docs/security.md#config-cache-file-protection).

### `Request::withHeader()` deprecated

`Request::withHeader()` is deprecated in favour of `Request::setHeader()`.
`withHeader()` now emits a runtime deprecation, mutates in place (despite
the PSR-7-like name), and will be removed in 1.0 (#364).

```php
// Before
$request->withHeader('X-Custom', 'value');
// After
$request->setHeader('X-Custom', 'value');
```

---

## Upgrading to 0.22

### `StaticFilesMiddleware::$followSymlinks` now defaults to `false`

Following symlinks under the static root is now opt-in (service
argument `$followSymlinks: false` by default, #292). Deployments that
serve files through symlinks (e.g. `public/assets → shared/assets`) now
get **404** for those paths.

**Migration:** set the service argument explicitly if you rely on
symlinks:

```yaml
services:
    CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware:
        public: true
        arguments:
            $followSymlinks: true
```

There is no YAML equivalent: the deprecated
`workerman.servers[].static_files` node only exposes
`allowed_extensions`; `follow_symlinks` is a `StaticFilesMiddleware`
constructor argument.

`ServerWorker` also validates that `local_cert`/`local_pk` are regular
files, not symlinks (#286), and `connection_timeout`/`keepalive_timeout`/
`body_size_cap` were added for slowloris protection (#279) — no migration
required for those.

---

## Upgrading to 0.21

### Runtime directory now created with `0700`

Runtime subdirectories (`var/run/`, status files) are created with
`0700` instead of inheriting the process umask (#270, #274). On
multi-user hosts other users can no longer read PID/status files — if
you relied on group-readable runtime files, adjust your deployment to
read them as the runtime user.

No other mandatory migration. PHAR stub validation now rejects invalid
`kernel_class` and alias characters that could alter generated code
(#259, #263).

---

## Upgrading to 0.20

No mandatory migration.

Notable changes that require no config update:

- `StaticFilesMiddleware` gains extension denylist/allowlist filtering
  (#235), `If-Modified-Since`/`If-None-Match` and LRU cache (#254).
- `SfxDownloader` gains zip-slip and cross-scheme redirect guards
  (#252, #433); `build.sfx.sha256` / `allow_insecure` options documented
  (#267).
- `SchedulerWorker` PID handling now uses exclusive `flock` with strict
  permissions (#240).

---

## Upgrading to 0.19

No mandatory migration.

Notable changes:

- `RequestConverter` now validates URI and HTTP method before propagation
  to Symfony and uses strict cookie parsing to prevent smuggling
  (#217, #220). Crafted requests previously forwarded now get **400**.
- `trusted_hosts` configuration added for Host-header enforcement
  (non-matching hosts return 400 before kernel boot, #213) — opt-in, no
  default behaviour change.
- Path handling in `StaticFilesMiddleware` hardened against traversal
  (#226).

---

## Upgrading to 0.18

No mandatory migration.

New in this release:

- PHAR and standalone binary packaging (`workerman:build:phar`,
  `workerman:build:bin`) with dynamic stub, `build` configuration
  section, `--kernel-class` CLI option and `resources/phar-stub.tpl`
  template (#191). File monitor is automatically disabled in PHAR mode.
- `Runner` source path is now configurable instead of hardcoded to
  `tests/App` (#130).

---

## Upgrading to 0.17

### `Utils::reboot()` deprecated in favour of `Utils::reload()`

`Utils::reboot()` is deprecated and will be removed in a future release. Use `Utils::reload()` instead.

**Before:**

```php
use CrazyGoat\WorkermanBundle\Utils;

Utils::reboot();
Utils::reboot(rebootAllWorkers: true);
```

**After:**

```php
use CrazyGoat\WorkermanBundle\Utils;

Utils::reload();
Utils::reload(reloadAllWorkers: true);
```

### `HttpRequestHandler` constructor signature changed

`HttpRequestHandler` now accepts `SymfonyController $controller` via constructor injection and no longer requires `KernelInterface` and `ResponseConverter`. If you instantiate this class directly (not recommended), update your call.

**Before:**

```php
$handler = new HttpRequestHandler($kernel, $rebootStrategy, $responseConverter);
```

**After:**

```php
$handler = new HttpRequestHandler($controller, $rebootStrategy);
```

### Removed `StreamResponseInterface` and `streamContent()`

The `StreamResponseInterface` and `streamContent()` method on `StreamedBinaryFileResponse` have been removed. `BinaryFileResponseStrategy` handles streaming via `withFile()`.

**Migration:** Remove any references to `StreamResponseInterface` or `streamContent()` in your code.

---

## Upgrading to 0.16

### `X-Forwarded-Proto` no longer trusted by default

`RequestConverter` no longer trusts the `X-Forwarded-Proto` header unconditionally. HTTPS is detected only from the actual SSL transport layer. If you are behind a reverse proxy, configure Symfony's trusted proxies:

```yaml
# config/packages/framework.yaml
framework:
    trusted_proxies: '127.0.0.1,REMOTE_ADDR'
    trusted_headers: ['x-forwarded-proto', 'x-forwarded-for', 'x-forwarded-host', 'x-forwarded-port']
```

---

## Upgrading to 0.15

### Config cache format changed

The config cache file format changed from numeric indices to string keys using `ConfigSection` enum values.

**Old format:**

```php
[0 => [...], 1 => [...], 2 => [...]]
```

**New format:**

```php
['workerman' => [...], 'process' => [...], 'scheduler' => [...]]
```

**Migration:** Clear the cache after upgrading:

```bash
rm -rf var/cache/*
```

---

## Upgrading to 0.14

### `Request::withHeader()` deprecated

`Request::withHeader()` is deprecated in favour of `setHeader()`. `withHeader()` is kept as an alias for backward compatibility but will be removed in a future release.

**Before:**

```php
$request->withHeader('X-Custom', 'value');
```

**After:**

```php
$request->setHeader('X-Custom', 'value');
```

### `ResponseConverterStrategyInterface::convert()` now requires `TcpConnection`

The `convert()` method on `ResponseConverterStrategyInterface` now requires a third `TcpConnection $connection` parameter.

**Before:**

```php
public function convert(SymfonyResponse $response, array $headers): WorkermanResponse;
```

**After:**

```php
public function convert(SymfonyResponse $response, array $headers, TcpConnection $connection): WorkermanResponse;
```

**Migration:** Add `TcpConnection $connection` as the third parameter to your custom strategy's `convert()` method.

### `RequestConverter::toSymfonyRequest()` returns empty content for multipart

`toSymfonyRequest()` now returns an empty string for `getContent()` on `multipart/form-data` requests, matching PHP-FPM behaviour where `php://input` is not available for multipart. Files remain accessible via `$request->files`.

**Migration:** If your code reads the raw multipart body via `getContent()`, adapt it to use `$request->files` or `$request->request` instead.

See: `src/DTO/RequestConverter.php`

---

## Upgrading to 0.13

### Priority-based strategy ordering enforced

Response converter strategies are now sorted by priority tag value (descending) in the compiler pass. Previously the order depended on service registration order.

**Migration:** If you have custom `ResponseConverterStrategyInterface` implementations, ensure they are tagged with the correct priority:

```yaml
services:
    App\Response\MyCustomStrategy:
        tags:
            - { name: 'workerman.response_converter.strategy', priority: 50 }
```

Strategies are registered with the `workerman.response_converter.strategy` tag. The built-in strategies use the following priorities:

| Strategy                   | Priority |
|----------------------------|----------|
| `BinaryFileResponseStrategy` | 100      |
| `StreamedResponseStrategy`   | 50       |
| `DefaultResponseStrategy`    | 0        |

---

## Upgrading to 0.12

### Exception namespace migration

Root-level exception classes have been moved into the `Exception` namespace. Update your import statements:

**Before:**

```php
use CrazyGoat\WorkermanBundle\ServerAlreadyRunningException;
use CrazyGoat\WorkermanBundle\ServerNotRunningException;
use CrazyGoat\WorkermanBundle\ServerStopFailedException;
```

**After:**

```php
use CrazyGoat\WorkermanBundle\Exception\ServerAlreadyRunningException;
use CrazyGoat\WorkermanBundle\Exception\ServerNotRunningException;
use CrazyGoat\WorkermanBundle\Exception\ServerStopFailedException;
```

### Generic PHP exceptions replaced with typed exceptions

9 `\InvalidArgumentException` throw sites and 2 `\RuntimeException` throw sites have been replaced with domain-specific exceptions. Code catching generic exceptions (`\RuntimeException`, `\InvalidArgumentException`) continues to work, but there are two noteworthy changes:

| Before                          | After                                                |
|---------------------------------|------------------------------------------------------|
| `\InvalidArgumentException`     | `FileUploadValidationException`, `InvalidTriggerException`, `InvalidCronExpressionException`, `InvalidMiddlewareException`, `StaticFileMiddlewareException`, `MalformedRequestException`, `InvalidCacheWarmupTimeoutException` |
| `\RuntimeException`             | `KernelCreationException`, `InvalidCacheDirectoryException`, `CacheWarmupException`, `SfxExtractionException`, `UnsupportedListenSchemeException`, `InvalidStaticRootException`, `UnusableRuntimePathException`  |
| `\LogicException`               | `InvalidCronExpressionException` (extends `\InvalidArgumentException`) |

**Exception hierarchy:**

```text
WorkermanExceptionInterface
├── ClientInputExceptionInterface (extends WorkermanExceptionInterface)
│   ├── MalformedRequestException (extends \InvalidArgumentException)
│   └── FileUploadValidationException (extends ValidationException)
├── WorkermanException (extends \RuntimeException)
│   ├── ServerException
│   │   ├── ServerAlreadyRunningException
│   │   ├── ServerNotRunningException
│   │   ├── ServerStopFailedException
│   │   ├── UnixSocketException
│   │   ├── ProxyProtocolException
│   │   ├── ZeroDowntimeRestartException
│   │   ├── ServerPermissionException
│   │   └── WorkerStartException
│   ├── KernelException
│   │   ├── KernelCreationException
│   │   ├── InvalidCacheDirectoryException
│   │   ├── CacheWarmupException
│   │   ├── InvalidStaticRootException
│   │   ├── ConfigurationNotLoadedException
│   │   └── UnusableRuntimePathException
│   └── UnsupportedListenSchemeException
├── SfxExtractionException (extends \RuntimeException)
├── ValidationException (extends \InvalidArgumentException)
│   ├── FileUploadValidationException
│   ├── InvalidCacheWarmupTimeoutException
│   ├── InvalidRunOverrideException
│   ├── InvalidListenAddressException
│   ├── InvalidMessengerConfigException
│   └── InvalidEventLoopException
├── SchedulerException (extends \InvalidArgumentException)
│   ├── InvalidTriggerException
│   └── InvalidCronExpressionException
├── MiddlewareException (extends \InvalidArgumentException)
│   ├── InvalidMiddlewareException
│   ├── StaticFileMiddlewareException
│   └── CompressionMiddlewareException
├── NoResponseStrategyException (extends \LogicException)
└── StreamAbortedException (extends \Error)  # internal, do not catch it
```

**Migration:** If you were catching `\LogicException` from cron expression instantiation, update to catch `InvalidCronExpressionException`:

```php
// Before
try {
    new CronExpressionTrigger('* * * * *');
} catch (\LogicException $e) {
    // Handle missing package
}

// After
try {
    new CronExpressionTrigger('* * * * *');
} catch (InvalidCronExpressionException $e) {
    // Handle missing package or invalid expression
}
```

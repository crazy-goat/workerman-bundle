# Deployment

This page shows how to run the bundle in production: on a Linux server with systemd, in Docker and in Kubernetes.
It covers the user, OPcache, the unit file, the deploy script, the Dockerfile, the logs and the stop time.

## Checklist

- The host has the [requirements](#requirements-on-the-host).
- One Unix user runs the server and owns the cache (see [the user](#user-and-group)).
- OPcache is set on purpose (see [OPcache](#opcache)).
- A systemd unit starts the server in the foreground (see [the unit](#systemd-unit)).
- The deploy script warms up the cache as the runtime user, then restarts or reloads the server (see [deploy script](#deploy-script)).
- If you use nginx or Caddy in front of the server, see [Reverse proxy](reverse-proxy.md).
- In Docker, the image warms up the cache as the runtime user (see [Docker](#docker)).
- The stop time is longer than your longest request (see [stop time](#stop-time-and-graceful-stop)).

## Requirements on the host

- PHP 8.2 or newer, with `ext-pcntl` and `ext-posix`.
- Linux or macOS. Windows is not supported.
- A writable place for the cache, the logs and the PID file.
  By default these are `var/cache`, `var/log` and `var/run` in your project.
  See `pid_file`, `log_file` and `stdout_file` in [Configuration](configuration.md#top-level-keys).

The optional extensions are in [Getting started](getting-started.md#requirements).

## User and group

Run the server as a normal user, for example `www-data`.
Do not run it as `root`.

There are two ways to do this:

1. Let systemd start the process as that user with `User=` and `Group=` (see the unit below).
   The master process, the workers and `cache:warmup` all use the same user.
   This is the simple way, and the one we suggest.
2. Start the server as `root` and set `user` and `group` in `config/packages/workerman.yaml` (see [Configuration](configuration.md#top-level-keys)).
   Each worker changes its user and group after it is forked.
   The master process stays `root`.
   Then the master reads the config cache as `root`, so `root` must own the cache file.
   Only `root` may be able to change the cache directory and the directories above it. See [Root start and the cache](security.md#root-start-and-the-cache).
   The workers must still be able to write to the log directory.
   If the application writes cache files, give the workers a separate directory for them, not the directory with the container.

The default of both keys is `null`: the current user and group.

## OPcache

Workers are PHP CLI processes, so OPcache must be switched on for the CLI:

```ini
opcache.enable=1
opcache.enable_cli=1
opcache.memory_consumption=256
```

Both values of `opcache.validate_timestamps` work with `reload`.
On a reload, the master process invalidates every script in its OPcache (`Utils::clearOpcache()`).
The new workers are forked from the master and use that cache, so they read the new files.
With `opcache.validate_timestamps=0`, PHP never looks at the files by itself.
This is the fastest setting, and it is safe because of the invalidation on reload.

A separate PHP process cannot reset the OPcache of the server.
The OPcache of the server lives in the server's own process tree.
So `opcache_reset()` in a deploy script does nothing for the running workers.
See [Troubleshooting](troubleshooting.md#opcache-caveats) for the symptoms.

## systemd unit

Start the server in the foreground: do not use `-d`.
systemd then knows the main process and can watch it.

Save this as `/etc/systemd/system/myapp.service`:

```ini
[Unit]
Description=My app (Workerman)
After=network.target

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=/var/www/myapp/current
Environment=APP_ENV=prod
ExecStart=/usr/bin/php bin/console workerman:server start
ExecReload=/usr/bin/php bin/console workerman:server reload
KillSignal=SIGINT
KillMode=mixed
TimeoutStopSec=10
Restart=always
RestartSec=2

[Install]
WantedBy=multi-user.target
```

What the important lines do:

- `ExecStart` runs `start` with no `-d`. The command stays in the foreground.
- `ExecReload` makes `systemctl reload myapp` run the `reload` command.
  It runs as the same `User=`, so it finds the master with the PID file.
  Do not put a `-` before this command: a reload that fails must be visible.
- The unit needs no `ExecStop`, because `KillSignal` stops the server.
  If you add one, write `ExecStop=-/usr/bin/php ...`.
  `stop` exits with code 1 when no server runs, for example after the server ended on its own.
  The `-` tells systemd to accept this code.
- `KillSignal=SIGINT` is the signal that `workerman:server stop` sends to the master process.
  The master stops the workers and ends.
  The default signal of systemd is `SIGTERM`, which the master handles in the same way.
  We use the same signal as `stop`.
- `KillMode=mixed` sends the signal to the main process only.
  If something is still alive after `TimeoutStopSec`, systemd sends `SIGKILL` to all the processes of the unit.
- `TimeoutStopSec` must be at least `stop_timeout` plus 3 seconds, like the wait of the `stop` command.
  This unit uses `KillSignal=SIGINT`, so `graceful_sigterm` does not apply.
  If you switch to `SIGTERM` and enable `graceful_sigterm`, or use `SIGQUIT`, use at least `graceful_stop_timeout` plus 3 seconds instead.
  `stop_timeout` (default 2) is the time a running request gets to end.
  The master itself can end about 1 second after that.
  If systemd waits less, it kills the whole unit (`Result=timeout`, `status=9/KILL`).
  We saw this with `stop_timeout: 15` and `TimeoutStopSec=10`.
  The value 10 is fine for a `stop_timeout` of 2 to 7.
  See [Stop time and graceful stop](#stop-time-and-graceful-stop).
- `Restart=always` starts the server again when it ends for any reason, for example a crash.
  `systemctl stop` does not trigger a restart.
  But a `bin/console workerman:server stop` that you run by hand does: use `systemctl stop` instead.

A [start that fails](commands.md#a-start-that-fails) exits with a code other than 0.
`Restart=always` of this unit also starts the server again after such a failure.

The signal `SIGQUIT` (a graceful stop) is not used here.
A graceful stop now ends after `graceful_stop_timeout` (see [Stop time and graceful stop](#stop-time-and-graceful-stop)).

Enable and start it:

```bash
systemctl daemon-reload
systemctl enable --now myapp
```

### A dependency that starts later

A [middleware](middlewares.md#the-check-of-the-middlewares) that connects to a service in its constructor stops `start` when the service is down.
Connect at the first request, or let the supervisor start the server again.

For systemd, set a policy and a pause. `StartLimitIntervalSec=0` removes the limit of five starts in 10 seconds:

```ini
[Service]
Restart=on-failure
RestartSec=5

[Unit]
StartLimitIntervalSec=0
```

For Docker, set the policy of the service in the Compose file, `restart: on-failure` or `restart: unless-stopped`.
With `docker run`, use `--restart on-failure`.

## Deploy script

The master process reads the config cache and the settings in `workerman.yaml` once, at start.
A `reload` does not read them again.

In `prod` (debug is off), the server does not compare `workerman.yaml` with the cache file.
If `var/cache/prod/workerman/config.cache.php` exists, the server loads it, even when you changed `workerman.yaml` after it was made.
So after an in-place change of `workerman.yaml`, services or tags, run `bin/console cache:clear` as the runtime user (or remove `var/cache/prod`) before you restart.
In debug mode, each `start` and `restart` builds the config cache again from the container.
So a change in a config file, an imported file or an `#[AsTask]` or `#[AsProcess]` attribute applies at the next start.
This costs one more kernel boot at start.
A changed `%env()%` value in `workerman.yaml` is an exception (see [configuration.md](configuration.md#env-in-workermanyaml)).
The server finds the new value at start and warms the cache again.
So `PORT=8081 ... restart` works.
That re-warm writes to the cache directory, so the starting user must own it, or the start fails with an error.

So choose by what changed:

| What changed | What to run |
|--------------|-------------|
| Only the code inside methods, changed in place | `reload` |
| `workerman.yaml`, services, constructor arguments, routes, `#[AsTask]` or `#[AsProcess]` attributes, listen addresses, or the number of workers, changed in place | `cache:clear` as the runtime user, then `restart` |
| A new release directory with a symlink switch | `restart` (the new release must have its own warm cache) |

A `reload` loads new code after a start with `bin/console` and after a start with `public/index.php`.
One start is different: `restart --zero-downtime` runs the new server in the process of the command.
A later `reload` keeps the old code of each class that this command loaded.
After such a restart, apply changed code with a new release and a new `restart --zero-downtime`.

With systemd, run them as `systemctl reload myapp` and `systemctl restart myapp`.
`systemctl reload` only sends the signal and returns at once.
The new workers are not up yet, so do not test the new code right after it.
While `restart` runs, the server does not answer for a moment (see [restart without downtime](#restart-without-downtime)).
A request that takes longer than `stop_timeout` is cut: the client gets an empty reply (see [Stop time and graceful stop](#stop-time-and-graceful-stop)).
See [Commands](commands.md#stop-restart-and-reload) for the signals and the wait times.

A deploy script. It runs as `root`, or as a user who may use `sudo` and `systemctl`:

```bash
#!/bin/sh
set -eu

RELEASE=/var/www/myapp/releases/$(date +%Y%m%d%H%M%S)

# 1. Put the new code in a new directory and install it.
git clone --depth 1 https://example.com/myapp.git "$RELEASE"
cd "$RELEASE"
composer install --no-dev --optimize-autoloader --no-interaction

# 2. Give the runtime user the files it must write.
mkdir -p "$RELEASE/var"
chown -R www-data:www-data "$RELEASE/var"

# 3. Warm up the cache AS THE RUNTIME USER.
sudo -u www-data APP_ENV=prod php bin/console cache:warmup

# 4. Switch the symlink, then restart.
ln -sfn "$RELEASE" /var/www/myapp/current
systemctl restart myapp
```

Step 3 is the one that people forget: see the next section.
The server also warms up the cache itself at start when the cache file is missing. In debug mode, it does this at each `start` and `restart`.
Then the user of the unit owns the cache, so this is safe, but the start takes longer.

The unit above starts the server as `www-data`, so no process runs as `root`.
If you start the server as `root`, read [Root start and runtime files](security.md#root-start-and-runtime-files) first.
That section also says what the `user` needs to write `log_file`.
In that case, do not give `var/cache` to the runtime user.
Warm up the full cache as `root` with `cache:warmup` before the start.
The start of the server does not make the route cache, and the `user` cannot add it later.
In that state each request would get status 500, so `start` and `restart` stop with an error that names the cache directory.
With debug on, they also stop when the route cache is out of date.

## Restart without downtime

`restart -d --zero-downtime` starts the new server next to the old one, on the same ports.
The old server stops only when all new HTTP workers listen.
Use it for a new release directory, or for a change that needs `restart`.

### When you can use it

| Setup | Does it work? |
|-------|---------------|
| Linux, server started with `start -d` | Yes |
| systemd unit in the foreground (the [unit above](#systemd-unit)), Docker or Kubernetes with the server as PID 1 | No. The watcher sees the old main process end, and stops or restarts the service or the container |
| systemd unit with `Type=forking`, where the master is the main process of the unit | No, for the same reason |
| macOS | No |
| A server on a Unix socket, or a server without `reuse_port: true` | No |

In each "No" case the command ends with an error, and the running server does not change.
There is no way yet to use it with a foreground unit.
When the running server is in a `.service` cgroup, the command asks `systemctl` for the main process of that service.
If `systemctl` gives no answer, the command refuses.
A running server writes what the command needs to know to `<pid_file>.handover`, next to the pid file.
The command sends signals only to a WorkerMan master of the user that runs the command. It refuses when the files name another process.

When `root` starts the server and another user can change the directory of `pid_file`, the command refuses.
The directory and its parents must not be group-writable, also not for the group `root`.
It does not open or read a file there, and it sends no signal. A normal `restart` still works.
To use `--zero-downtime`, start the server as that user.
You can also put `pid_file` into a directory that only `root` can change, for example `/run/my-app/`.

### What you need

1. Set `reuse_port: true` on every server.
2. Use the same `pid_file` path in all releases.
   The default is inside the project directory, so a new release directory does not find the old server.
   Put it in a shared directory (see the example below).
3. Run the old and the new server as the same user. Linux lets only the same user share a port.
   Keep the `listen` address of every server the same, also the values of `--listen`.
   The command refuses a difference, because clients of a removed address would get no answer.
   To change an address, use `restart` without this option.
4. Set `net.ipv4.tcp_migrate_req=1` (Linux 5.14 or newer, see [the limit](#the-limit-of-this-restart)):

   ```bash
   echo 'net.ipv4.tcp_migrate_req = 1' | sudo tee /etc/sysctl.d/60-workerman.conf
   sudo sysctl --system
   ```

5. Start the server one time with `start -d`, with a version of the bundle that has this option.

An example of steps 1 and 2:

```yaml
workerman:
  pid_file: /var/www/myapp/shared/run/workerman.pid
  servers:
    - name: web
      listen: http://127.0.0.1:8080
      reuse_port: true
```

### Deploy steps

Do steps 1 to 3 of the [deploy script](#deploy-script). Then switch the symlink and restart:

```bash
ln -sfn "$RELEASE" /var/www/myapp/current
cd /var/www/myapp/current
sudo -u www-data APP_ENV=prod php bin/console workerman:server restart -d --zero-downtime
```

Do not delete the old release before the command ends. The old workers still use it.

The command does this:

1. It checks the new config and the running server.
2. It starts the new master. The new HTTP workers boot the application, but do not listen yet.
3. When all of them are booted, they listen.
4. The pid file now has the new master.
5. The command sends `SIGURG` to the old master. Each old HTTP worker accepts the connections that wait in its queue, then closes its port.
   It ends the running requests, and answers with `Connection: close`.
6. It waits until the old master and its workers end.

The new server can fail to get ready in `--ready-timeout` seconds (default 30), or it can end.
Then the command kills it and ends with exit code 1. The old server keeps running.

### While the restart runs, and when something fails

- `start`, `stop`, `restart` and `reload` end with an error while the restart runs.
  The lock ends with the process of the restart, so a killed command does not block them.
- `systemctl`, `kill` and other signals still work. The old master can stop or die during the wait.
  Then the command cancels the switch, stops the new server, and says what happened to the old one.
- If you press Ctrl+C or send `SIGTERM` to the command before the switch, it stops the new server and ends with exit code 1.
- If you stop or kill the command after the switch, the new master stops the old server by itself.
- If the new master dies directly after the switch, the command ends with exit code 1.
- A master that is killed with `SIGKILL` leaves its workers running. This is true for every master, not only here.
  They still answer on the port, but `stop` and `status` do not see them.
  Stop them by hand: `ps -ef | grep 'WorkerMan: worker process'`, then `kill`.
  Do this before the next `start`, or two releases answer on the same port.

### What happens to background work

- Scheduled tasks, `#[AsProcess]` processes and Messenger consumers of the new server wait.
  They start only when the old master and all its workers are gone, so they do not run two times.
  The command kills old workers that are left after `graceful_stop_timeout` plus 5 seconds.
  For a short time, none of them run. The scheduler skips a task that was due in that time.
- The command does not check that these new workers can boot. Check the log after the restart.
- A scheduled task that is still running goes on. Keep the same `pid_file` directory, so that its lock works.
- A supervised process without `async` does not act on a graceful stop.
  With such a process, the old server ends only after `graceful_stop_timeout`.
- The old server closes idle keep-alive connections, see [connections at a graceful stop or reload](#connections-at-a-graceful-stop-or-reload).

### The limit of this restart

Linux has one queue of new connections for each worker that uses `reuse_port`.
An old worker empties its queue before it closes its port.
A connection that completes between these two steps is reset, unless `net.ipv4.tcp_migrate_req` is `1`.
With `1`, Linux moves it to another worker. The command prints a warning when the value is not `1`.
In Docker, set it with `--sysctl net.ipv4.tcp_migrate_req=1`.

In load tests with many parallel clients, up to about 40 requests in a million failed with `0`.
With `1`, 38 of 39 runs had no failure. One keep-alive run had 32 failures, one for each client. The cause is not known.
This is a measurement, not a proof. A request that runs longer than `graceful_stop_timeout` is still cut.
A client that reuses an idle keep-alive connection can meet the moment when the server closes it, as with any restart or keep-alive timeout.
Pipelined requests after the first answer with `Connection: close` get no answer.

## Config cache and the runtime user

The bundle keeps your configuration in a cache file: `{cacheDir}/workerman/config.cache.php`, for example `var/cache/prod/workerman/config.cache.php`.
This is a PHP file, and the server loads it with `require` at start.
So, since 0.25.0, the server refuses to load a file that the loading process does not own.
The check runs in the first process, before the workers are forked.
A wrong owner stops `workerman:server start` with a `RuntimeException`.

The message names both user ids:

```
The configuration cache file "/app/var/cache/prod/workerman/config.cache.php" is owned by uid 0,
not by the current process user (uid 33). The file may have been replaced by another user.
Ensure the cache is written by the same user that loads it (e.g., warm up with the runtime
user, or chown the cache to that user).
```

The fix is one of these:

- **Warm up as the runtime user** (best):

  ```bash
  sudo -u www-data APP_ENV=prod php bin/console cache:warmup
  ```

- **Change the owner of the whole cache after the warm-up** (the `workerman` directory has mode 0700, so the file alone is not enough):

  ```bash
  chown -R www-data:www-data var/cache
  ```

The same rule applies to every split between the deploy user and the runtime user: CI jobs, deploy scripts and `sudo`.
The user who warms up the cache must be the user who starts the server.
Or you change the owner in between.

In Docker the most common mistake is a warm-up as `root` in the build, and a server that runs as `www-data`.
The [Docker](#docker) section has an image that does it right.

If you really cannot do either, you can set `WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE=1`.
This turns the refusal into a warning, and it lowers security: the file is PHP code that runs.
Do not use it when other users can write to the cache directory.
The threat model and the other checks (world-writable directory, group-writable directory) are in [Security](security.md#config-cache-file-protection).

## Docker

This Dockerfile was built and run for real with a Symfony 7 skeleton application and this bundle (version 0.29).
The application has a `/health` route that answers `ok`.

```dockerfile
FROM php:8.3-cli

# pcntl is required. sockets and event are optional.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libevent-dev libssl-dev unzip \
    && docker-php-ext-install pcntl sockets opcache \
    && pecl install event \
    && docker-php-ext-enable --ini-name z-event.ini event \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

RUN printf 'opcache.enable_cli=1\nopcache.memory_consumption=256\n' > "$PHP_INI_DIR/conf.d/zz-opcache.ini"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY --chown=www-data:www-data . /app
WORKDIR /app
USER www-data

ENV APP_ENV=prod
RUN composer install --no-dev --optimize-autoloader --no-interaction \
    && bin/console cache:warmup

EXPOSE 8080
STOPSIGNAL SIGQUIT
# With trusted_hosts, send a Host header from the list (here example.com).
HEALTHCHECK --interval=10s --timeout=3s --start-period=10s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:8080/health", false, stream_context_create(["http" => ["header" => "Host: example.com"]])) === "ok" ? 0 : 1);'

CMD ["bin/console", "workerman:server", "start"]
```

Add a `.dockerignore` with `var/`, `vendor/` and `.git`, so the image does not carry your local files.
The application config of this image is:

```yaml
# config/packages/workerman.yaml
workerman:
  stop_timeout: 10
  servers:
    - name: web
      listen: http://0.0.0.0:8080
      processes: 2
```

Inside a container the server must listen on `0.0.0.0`, not on `127.0.0.1` (see [HTTP server](http-server.md)).

Why the file looks like this:

- `COPY --chown=www-data:www-data . /app` comes **before** `WORKDIR /app`.
  The `COPY` creates `/app` with the right owner.
  If `WORKDIR /app` comes first, Docker creates `/app` as `root`, and the build fails: `composer install` cannot create `/app/vendor`.
- `USER www-data` comes before `cache:warmup`.
  So `www-data` owns `var/cache/prod/workerman/config.cache.php`, and the server accepts it (see [the config cache](#config-cache-and-the-runtime-user)).
  The container ran as `uid=33(www-data)`, and the cache files had the owner `33`.
- If you must warm up as `root`:
  remove the `USER www-data` line before `RUN composer install`.
  Add `&& chown -R www-data:www-data var` at the end of that `RUN`.
  Then put `USER www-data` after it.
  Change the owner of the whole `var` directory: the server must also write `var/run` and `var/log`.
  This variant was built and run too: it was healthy.
- `pcntl` is the only extension that you must add: the image has `posix`, and `sockets`, `event` and `opcache` are optional.
  `ext-event` needs `libevent-dev` and `libssl-dev` to build.
  `ext-inotify` is only for `file_monitor` in `dev`, so leave it out of a production image.
- `opcache.enable_cli=1` is needed because the workers are CLI processes (see [OPcache](#opcache)).
  An image is never changed in place, so you can also set `opcache.validate_timestamps=0`.
- The server starts in the foreground, which is what a container needs.
  Do not use `-d`: the container would stop at once.
- `STOPSIGNAL SIGQUIT` makes Docker send a graceful stop signal instead of `SIGTERM`.
  Without this line Docker sends `SIGTERM`, and Kubernetes always does.
  Set `graceful_sigterm: true` to make `SIGTERM` graceful too.
  See [Stop time and graceful stop](#stop-time-and-graceful-stop).
- The health check uses PHP, so you need no extra tool in the image.

### Docker Compose

```yaml
services:
  app:
    build: .
    ports:
      - "8080:8080"
    restart: unless-stopped
    stop_grace_period: 35s
    read_only: true
    tmpfs:
      - /tmp
      - /app/var/run:uid=33,gid=33
      - /app/var/log:uid=33,gid=33
```

- `stop_grace_period` must be at least `stop_timeout` plus 3 seconds.
  With `SIGQUIT` or `graceful_sigterm`, use `graceful_stop_timeout` plus 3 seconds instead.
- With `read_only: true`, the server needs a writable `var/run` (PID file and status file) and `var/log` (log file).
  The `tmpfs` lines give them to uid 33, which is `www-data`.
  The warm config cache stays in the image.
  Your application may need more writable directories, for example for Symfony cache pools.
- The `HEALTHCHECK` of the image is used by Compose: the service showed `healthy` after the start.
- If you set `trusted_hosts`, a check without a `Host` header gets status 400. The container then turns `unhealthy`.
  So the `HEALTHCHECK` above sends a `Host` from your list. Without `trusted_hosts` you can remove the header. See [Logging and monitoring](logging-monitoring.md#a-health-check).

## Logs in a container

In the foreground, the server writes each log line to stdout.
`docker logs` and `kubectl logs` show it, so you do not need a log file.
By default the server also writes the same lines to `var/log/workerman.log` inside the container.
Workerman 5.2 or newer cuts it when it gets too big (see [Logging and monitoring](logging-monitoring.md#the-workerman-log)).

`log_file` must be a file path, because Workerman appends to the file and reads its size.
The server rejects `/dev/stdout`, `/dev/stderr`, `/dev/fd/1`, `/dev/fd/2`, `/dev/tty`,
`/proc/self/fd/N` and `php://...` with a clear error.
See [issue 985](https://github.com/crazy-goat/workerman-bundle/issues/985).
Run the server in the foreground to send logs to stdout.
The server resolves a `%env()%` value after it checks the config.
So make sure that the value of the variable is a file path too.
The `stdout_file` key is only used in daemon mode (see [Configuration](configuration.md#top-level-keys)).

The warnings at the start (for example the one about the `grpc` extension) are written to the log file only.
So do not point `log_file` to `/dev/null` if you want to see them.

## Stop time and graceful stop

Docker and Kubernetes stop a container with `SIGTERM`.
By default the master handles `SIGTERM` like `SIGINT`: a fast stop.
In the foreground the master tells the workers to stop about 1 second after the signal;
in daemon mode it tells them at once.
A worker then takes no new connections; a running request goes on until it ends,
or until `stop_timeout` is over.
The worker also [finishes what already arrived](#a-plain-stop-or-reload).
`stop_timeout` is the time a running request gets to end.
It counts from the stop signal.
Then the master kills the worker with `SIGKILL`, and the client gets an empty reply.

Set `graceful_sigterm: true` to treat `SIGTERM` like `SIGQUIT`.
Then a running request can end before the worker stops.
`graceful_stop_timeout` (default `30`) is the limit.
After it, the master kills the workers with `SIGKILL`.
For a fast stop or reload, set `stop_timeout` longer than the longest request.
For a graceful stop (`-g`, or `graceful_sigterm: true`), set `graceful_stop_timeout` longer than the longest request.

A supervised process without `async` does not react to `SIGQUIT`.
A graceful stop ends it only at this limit (see [Supervisor](supervisor.md#stop-and-reload)).
For such applications, keep `graceful_sigterm` off and set `graceful_stop_timeout` close to `stop_timeout`.

In Docker you can also set `STOPSIGNAL SIGQUIT` in the image, as the Dockerfile above does.
Then Docker sends the graceful signal directly.
Kubernetes always sends `SIGTERM`, so use `graceful_sigterm: true` there.
A graceful stop with `-g` (`SIGQUIT`) has the same limit.
So it ends also when a worker does not react to `SIGQUIT`.
We ran the tests again on the fixed code (8f0fb14).
We tested a route that works for 5 seconds.
We ran it on a Linux host and in Docker, with the `select` and `event` loops.
We sent the stop 0.5 seconds after the request started.

| Setup | Result |
|-------|--------|
| `stop_timeout: 10`, stop, Select or `event` | 200 after 5 s, then the server stops |
| `stop_timeout: 10`, `workerman:server reload`, Select or `event` | 200 after 5 s, new workers start |
| `stop_timeout: 2`, stop | Cut 2 s after the stop, empty reply |
| Old code 0446513, `stop_timeout: 10`, Select | Cut after about 1 s (stop) or at once (reload) |

These results are for HTTP workers.
A scheduler worker on the `event` loop has a known open problem.
It does not stop or reload in this way (see [issue 1023](https://github.com/crazy-goat/workerman-bundle/issues/1023)).

The stop signal does not cut a running request at once.
An old bug did this (see [issue 987](https://github.com/crazy-goat/workerman-bundle/issues/987)).
The master still cuts a request that takes longer than the active timeout.
That is `stop_timeout` for a fast stop.
It is `graceful_stop_timeout` for a graceful stop (`-g` or `graceful_sigterm`).
Set the active timeout higher than your longest request.
`workerman:server reload` also gives a running request `stop_timeout` seconds to end.
But the master sends the reload signal to a worker at once, also in the foreground.
We did not test how a PHP `sleep()` or `usleep()` in a request acts on a stop or reload.
Set the stop time of the platform to at least `stop_timeout` plus 3 seconds.
With `SIGQUIT` or `graceful_sigterm`, use `graceful_stop_timeout` plus 3 seconds instead:

- Docker: `docker stop -t` or `stop_grace_period` in Compose.
- Kubernetes: `terminationGracePeriodSeconds`.

If the platform stops earlier, it sends `SIGKILL` and the requests are cut.
[Issue 1156](https://github.com/crazy-goat/workerman-bundle/issues/1156) tracks a hung daemon start process after a direct signal.

### Connections at a graceful stop or reload

A graceful stop or reload (`stop -g`, `restart -g`, `reload -g`, `graceful_sigterm` or `restart -d --zero-downtime`) does not wait for an idle HTTP connection:

- The server closes an idle keep-alive connection within 0.1 seconds.
- A new connection with no data is closed 1 second after the stop starts. This is not 1 second after the connection opened.
  At a plain reload of a worker with [queued connections](http-server.md#reuse_port), it is 0.5 seconds.
- A request that arrives after the close gets no answer, not a `503`.
- A TLS connection with a handshake that did not end is not idle. After the handshake, it gets the same 1 second.
- A running request, a streamed response, a file download and an upload that is in progress finish first.
- A response that the worker makes while it stops has `Connection: close`. So a busy client moves to another worker.

A client can send a request at the moment when the server closes its idle connection. It gets no answer.
This is a normal risk of keep-alive. Clients and proxies send such a request again when it is safe.

A `reload -g` replaces one worker at a time, and it has no time limit.
`graceful_stop_timeout` does not limit it, so a long request is not cut.
The reload waits for each worker until its requests and responses end.
So the total time is the number of workers of all servers, multiplied by the time of one worker.
With no running request, one worker needs about:

| Connections of the worker | Time of one worker |
|---|---|
| none | less than 0.1 seconds |
| idle keep-alive | up to 0.6 seconds |
| new, with no data | 1.1 seconds |

In a test with 16 workers and 10 such connections for each worker, the reload took 16 seconds.
With 10 idle keep-alive connections for each worker, it took 10 seconds.
An idle client that closes its side at once makes its worker end sooner.

Some clients delay the reload longer:

- A client that sends a request slowly. `connection_timeout` closes it, counted from the start of the request (default 120 seconds).
  Data that arrives later does not restart this time. With `connection_timeout: 0`, nothing ends the reload.
- A client that reads a response slowly but steadily. The reload waits until it has the whole response.
- A client that stops reading. `keepalive_timeout` closes it, after up to about two times this value.
- A TLS connection that does not end its handshake. `connection_timeout` closes it.

A `stop -g` has a limit for all of them: `graceful_stop_timeout`.

These rules apply to the HTTP servers of the bundle.
For supervised processes, see [Supervisor](supervisor.md#stop-and-reload).

### A plain stop or reload

A plain `stop` or `reload`, and a reload by a [reload strategy](reload-strategies.md), close an idle HTTP connection at once.
The worker first finishes these:

- A request that already arrived, also one that the worker has not read yet. The response has `Connection: close`.
- An upload that is in progress.
- A response that is not fully sent, for example a file download or a large response.

`stop_timeout` is the limit of this work.
The worker closes the rest of its connections 0.5 seconds before this time ends.
In the foreground, a `SIGINT` reaches the worker about 1 second late, so the worker closes them 1.5 seconds before.
With the default `stop_timeout` of 2, a download then gets about half a second.
The worker sends [`WorkerStoppingEvent`](events.md#http-worker-events) and shuts the kernel down after the last of this work.
A graceful stop has the same limit inside the worker, 0.5 seconds before `graceful_stop_timeout`.
So a client that reads slowly, or not at all, loses the end of its response.
Set `stop_timeout` above the time of your longest download, or use a graceful stop or reload.

The server starts the new worker only after the old one ends.
With one worker, new connections wait in the queue of the socket during this time.

A `stop` does not answer connections that the worker has not accepted yet.
A reload leaves them in the shared socket for the other workers (see also [`reuse_port`](http-server.md#reuse_port)).

These cases still cut a response:

- `stop_timeout` ends.
- The alarm of [`max_execution_time`](configuration.md#max-execution-time) stops a request. The worker sends its buffered data for up to 1 second, then exits.
  After a request that ends too late without the alarm, the worker finishes as at a plain reload.
- The worker crashes.

In the foreground, a `Ctrl+C` sends `SIGINT` to the master and to each worker.
A second stop signal does not cut the work that a worker finishes; `stop_timeout` still limits it.

## Kubernetes

This example was **not** run on a real cluster.
The rules in it come from the code and from the Docker tests above.

```yaml
apiVersion: apps/v1
kind: Deployment
metadata:
  name: myapp
spec:
  replicas: 2
  selector:
    matchLabels:
      app: myapp
  template:
    metadata:
      labels:
        app: myapp
    spec:
      terminationGracePeriodSeconds: 35
      containers:
        - name: app
          image: registry.example.com/myapp:1.0.0
          ports:
            - containerPort: 8080
          readinessProbe:
            httpGet:
              path: /health
              port: 8080
            periodSeconds: 5
          livenessProbe:
            httpGet:
              path: /health
              port: 8080
            initialDelaySeconds: 10
            periodSeconds: 10
          resources:
            requests:
              cpu: "1"
              memory: 256Mi
            limits:
              cpu: "2"
              memory: 512Mi
```

- Kubernetes sends `SIGTERM` and waits `terminationGracePeriodSeconds`.
  Keep it at least 3 seconds larger than `stop_timeout`.
  When the stop signal is `SIGQUIT` or `graceful_sigterm` is on, keep it larger than `graceful_stop_timeout`.
  The example has a larger value (here 35 and the default `graceful_stop_timeout` of 30).
- The `/health` route is yours. The bundle also has a built-in [health check](health-check.md) that does not run your app.
  Make it cheap, and do not call a database in the liveness probe.
- The readiness probe keeps a pod out of the service until the server answers.
- The number of workers: if you leave `processes` empty, the server uses 2 times the CPU **limit** of the container.
  It reads the limit from cgroup v2 or v1. It does not use the CPUs of the node (see [Configuration](configuration.md#servers)).
  Here the limit is 2 CPUs, so the server starts 4 workers.
  Set `processes` yourself if you want a fixed number.
- A memory limit kills a pod that grows too much.
  Use the `memory` and `max_requests` [reload strategies](reload-strategies.md) so that workers restart before that.
- Update a release with a new image tag.
  A rolling update replaces the pods, so you do not use `reload` or `restart` inside a pod.

## gRPC in a container

If the image has the `grpc` extension, set the variable in the image:

```dockerfile
ENV GRPC_ENABLE_FORK_SUPPORT=1
```

The server reads it from `$_ENV` or `getenv()`, and warns at the start when it is missing.
See [Troubleshooting](troubleshooting.md#grpc-extension-and-fork-safety) for the reason.

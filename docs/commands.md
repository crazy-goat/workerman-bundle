# Commands

This page lists every console command of the bundle, with all arguments and options.

In this page, `bin/console` is the console of **your application**.
It is not the `bin/` directory of this bundle.
For the scripts of the bundle itself, see [`bin/README.md`](../bin/README.md).

| Command | What it does |
|---------|--------------|
| `workerman:server` | Starts, stops and controls the server. |
| `workerman:debug:state` | Lists the services that can keep state between requests. Debug mode only. |
| `workerman:build:phar` | Builds a PHAR archive of your application. |
| `workerman:build:bin` | Builds a standalone binary of your application. |

## `workerman:server`

```bash
bin/console workerman:server <action> [-d] [-g] [--listen=ADDRESS] [--processes=N] [--max-requests=N] [--server=NAME] [--format=text|json]
```

The `action` argument is required.
These are the allowed values:

| Action | What it does |
|--------|--------------|
| `start` | Starts the server. It fails if the server is already running. |
| `stop` | Stops the server. |
| `restart` | Stops the server if it runs, then starts it again. |
| `reload` | Reloads the workers. The master process keeps running. |
| `status` | Shows the status of the server. |
| `connections` | Shows all open connections. |

An unknown action prints an error and the command exits with a failure code.

These are the options:

| Option | Used by | What it does |
|--------|---------|--------------|
| `-d`, `--daemon` | `start`, `restart` | Runs the server in the background (daemon mode). |
| `-g`, `--grace` | `stop`, `restart`, `reload` | Makes the action graceful. Workers finish their current work first. |
| `--listen=ADDRESS` | `start`, `restart` | Replaces `listen` of one server for this run. |
| `--processes=N` | `start`, `restart` | Replaces `processes` of one server for this run. |
| `--zero-downtime` | `restart` | Keeps the server answering while it restarts. Needs `-d`, Linux and `reuse_port`. See [Restart without downtime](deployment.md#restart-without-downtime). |
| `--ready-timeout=N` | `restart` | Seconds that `--zero-downtime` waits for the new HTTP workers. Default: 30. |
| `--max-requests=N` | `start`, `restart` | Turns on the `max_requests` reload strategy with `requests: N` for this run. |
| `--server=NAME` | `start`, `restart` | Selects the server that `--listen` and `--processes` change. |
| `--format=FORMAT` | `status` | `text` (default) or `json`. See [status as JSON](#status-as-json). |

The `-d` option has no effect on `stop` and `reload`.
On its own, the `-g` option has no effect on `start`.

You can use `-d` and `-g` in the same command.
`-g` makes the stop or reload part graceful. `-d` starts the new server in the background.
For example, `restart -g -d` and `restart -d -g` both start a daemon.

Examples:

```bash
bin/console workerman:server start         # start in the foreground
bin/console workerman:server start -d      # start in daemon mode
bin/console workerman:server stop          # stop
bin/console workerman:server stop -g       # graceful stop
bin/console workerman:server restart       # restart
bin/console workerman:server restart -d    # restart in daemon mode
bin/console workerman:server restart -g -d # graceful restart in daemon mode
bin/console workerman:server reload        # reload the workers (hot reload)
bin/console workerman:server reload -g     # graceful reload
bin/console workerman:server status        # show the status
bin/console workerman:server connections   # show the open connections
```

### Values for one run

Use these options to try another value without a change of `workerman.yaml`, for example in local development:

```bash
bin/console workerman:server start --listen=http://0.0.0.0:9000 --processes=4 --max-requests=500
bin/console workerman:server start --server=api --processes=2
```

In a container, an environment variable in the YAML file is the better choice, for example `processes: '%env(int:WORKERMAN_PROCESSES)%'`.

The values apply only to the run that you start:

* The YAML file and the config cache do not change.
* A `reload` keeps the values. The master process holds them.
* A `restart` starts a new run. Give the options again, or the YAML values apply.
* A restart by systemd, Docker or another supervisor uses the command of that supervisor. If the command has no options, the YAML values apply.
* `stop`, `reload`, `status` and `connections` do not accept these options. The command fails.

`--listen` and `--processes` change one server:

* If more than one server is configured, add `--server=NAME`. NAME is the `name` of the server in `workerman.servers`.
* The command fails if no server has this name, if two servers have this name, or if no server is configured.
* `--server` needs `--listen` or `--processes`.

Write an option value with the `=` sign, for example `--server=stop`.
Workerman takes the first command word of the command line as its command.
Thus `--server stop start` would run `stop`. `start` and `restart` refuse such a command line with an error.

`--max-requests` applies to all HTTP servers, not to one server.
Thus `--server` with `--max-requests` alone is an error.
The other keys of `reload_strategy.max_requests` stay, for example `dispersion`.
With the default `dispersion` of 20 and `--max-requests=500`, each worker reloads after 400 to 500 requests.
If your application replaces or decorates the service `workerman.http_request_handler`, the option cannot work.
The command then fails with an error.

The numbers follow the same rules as the YAML values. For example, `processes` must be 1 or more, and `+2` is not a number.
`--listen` has one more rule than the YAML value: an `http://` or `https://` address needs a host and a port from 1 to 65535.
Write an IPv6 address in brackets, for example `--listen=http://[::1]:9000`.
`--listen` changes only the address. All other options of the server stay:

* An `https://` address needs `local_cert` and `local_pk` of this server.
* An `http://` address turns TLS off, also if the server has a certificate.
* An `http+unix://` address needs an absolute path, and does not work with `reuse_port: true`.

The command checks these values before `restart` stops the old server.
If a check fails, the command prints one error and the old server continues.
A `restart` without these options also checks the new configuration before it stops the old server.
It warms up the config cache. Then it checks these items:

* The middlewares, the static files roots and the `x_sendfile` roots.
* The [TLS files and `ssl_options`](security.md#more-tls-options) of every `https://` server.
* The socket options and the path of a Unix socket.
* The `user` and `group` options, the event loop, and the other server options.

It cannot check these items, so `restart` stops the old server before it fails on them:

* A port that another program uses, or a host name that does not resolve.
* A Unix socket on which another server listens.
* With `bin/console`, a directory of `pid_file`, `log_file` or `stdout_file` that does not exist and that the command cannot create.
* An error that occurs only when a worker starts.

The command does not check if the port is free or if the host name resolves.
If one of these fails, `restart` has already stopped the old server.
The command then exits with code 1 and prints the reason. See [A start that fails](#a-start-that-fails).

You can also start the server through the runtime, without the console:

```bash
APP_RUNTIME='CrazyGoat\WorkermanBundle\Runtime' php public/index.php start
```

The runtime has no `--listen`, `--processes`, `--max-requests` or `--server` option. It ignores them.

`bin/console workerman:server start` and `restart` replace the console process with a new PHP process before the server starts.
See [Development](development.md#the-server-process-after-a-start-with-binconsole).

### A start that fails

`start` and `restart` exit with a code other than 0 when the new server does not start.
This is the same for `bin/console` and for `public/index.php`, with and without `-d`.
The reason goes to STDERR and to `log_file`.

| Case | Exit code |
|---|---|
| The server cannot listen: the port is in use, the host name does not resolve, or the Unix socket is not usable | 1 |
| A [middleware](middlewares.md#the-check-of-the-middlewares) cannot be created | 1 |
| `start` when the server already runs | 1 |
| `restart` cannot stop the old server | 1 |
| The command cannot signal the master process, because another user runs it | 1 |
| The server process ends before it is ready | 1 |
| With `-d`, the server does not report its start within 30 seconds | 1 |

An invalid configuration also gives a code other than 0.

The `public/index.php` runtime has no restart without downtime.
It refuses `restart --zero-downtime` with exit code 1, and the running server does not change.

With `-d`, the command waits until the master process has started the workers. Then it exits.
After 30 seconds it stops to wait, and prints this message.
It does not stop the server, so the server can still start. Run `status` and read `log_file`.
A service manager that starts it again then gets `already running` and code 1.
This limit of 30 seconds is fixed.

The check of the middlewares has another limit: `cache_warmup_timeout`, 30 seconds by default.
The environment variable `WORKERMAN_CACHE_WARMUP_TIMEOUT` replaces it.
When a warm-up of the config cache runs, the warm-up and the check share this time.

Code 0 means that the master runs and has started the workers.
It does not mean that each worker is ready.
A worker that fails later writes to `log_file`, and the master starts it again.

`stop`, `reload`, `status` and `connections` exit with code 1 when no server runs.
This is the same for `bin/console` and for `public/index.php`.
A `stop` that cannot end the server in time is different.
`bin/console` then exits with code 1, but `public/index.php` still exits with code 0.

The master removes its PID file just before it ends.
A `stop` in this short moment reports that no server runs, and exits with code 1.

### stop, restart and reload

`reload` only sends a signal. `reload` shows a warning when a static files root is missing. The new workers start without it.
Then it writes the reason to `log_file`.
`bin/console` prints a warning when a root of the current configuration is missing.

`stop`, `restart` and `reload` send a signal to the master process.
The command looks for the master process in the `pid_file`.
If no server runs, `stop`, `reload`, `status` and `connections` print an error and exit with a failure code.
`restart` does not fail in this case: it only starts the server.

| Action | Plain | With `-g` |
|--------|-------|-----------|
| `stop`, `restart` | `SIGINT` | `SIGQUIT` |
| `reload` | `SIGUSR1` | `SIGUSR2` |

`stop` and `restart` wait for the master process to end.
The wait time is the `stop_timeout` setting plus 3 seconds.
With `-g`, it is the `graceful_stop_timeout` setting plus 3 seconds.
With the defaults, this is 5 seconds, or 33 seconds with `-g`.
If the master process does not end in time, `stop` and `restart` print an error and exit with a failure code.
See [Configuration](configuration.md#top-level-keys).

### A wrong value in the configuration

`stop`, `reload`, `status` and `connections` need only the paths of a running server.
A wrong value from `%env()%` does not stop these commands.
If the bundle cannot read a value at all, these commands use the values of the config cache.
`start` and `restart` refuse the wrong value.

### status

The `status` action asks the master process to write a status file.
Then it prints the content.
It waits as long as the `status_timeout` setting (5 seconds by default).
It stops to wait when each process gave its data.
A process that runs user code, for example a [process](supervisor.md) that blocks in its method, gives no data.
The command then waits the full `status_timeout` and prints a line with `N/A` and `[busy]` for that process.
If no data arrives in time, it prints the warning `No status data available.`

#### Status as JSON

```bash
bin/console workerman:server status --format=json
```

The command prints one JSON document to stdout, without other text.
It works for a server in daemon mode and in the foreground.

The exit code tells the state:

| Exit code | `state` | Meaning |
|-----------|---------|---------|
| 0 | `running` | The master process answered. Some workers can be without an answer. |
| 3 | `not_running` | No server runs. |
| 1 | `error` | The command cannot tell the state. For example, another user runs the server, or the master process gave no data in `status_timeout`. |

Run the command as the user that started the server, or as `root`.
Exit code 1 without a JSON document means that the command stopped before it read the status.
For example, the application did not boot or an option is wrong.

```json
{
    "schema_version": 1,
    "state": "running",
    "message": null,
    "master": {
        "pid": 100,
        "mode": "daemon",
        "started_at": "2026-10-03 18:11:22",
        "workerman_version": "5.2.3",
        "php_version": "8.4.1",
        "load_average": [0.82, 0.77, 0.46]
    },
    "summary": {
        "workers": 2,
        "answered": 1,
        "not_answered": 1,
        "memory_bytes": 9248440,
        "connections": 0,
        "send_fail": 0,
        "timers": 1,
        "requests": 40
    },
    "workers": [
        {
            "pid": 115,
            "name": "[Server] web",
            "listen": "http://0.0.0.0:8080",
            "answered": true,
            "memory_bytes": 9248440,
            "connections": 0,
            "send_fail": 0,
            "timers": 1,
            "requests": 40
        },
        {
            "pid": 130,
            "name": "[Process] App\\Process\\QueueConsumer",
            "listen": null,
            "answered": false,
            "memory_bytes": null,
            "connections": null,
            "send_fail": null,
            "timers": null,
            "requests": null
        }
    ],
    "exits": [
        {"name": "[Server] web", "status": 0, "count": 4}
    ]
}
```

All keys are always present.
`schema_version` changes when a key changes its name or meaning. New keys can appear without a change of the version.
When `state` is not `running`, `message` tells why, `master` and `summary` are `null`, and `workers` and `exits` are empty.

| Key | Description |
|-----|-------------|
| `master.pid` | The process ID of the master process. |
| `master.mode` | `daemon` or `foreground`. |
| `master.started_at` | The start time, in the time zone of the server. |
| `master.load_average` | The load of the machine for 1, 5 and 15 minutes, or `null`. |
| `summary.workers` | The number of worker processes of the server. |
| `summary.answered`, `summary.not_answered` | How many of them gave data, and how many did not. |
| `summary.memory_bytes`, `connections`, `send_fail`, `timers`, `requests` | The sums of the workers that answered. |
| `workers[].name` | The name of the worker group. A supervised process has the name `[Process] <name>`, see [Supervisor](supervisor.md). |
| `workers[].listen` | The listen address, or `null` for a worker without a socket. |
| `workers[].answered` | `false` if the worker gave no data in `status_timeout`. Its numbers are `null`. |
| `workers[].memory_bytes` | The memory that PHP uses, in steps of about 10 KB. |
| `workers[].connections` | The number of open connections. |
| `workers[].send_fail` | The number of failed sends since the worker started. |
| `workers[].timers` | The number of timers. |
| `workers[].requests` | The number of requests since the worker started. |
| `exits[]` | How workers of one group ended since the server started. `status` is the raw wait status: `0` is a normal end (also a reload), `256` is exit code 1, `9` is a kill. One name can appear more than once. |

A worker that runs a long task, or a supervised process that does not return to the event loop, cannot answer
(see [issue 1296](https://github.com/crazy-goat/workerman-bundle/issues/1296)).
The command then waits the full `status_timeout` and reports the worker with `answered: false`.
Do not run two `status` commands at the same time: they use the same file.

### connections

The `connections` action lists every open TCP connection of all worker processes.
It works like `status`: it waits as long as `status_timeout`.
If no data arrives in time, it prints the warning `No connection data available.`

Example output:

```text
--------------------------------------------------------------------- WORKERMAN CONNECTION STATUS --------------------------------------------------------------------------------
PID      Worker          CID       Trans   Protocol        ipv4   ipv6   Recv-Q       Send-Q       Bytes-R      Bytes-W       Status         Local Address          Foreign Address
12345    webserver         1        tcp     Http              1      0       0B           0B          12.3KB       4.1KB        ESTABLISHED    127.0.0.1:8080         127.0.0.1:54321
```

| Column | Description |
|--------|-------------|
| `PID` | The process ID of the worker that handles the connection. |
| `Worker` | The name of the worker process. It is cut to 14 characters. |
| `CID` | The connection ID that Workerman gives to the connection. |
| `Trans` | The transport protocol: `tcp` or `ssl`. |
| `Protocol` | The application protocol, for example `Http`. If there is none, you see the transport name. A name longer than 15 characters is cut to 13 characters plus `..`. |
| `ipv4` | `1` if the connection uses IPv4, otherwise `0`. |
| `ipv6` | `1` if the connection uses IPv6, otherwise `0`. |
| `Recv-Q` | The bytes that wait to be read. It has the suffix B, KB, MB, GB or TB. |
| `Send-Q` | The bytes that wait to be sent. It has the suffix B, KB, MB, GB or TB. |
| `Bytes-R` | The bytes received during the life of the connection. |
| `Bytes-W` | The bytes written during the life of the connection. |
| `Status` | The state of the connection: `INITIAL`, `CONNECTING`, `ESTABLISHED`, `CLOSING`, `ENDING` or `CLOSED`. |
| `Local Address` | The local address, as `ip:port`. |
| `Foreign Address` | The address of the other side, as `ip:port`. |

> **Platform note:** `status` and `connections` send signals to the master process with `posix_kill()`.
> So they work on Linux and macOS, and not on Windows.

> **Note:** For better performance, Workerman recommends the `php-event` extension.

> **Note:** If the `grpc` extension is loaded, set `GRPC_ENABLE_FORK_SUPPORT=1` before you start the server.
> See [grpc/grpc#31241](https://github.com/grpc/grpc/issues/31241), [Configuration](configuration.md#environment-variables) and [Troubleshooting](troubleshooting.md#grpc-extension-and-fork-safety).

## Reload from your code

You can reload the workers from your own code with `Utils::reload()`:

```php
<?php

use CrazyGoat\WorkermanBundle\Utils;

// Reload only the current worker process
Utils::reload();

// Reload all worker processes
Utils::reload(reloadAllWorkers: true);
```

`Utils::reload()` sends `SIGUSR1`.
With the default, it signals the current process.
With `reloadAllWorkers: true`, it signals the parent process.
In a worker, for example in a controller or a service, the parent is the master process.
Then it does the same as `bin/console workerman:server reload`.

In a scheduled task, the parent is the scheduler worker, not the master process.
Do not call it from a separate command, for example a deploy script.
The parent would be your shell or CI runner, and `SIGUSR1` would stop it.
In a deploy script, run `bin/console workerman:server reload` instead.

It needs the `pcntl` and `posix` PHP extensions.
The Workerman runtime always has them.

## `workerman:debug:state`

```bash
bin/console workerman:debug:state [--namespace=PREFIX] [--vendor]
```

The command exists only when `kernel.debug` is true. It adds nothing to a running server.
It reads the services of the compiled container and the source code of their classes.
It lists a shared service when a method of the class writes a property after the construction.

A write is an assignment (also `.=`, `[] =` and `++`) or `unset()`.
It is also a call such as `array_push()` or `sort()` with the property as the first argument.
The command ignores writes in methods that are part of the construction.
These are `__construct`, `__destruct`, `__clone`, `__unserialize` and `__wakeup`.
They are also `#[Required]` methods and the setter calls of the service definition.

The command does not list these services:

* services that implement `Symfony\Contracts\Service\ResetInterface`
* services with the `kernel.reset` tag
* services whose classes are in `vendor/`, unless you use `--vendor`

| Option | What it does |
|--------|--------------|
| `--namespace=PREFIX` | Shows only the classes of this namespace, for example `App`. |
| `--vendor` | Also reads the classes in `vendor/`, also the parent classes of your classes. The list can be long. |

The command cannot see all state. It does not report these cases:

* a change inside an object, for example `$this->items->add($item)` or `$this->storage->attach($object)`
* a write from another class, through a reference, or through `[$this->a] = $values`
* a write in a property hook (PHP 8.4), for example `set { $this->x = $value; }`
* a dynamic property name, for example `$this->$name = $value`
* a change in `foreach ($this->items as &$item)`
* a write through a copy of `$this`, for example `$that = $this; $that->x = 1;`
* a lazy value or a memo with `??=`
* static properties, static variables and global variables
* services that are not shared, and objects that are not services

The command counts the classes that it cannot load, and prints the number.
An empty list does not prove that the application has no state leak.

## `workerman:build:phar`

Builds a PHAR archive of your application.
Run it with `phar.readonly=0`, or the build fails:

```bash
php -d phar.readonly=0 bin/console workerman:build:phar [options]
```

| Option | Default | What it does |
|--------|---------|--------------|
| `-o`, `--output-dir=DIR` | `build.build_dir` | The output directory. |
| `--filename=NAME` | `build.phar_filename` | The name of the PHAR file. |
| `--kernel-class=CLASS` | `build.kernel_class` | The kernel class for the PHAR stub. |
| `--include-tests` | off | Puts the `tests/` directory into the PHAR. The other paths that the build always excludes, such as `.env` and `var/`, stay out. Use it only for tests. |

The defaults are config keys.
See [Configuration](configuration.md#build).

## `workerman:build:bin`

Builds a standalone binary. It builds a PHAR first, then adds it to a `phpmicro.sfx` file.
Run it with `phar.readonly=0`, or the build fails:

```bash
php -d phar.readonly=0 bin/console workerman:build:bin [options]
```

| Option | Default | What it does |
|--------|---------|--------------|
| `-o`, `--output-dir=DIR` | `build.build_dir` | The output directory. |
| `--filename=NAME` | `build.bin_filename` | The name of the binary. |
| `--phar-filename=NAME` | `build.phar_filename` | The name of the PHAR file that the build makes on the way. |
| `--kernel-class=CLASS` | `build.kernel_class` | The kernel class for the PHAR stub. |
| `--sfx-file=PATH` | `build.sfx.file` | The path of a local `phpmicro.sfx` file. |
| `--sfx-url=URL` | `build.sfx.url`, then `https://download.workerman.net/php/php<version>.micro.sfx` | The URL to download `phpmicro.sfx` from. |
| `--sfx-checksum=HASH` | `build.sfx.sha256` | The expected SHA-256 of the SFX file, in hex. |
| `--php-version=VER` | `build.bin_php_version`, then the current PHP version | The PHP version of the static binary, for example `8.3`. It chooses the default download URL. |
| `--insecure` | `build.sfx.allow_insecure` (`false`) | Turns off TLS peer verification for the download. Not recommended. |
| `--unsafe-no-checksum` | off | Skips the SHA-256 check. Not recommended. |

If the build downloads the SFX file and has no checksum, it fails, unless you pass `--unsafe-no-checksum`.
A local SFX file needs no checksum.
For the checksum, the SFX source order and the security notes, see [Build and packaging](build-packaging.md).

# Reload strategies

A worker is a child process that handles requests.
It keeps the Symfony kernel and the services in memory between requests.
This is fast, but some things go wrong over time.
Memory grows. A service keeps bad state after an error. You change the code and the worker still runs the old code.
A reload strategy tells the server when to replace a worker with a new one.

You can turn each strategy on or off.
Use different strategies for `dev` and `prod`.
The config keys and their defaults are in the [configuration reference](configuration.md#reload_strategy).

A reload by a strategy does not cut the responses of other clients.
The worker finishes them first, for at most `stop_timeout` (see [a plain stop or reload](deployment.md#a-plain-stop-or-reload)).

## The strategies

| Strategy | What it does | Use it |
|----------|--------------|--------|
| `exception` | Reloads the worker after a request that threw an error. | In `prod`. It is on by default. |
| `max_requests` | Reloads the worker after about N requests. | In `prod`, as a safety net against memory leaks and stale state. |
| `memory` | Reloads the worker when it uses too much memory. | In `prod`, to stop a worker before the system kills it. |
| `ttl` | Reloads the worker after a time. | To give each worker a maximum age. |
| `idle_ttl` | Reloads a worker that had no request for a time. | To free the state of a worker after a quiet period. |
| `file_monitor` | Reloads all workers when a file changes. | In `dev` only. |
| `always` | Reloads the worker after each request. | To test, or when each request needs a clean worker. It is slow. |

You can turn on many strategies at the same time.
The worker reloads when at least one strategy says so.
For example, `prod` often uses `exception`, `max_requests` and `memory`.

```yaml
# config/packages/workerman.yaml
when@dev:
  workerman:
    reload_strategy:
      file_monitor:
        active: true

when@prod:
  workerman:
    reload_strategy:
      exception:
        active: true
      max_requests:
        active: true
        requests: 1000
      memory:
        active: true
```

`exception`, `max_requests`, `memory` and `always` run on the HTTP workers.
The server asks each strategy after it has sent the response and finished the request.
If one says yes, the worker reloads itself.
The next request goes to another worker.
`ttl` and `idle_ttl` do not wait for a request. A timer in the HTTP worker checks them.
Scheduler and supervisor processes do not use these strategies.

## One worker at a time with reuse_port

With [`reuse_port: true`](http-server.md#reuse_port), each worker has its own socket.
If all workers reload at the same time, no socket listens for a short time, and clients get "connection refused".
So the `max_requests`, `ttl` and `idle_ttl` strategies take turns. Only one worker of a server reloads at a time.
The next one waits until the new worker has started.
If the new worker does not start in 30 seconds, one waiting worker takes the turn.
So a worker waits at most 30 seconds for each worker before it.
A worker that waits continues to serve requests.
No request limit ends the wait, so a worker can serve many more than `requests` requests.

The `exception`, `memory` and `always` strategies do not wait.
They reload a worker at once, also while the worker waits for its turn.
A worker that cannot use the turn file reloads without a turn.
Two servers on the same address need their own `pid_file` directory or their own server names.

A new worker accepts connections from its start. They wait in its queue until the application has booted.
So a very low `requests` value makes many requests slow.

A load test on Linux used 4 workers, 4 CPUs, `requests: 500`, the default `dispersion`, 40 clients and a new connection for each request.
Without turns, 8 to 38 percent of the connections were refused. With turns, no connection was refused.
The server answered 30 to 40 percent fewer requests in this test, because a booting worker always had a part of the connections.
With `requests: 10000`, both versions answered about the same number of requests, and no request failed.
In the test with `requests: 500`, up to 4 connections of each run were reset or got an empty answer.
[`net.ipv4.tcp_migrate_req=1`](deployment.md#the-limit-of-this-restart) made this rarer (at most 1 in each run).

## exception

The worker reloads after a request that threw an error, because a service can be in a bad state after an error.
Only errors of the main request count.
An error that is in `allowed_exceptions` does not reload the worker.
By default these are the Symfony `HttpExceptionInterface` (for example a 404 page) and all Symfony Serializer errors.
See the default list in the [configuration reference](configuration.md#reload_strategy).

## max_requests

The worker reloads after about `requests` requests.
With `dispersion`, each worker picks its own number between `requests` minus `dispersion` percent and `requests`.
Then the workers do not all reload at the same time.
With `requests: 1000` and `dispersion: 20`, a worker reloads after about 800 to 1000 requests.
Use `dispersion: 0` for the same number in every worker.
`requests` must be at least 1. `dispersion` is a percent from 0 to 100.
Other values give a configuration error.

## memory

The worker reloads when the memory is above `limit`.
The default is 128 MB.
The bundle measures PHP memory with `memory_get_usage()`.
This is not the memory that the system shows for the process.

Before it reloads, the worker can try to free memory.
When the memory is above `gc_limit` (default 96 MB), the worker runs `gc_collect_cycles()`.
It does this at most once in `gc_cooldown` seconds (default 60).

- If the memory is already above `limit`, the collection runs at once. The worker decides with the memory after the collection. So a collection that frees enough memory avoids the reload.
- If the memory is only above `gc_limit`, the collection runs a little later, so the request is not slower. It helps the next requests.
- If the cooldown is not over, the worker decides with the current memory.

```yaml
workerman:
  reload_strategy:
    memory:
      active: true
      limit: 268435456       # 256 MB
      gc_limit: 201326592    # 192 MB
      gc_cooldown: 180       # at least 3 minutes between two collections
```

## ttl

The worker reloads `seconds` seconds after its start, also when it has no request.
With `jitter`, each worker adds its own random time from 0 to `jitter` seconds.
So the workers do not reload together. A new worker picks a new time from its own start, so the jitter does not add up.

```yaml
workerman:
  reload_strategy:
    ttl:
      active: true
      seconds: 3600
      jitter: 300
```

The timer runs about one time each second, so the reload can be about one second late.
It never stops a request: the event loop runs the timer only between two requests.
It also waits while a response is not fully sent, for example a large file to a slow client.
A client that reads slowly but steadily delays the reload until it has the whole response.
A client that stops reading is closed after `keepalive_timeout` seconds (default 30), or about two times that on a keep-alive connection.
Its response is then cut, and the worker reloads.

## idle_ttl

The worker reloads when it had no request for `seconds` seconds.
The time starts at the end of the last request.
A worker that never had a request does not reload, so new workers do not restart again and again.

```yaml
workerman:
  reload_strategy:
    idle_ttl:
      active: true
      seconds: 600
```

Both strategies accept `%env(int:NAME)%` for their numbers. Use the `int:` processor.
With a missing variable or a value that is not an integer, the server does not start.
With a number out of range, the server starts, but each worker fails at its start.

### Connections at a reload

With `reuse_port: true` on Linux, the worker first answers the connections that wait in its queue.
See [`reuse_port`](http-server.md#reuse_port). This applies to every reload strategy.

A `ttl` or `idle_ttl` reload closes connections as the `reload` command does.
It closes idle keep-alive connections, and also a new connection that has not sent its request yet.
That client gets no answer. A load balancer that opens connections before it needs them can then report an error.
Let it send such a request again, or run more than one worker.

## file_monitor

A separate process watches your files.
The process starts only in debug mode (`APP_DEBUG=1`).
It is off in a PHAR file. There the server writes a log line, and you must use `restart` to load new code.
When a file changes, it reloads all workers.
Use it in `dev` only.

With the `inotify` PHP extension, the watch is fast and cheap.
It waits a short time (a third of a second) after a change, so one save that changes many files gives one reload.
A removed file, a moved file and a moved directory give a reload too.
Without it, the process looks at the files every `polling_interval` seconds.
It finds a saved file by its new modification time.
It finds a removed file, or a file that has an old time, when it compares two complete sweeps.
So this reload comes after about `directory entries / max_files_per_tick` checks: with 10,000 files and the defaults, about 20 checks, or one minute.
It does not look into a symbolic link to a directory, but `inotify` does.
This can use much CPU and disk in a big project.
Install `php-inotify` for a big project.
Set `source_dir` and `file_pattern` to watch only the files that matter.
Without `inotify`, `max_files_per_tick` is the most directory entries that one check looks at.

### What `source_dir` takes

An entry of `source_dir` is a directory or a single file.
These are the defaults:

```yaml
workerman:
  reload_strategy:
    file_monitor:
      source_dir:
        - '%kernel.project_dir%/src'
        - '%kernel.project_dir%/config'
        - '%kernel.project_dir%/.env'
        - '%kernel.project_dir%/.env.local'
        - '%kernel.project_dir%/.env.local.php'
        - '%kernel.project_dir%/.env.%kernel.environment%'
        - '%kernel.project_dir%/.env.%kernel.environment%.local'
      file_pattern: ['*.php', '*.yaml']
```

- A directory is watched with all its subdirectories. `file_pattern` selects the files in it.
- A single file is always watched. `file_pattern` does not apply to it. The process does not look at the other files next to it.
- A file can be absent at the start. The process sees it when you create it.
- An absent entry writes a warning to the log. An absent file with a name that starts with `.env` does not.
- A directory that is absent at the start is not watched. Create it, then restart the server.
- A directory that you remove and create again is watched again. This is also true when you remove its parent directory.
- With `inotify`, do not rename the parent directory of a watched directory. The watcher does not see the new one.
- With `inotify`, the parent directory of a single file must exist at the start.
- `inotify` does not see a change of the target of a symbolic link, or a Kubernetes ConfigMap update, which swaps a link. The polling watcher sees both. The server uses polling when the `inotify` extension is not loaded.

Your own `source_dir` list replaces the defaults.
Add the `.env` files to your list if you want to watch them.

### Changes in `.env` files

In debug mode, each worker reads the `.env` files again before it starts the kernel.
A PHAR or BIN file does not do this. Restart it after a change.
So a reload makes a new value visible.
This needs `symfony/dotenv`, and the server must have loaded the `.env` files at its start.
As in Symfony, a real environment variable wins over the `.env` files.

Some changes need a full restart (`stop`, then `start`, or `restart`):

- a value that the server uses for itself, such as `listen`, `processes`, `local_cert`, `local_pk` or `ssl_options` through `%env()%`,
- a new value of `APP_ENV` or `APP_DEBUG`,
- a variable that you removed from all `.env` files. The workers keep the old value.

More limits:

- If `.env.local.php` exists (`composer dump-env`), Symfony reads it and not the `.env` files. A change in a `.env` file then has no effect. Make `.env.local.php` again or remove it.
- A start without the bundle runtime does not know your runtime options. Then the workers do not use `dotenv_extra_paths`, `test_envs` or a custom `env_var_name`. With Symfony 6.4, they also do not know a custom `dotenv_path`. Set `APP_RUNTIME` (see [configuration](configuration.md#environment-variables)), or restart the server.
- A custom `dotenv_path` or an extra file is not in the default `source_dir`. Add it to your list.
- If a `.env` file has a syntax error, the worker keeps all the old values. It writes the file and the line to the log, not the content.

## always

The worker reloads after each request.
Each request gets a clean worker, but every request pays the start time of the kernel.

```yaml
workerman:
  reload_strategy:
    always:
      active: true
```

## Write your own strategy

Write a service that implements `CrazyGoat\WorkermanBundle\Reboot\Strategy\RebootStrategyInterface`.
Add the tag `workerman.reboot_strategy`.
The method `shouldReboot()` runs after each request.
Return `true` to reload the worker.
The service lives as long as the worker, so it can keep a counter or a time.

```php
<?php

use CrazyGoat\WorkermanBundle\Reboot\Strategy\RebootStrategyInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('workerman.reboot_strategy')]
final class MaxAgeRebootStrategy implements RebootStrategyInterface
{
    private readonly int $startedAt;

    public function __construct()
    {
        $this->startedAt = time();
    }

    public function shouldReboot(): bool
    {
        // Reload a worker that is older than one hour.
        return time() - $this->startedAt > 3600;
    }
}
```

## Reload from your code and from the command line

Your code can reload the worker with `Utils::reload()`.
The command `bin/console workerman:server reload` reloads all workers.
A reload also closes a connection that has not sent its request yet. That client gets no answer.
See [commands.md](commands.md#reload-from-your-code).

## See also

- [Troubleshooting](troubleshooting.md): why long-running workers need reloads.
- [Configuration reference](configuration.md#reload_strategy): every key and default.

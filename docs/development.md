# Development

This page shows a config for your own computer.
It also tells you how to use the Symfony profiler and Xdebug with the workers.

> **Caution:** Use this setup only in `dev`. Never use it in production.
> Keep `listen` on a loopback address such as `127.0.0.1`.
> The profiler shows request data, such as headers and cookies, and server variables to each client that can connect.

## Config for `dev`

```yaml
# config/packages/workerman.yaml
when@dev:
  workerman:
    servers:
      - name: web
        listen: http://127.0.0.1:8000
        processes: 1
    reload_strategy:
      file_monitor:
        active: true
```

- The server listens only on your computer.
- One worker serves all requests. This makes logs and a debugger easy to follow. A second request waits until the first request is complete.
- `file_monitor` reloads the workers when you change a file in `src/` or `config/`, or a `.env` file. See [reload strategies](reload-strategies.md#file_monitor).

> **Caution:** Keep only one list of servers for `dev`.
> Symfony adds the list in `when@dev` to a top-level `servers` list. It does not replace that list.
> Then you get two servers. Move the top-level `servers` list to `when@prod`.

Start the server:

```bash
bin/console workerman:server start
```

### The server process after a start with `bin/console`

`start` and `restart` do their checks in the console process.
Then the server replaces this process with a new PHP process, which has the same process ID.
The new process does not boot your kernel. Only the workers boot it.
So a reload loads new code and a new container.
In debug mode, it also loads new env values.
This is the same with debug on and off. A PHAR or binary file keeps the console process.

The new process keeps these items:

- the arguments of the command and the PHP options of the command line (`-d`, `-c` and `-n`),
- the environment and the working directory of the command,
- the standard input, output and error streams.

A value from a `.env` file does not become a real environment variable.
The new process reads the `.env` files again.
The server removes the names in `SYMFONY_DOTENV_VARS` from the environment of the new process.
If a parent process gives you this variable, a name in it must also be in your `.env` files. Otherwise the value is lost.

The new process runs your console script again to create the kernel, but it does not run a console command.
So the code of the script runs two times.
The first process does not run its shutdown functions or its destructors.

The server releases the `flock()` locks of the first process before it replaces it.
These locks stay free. The server does not take them again.
The second run of the script takes a lock only when the code of the script does this.
Another process can take a lock in the time between the two runs.
The server does not release other locks, such as a semaphore or a database lock.
Do not take such a lock in the console script, because the second run can then wait for it without an end.

The open files and connections of the first process stay open in the main process, as before.

If the second run fails, the command writes the reason to STDERR and exits with a code other than 0.
With `restart`, the old server is then already stopped.

The `Kernel` class and the classes that the console script loads are in the main process.
After you change one of them, stop the server and start it again.

#### When the server cannot replace the process

The server then runs in the console process, and it writes a `[WARN]` line to `log_file`.
A reload can then keep old code, configuration and env values, so restart the server after a change.
These are the causes:

- The console script does not use `vendor/autoload_runtime.php` of `symfony/runtime`.
- `workerman:server` is not the command of the process. Examples are another command that calls it, and a test with `CommandTester`.
- The `pcntl_exec()` function is disabled.
- The server cannot read the PHP options. On macOS, this occurs when the value of a `-d` option has a space.
- You use `restart --zero-downtime`.

With debug off, and in a PHAR or BIN file, the server does not replace the process.

## Symfony profiler and debug toolbar

The profiler and the toolbar work with the workers.
Install them as in each Symfony application:

```bash
composer require --dev symfony/profiler-pack
```

The HTTP workers run on the command line, so the bundle sets `APP_RUNTIME_MODE=web=1&worker=1` in each of them.
Thus Symfony fills the log panel of the profiler and shows its HTML error page.
A value of `APP_RUNTIME_MODE` that you set wins.
Tasks, supervised processes and console commands stay in CLI mode.

With `bin/console`, the default Symfony logger (without MonologBundle) records only errors.

Each request has its own `X-Debug-Token` and its own profile.
The worker saves the profile after it sends the response.
The bundle and Symfony reset the services between requests, so a profile does not contain data of an earlier request.
The tests of the bundle check this with log lines, request attributes and an exception.

The profiler uses memory and disk space.

Method: 5000 requests in sequence to the route `/page/{marker}` of the test application, on one worker, with PHP 8.4.28 and Symfony 7.4.27.
The route writes one log line and returns a small HTML page.

| Value | With the profiler | With `collect: false` |
|-------|-------------------|-----------------------|
| PHP memory of the worker, read at 9 of the requests | 18 to 25 MB, it goes up and down | 13 to 14 MB |
| Profiles on disk after the test | 59 MB | none |

Your application needs more.

## Xdebug

A worker does not start a PHP script for each request.
Xdebug does not see the `XDEBUG_TRIGGER` query parameter or the `XDEBUG_SESSION` cookie of an HTTP request.
A browser extension for Xdebug thus does not start a session by itself.

Use one of these two methods.

### Debug all requests

1. In your IDE, start to listen for Xdebug connections.
2. Let the IDE accept several connections at the same time. Each process of the server makes its own connection.
3. Set a breakpoint.
4. Start the server:

```bash
XDEBUG_MODE=debug XDEBUG_TRIGGER=1 bin/console workerman:server start
```

The worker stops at the breakpoint for each request.
A new worker after a reload connects again.
Use `processes: 1`. With more workers, you do not know which worker gets the request.

### Debug one request

Start the server without `XDEBUG_TRIGGER`:

```bash
XDEBUG_MODE=debug bin/console workerman:server start
```

Then call Xdebug from your code:

```php
if ($request->cookies->has('XDEBUG_SESSION')) {
    xdebug_connect_to_client();
    xdebug_break();
}
```

If `xdebug.start_with_request` has the value `yes`, Xdebug also connects when the server starts.
Remove the code before you commit.

If the debugger runs on a different host, for example with Docker, set `xdebug.client_host`.

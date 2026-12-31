# Exceptions

This page lists every exception type of the bundle.
It says when the bundle throws it and what you can do.
All types are in the namespace `CrazyGoat\WorkermanBundle\Exception`.

For the class tree, see the [exception hierarchy in UPGRADE.md](../UPGRADE.md#generic-php-exceptions-replaced-with-typed-exceptions).

## Catch the errors of the bundle

Every type on this page implements `WorkermanExceptionInterface`.
Catch this interface to catch all of them.

```php
use CrazyGoat\WorkermanBundle\Exception\WorkermanExceptionInterface;

try {
    $response = $next($request);
} catch (WorkermanExceptionInterface $exception) {
    $this->logger->error($exception->getMessage(), ['exception' => $exception]);

    throw $exception;
}
```

> **Note:** `WorkermanException` is not the base of all types. Some types extend a PHP class such as `\InvalidArgumentException`. Catch the interface, not `WorkermanException`.

The bundle also throws plain PHP and Symfony exceptions for some errors.
For example, a wrong config value can stop the container build with a Symfony error.
The interface does not catch these.

## Errors of a request

`ClientInputExceptionInterface` means that the client sent bad data.
The bundle answers with status 400 and writes a `debug` log line.
Any other error that reaches the request handler of the bundle gets status 500 and an `error` log line.

The bundle reads the request before Symfony gets it.
So your Symfony error listeners do not see the 400 errors of `MalformedRequestException` and `FileUploadValidationException`.

You can use the interface on your own exception.
A [middleware](middlewares.md) that throws it gives status 400.
In a controller, Symfony handles the exception, and this rule does not apply.

## Base types and interfaces

The bundle never throws these types directly. Use them in `catch`.

| Type | What it covers |
|---|---|
| `WorkermanExceptionInterface` | Every exception type of the bundle. |
| `ClientInputExceptionInterface` | Bad data from the client. The answer is status 400. |
| `WorkermanException` | `ServerException`, `KernelException` and `UnsupportedListenSchemeException`. It extends `\RuntimeException`. |
| `ServerException` | Errors of the server and its commands. |
| `KernelException` | Errors of the kernel, the cache and runtime files. |
| `ValidationException` | A value is wrong. It extends `\InvalidArgumentException`. |
| `MiddlewareException` | Errors of a middleware. It extends `\InvalidArgumentException`. |
| `SchedulerException` | A wrong task schedule. It extends `\InvalidArgumentException`. |

## Server errors (`ServerException`)

See [Commands](commands.md) for the commands.

| Type | When | What to do |
|---|---|---|
| `ServerAlreadyRunningException` | You run `start` and the server runs. | Use `restart` or `reload`, or `stop` the server first. |
| `ServerNotRunningException` | A command needs a running server, for example `stop` or `reload`. The message says why the bundle found no server. | Start the server. If the message says that it cannot verify the master process, stop that process by hand. |
| `ServerPermissionException` | A server command cannot signal the master process, or cannot read `pid_file`. | Run the command as the user that started the server. |
| `ServerStopFailedException` | `stop` or `restart` could not stop the server in time. | Look for the processes and the log file. Stop the master process by hand if it hangs. |
| `ZeroDowntimeRestartException` | `restart --zero-downtime` cannot run or fails. Also `start`, `stop`, `restart` and `reload` while such a restart runs. | Read the message. It says what to change. See [Deployment](deployment.md). |
| `UnixSocketException` | An `http+unix://` server has a wrong option or cannot use the socket path. | Fix the path, the rights or the option that the message names. See [HTTP server](http-server.md). |
| `ProxyProtocolException` | The `proxy_protocol` config is wrong. | Fix the config. See [Reverse proxy](reverse-proxy.md). |

A bad PROXY protocol header from a client also makes this exception.
The bundle catches it, closes the connection and writes a `[WARN]` line to the Workerman log.

## Kernel and runtime errors (`KernelException`)

| Type | When | What to do |
|---|---|---|
| `KernelCreationException` | Your application closure does not return a Symfony kernel. | Return a `KernelInterface` object from the closure in your front controller. |
| `InvalidCacheDirectoryException` | The server cannot create the directory of `pid_file`, `log_file` or `stdout_file`. | Give the user of the server write access, or change the path. |
| `CacheWarmupException` | The bundle cannot warm up the cache before the start, or it takes too long. | Read the output above the error. Run `cache:warmup` by hand. Raise `WORKERMAN_CACHE_WARMUP_TIMEOUT` if it is slow. |
| `ConfigurationNotLoadedException` | `start` or `restart` cannot read the configuration, for example because of a wrong `%env()%` value. | Fix the value that the message names. |
| `InvalidStaticRootException` | At `start` or `restart`, a root directory of static files or of `x_sendfile` is missing or not allowed. | Create the directory or fix the path. Then run `cache:clear`. |
| `UnusableRuntimePathException` | You start the server as root, and it cannot use a runtime file safely. | See [Root start and runtime files](security.md#root-start-and-runtime-files). |

## Wrong values (`ValidationException`)

| Type | When | What to do |
|---|---|---|
| `FileUploadValidationException` | The data of an uploaded file has a wrong structure. It is a client error, so the answer is status 400. | Nothing on the server. Check the client if this happens often. |
| `InvalidCacheWarmupTimeoutException` | The cache warmup timeout is not a positive integer. | Fix `WORKERMAN_CACHE_WARMUP_TIMEOUT`. See [Configuration](configuration.md). |
| `InvalidRunOverrideException` | A value of `--listen`, `--processes`, `--max-requests` or `--server` is wrong, or has no effect. | Fix the options. See [Commands](commands.md). |
| `InvalidListenAddressException` | The host or port of `servers[].listen` is wrong, for example a port that is not a number or an IPv6 address without brackets. | Fix the address in the config. See [Configuration](configuration.md). |
| `InvalidMessengerConfigException` | The server finds a problem in `workerman.messenger` when it starts, for example Symfony Messenger is not installed. | Fix the config that the message names. See [Messenger](messenger.md). |
| `InvalidEventLoopException` | `event_loop` has a wrong value, or it is `event` and `ext-event` is not loaded. | Use `auto` or `select`, or install the extension. See [Configuration](configuration.md#event-loop). |

## Middleware errors (`MiddlewareException`)

See [Middlewares](middlewares.md).

| Type | When | What to do |
|---|---|---|
| `InvalidMiddlewareException` | A service in `middlewares` does not implement `MiddlewareInterface`, or `start` or `restart` cannot create it. The build of the container, the start, or an HTTP worker finds this. | Read the reason in the message. Implement the interface, fix the constructor, or remove the service from the list. |
| `StaticFileMiddlewareException` | The root directory of `StaticFilesMiddleware` does not exist when the object is created. A running server does not throw it for a missing directory. | Create the directory or fix the path. |
| `CompressionMiddlewareException` | `CompressionMiddleware` has a wrong argument, or `ext-zlib` is missing. | Fix the argument or install the extension. |

## Scheduler errors (`SchedulerException`)

For a task of the bundle, the scheduler catches these errors.
It writes a log line, skips the task and runs the other tasks.
You catch them only when you create a trigger object in your code.
See [Scheduler](scheduler.md).

| Type | When | What to do |
|---|---|---|
| `InvalidTriggerException` | The schedule is not a valid interval or date. | Fix the schedule. |
| `InvalidCronExpressionException` | The schedule has five or six fields and is not a valid cron expression (`Invalid cron expression "<schedule>"`), or `dragonmantank/cron-expression` is not installed (`Cannot use the cron expression "<schedule>": ...`). Also when you create `CronExpressionTrigger` with a wrong expression. | Fix the expression, or run `composer require dragonmantank/cron-expression`. |

## Worker start errors

| Type | When | What to do |
|---|---|---|
| `WorkerStartException` | An HTTP worker cannot boot the application or create a middleware. It extends `ServerException`. The message holds the class, the reason, the file and the line of the first error, and hides passwords. | Fix the first error. The worker tries again. |

## Other types

| Type | When | What to do |
|---|---|---|
| `MalformedRequestException` | The request has a wrong method, or control characters in the URI or a header. It extends `\InvalidArgumentException`. The answer is status 400. | Nothing on the server. Check the client or the proxy if this happens often. |
| `UnsupportedListenSchemeException` | `listen` uses a scheme that the bundle does not support, for example `ws://`. | Use `http://`, `https://` or `http+unix://`. |
| `NoResponseStrategyException` | No response strategy supports your response. It extends `\LogicException`. The answer is status 500. | Add a strategy. See [Extending](extending.md). |
| `SfxExtractionException` | `build:bin` cannot find the SFX file in the downloaded zip archive. It extends `\RuntimeException`. | Check `--sfx-url`, or give a local file with `--sfx-file`. See [Build and packaging](build-packaging.md). |
| `StreamAbortedException` | **Internal.** The bundle stops a stream callback after the connection is cut. It extends `\Error`. | Do not catch it. See [Streamed responses](http-server.md#files-and-streamed-responses). |

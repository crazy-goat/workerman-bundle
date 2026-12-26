# Migration from php-fpm

This page shows what changes when your application moves from php-fpm to this bundle.
Each topic links to the page that has the details.

With php-fpm, PHP starts with an empty memory for each request.
With this bundle, a worker starts your application one time and then handles many requests.
A worker is a child process that handles requests.
The workers run the PHP command line (CLI), and one worker handles one request at a time.

## Checklist

- No code keeps data of one request for the next one (see [state](#state-between-requests)).
- No code reads `$_GET`, `$_POST`, `$_COOKIE`, `$_FILES`, `$_SESSION` or request data from `$_SERVER` (see [superglobals](#superglobals)).
- No code uses `echo`, `header()`, `setcookie()`, `exit` or `die` to make a response (see [output](#output-headers-and-cookies)).
- You checked the limits, because some `php.ini` and pool settings have no effect (see [limits](#limits-timeouts-and-memory)).
- The CLI `php.ini` has the settings and extensions that you need (see [php.ini](#phpini-and-opcache)).
- Your deploy script restarts or reloads the server (see [deploy](#deploy)).
- The web server uses HTTP and not FastCGI (see [web server](#the-web-server-in-front)).

## State between requests

The kernel, the services, static properties and global variables stay in memory.
After each request, the bundle calls the Symfony services resetter.
It resets only the services that implement `ResetInterface` or have the `kernel.reset` tag.
It does not reset static properties or global variables.
A change of the PHP process also stays, for example `ini_set()`, `setlocale()` or `date_default_timezone_set()`.

```php
final class CurrentShop implements \Symfony\Contracts\Service\ResetInterface
{
    private ?string $name = null;

    public function reset(): void
    {
        $this->name = null;
    }
}
```

- To find risky services, run `bin/console workerman:debug:state` in debug mode. See [Troubleshooting](troubleshooting.md#symfony-container-reuse-and-service-state-pollution).
- To replace workers from time to time, use a [reload strategy](reload-strategies.md), for example `max_requests` or `ttl`.
- To share data between workers, see [Share data between workers](troubleshooting.md#share-data-between-workers).

## Superglobals

The bundle makes the Symfony `Request` from the data of the connection.
It does not fill the PHP superglobals for a request.

| php-fpm code | Use this |
|--------------|----------|
| `$_GET['a']` | `$request->query->get('a')` |
| `$_POST['a']` | `$request->request->get('a')` |
| `$_COOKIE['a']` | `$request->cookies->get('a')` |
| `$_FILES['a']` | `$request->files->get('a')` |
| `$_SERVER['HTTP_HOST']` | `$request->getHost()` |
| `file_get_contents('php://input')` | `$request->getContent()` |
| `Request::createFromGlobals()` | The `Request` of the controller, or `RequestStack` |

`$_SERVER` and `$_ENV` still hold the environment variables of the server process.
`$request->server` has no `SCRIPT_NAME`, `SCRIPT_FILENAME`, `DOCUMENT_ROOT` or `PHP_SELF`.
Variables that your web server set with `fastcgi_param` do not exist.
Send such a value as a request header.
The bundle drops headers that have an underscore in their name (see [Security](security.md#header-names-containing-underscores)).

The `workerman:server` command does not run `public/index.php`.
Move code that you added to that file, for example to your kernel or a listener.

## Output, headers and cookies

Make each response with a Symfony `Response` object.

```php
$response = new Response('Hello');
$response->headers->set('X-App', 'shop');
$response->headers->setCookie(Cookie::create('theme', 'dark'));
```

- `echo` and `print` do not send data to the client. The text goes to the terminal, or to `stdout_file` in daemon mode. Inside the callback of a `StreamedResponse`, `echo` works.
- `header()`, `setcookie()` and `http_response_code()` do not change the response.
- After the first output of a worker, PHP says that the headers are sent. A native Symfony session then fails to start, and the request gets a `500`.
- A warning that PHP prints is output too. Set `display_errors = 0` in the CLI `php.ini` in production.

The function `fastcgi_finish_request()` does not exist.
The bundle sends the response first and then runs `kernel.terminate`.
The worker takes no other request until `kernel.terminate` ends.
Use [Messenger](messenger.md) for slow work.

## exit, die and fatal errors

`exit` and `die` end the whole worker.
`dd()` calls `exit`, so it does the same.
The client gets no response.
The master process starts a new worker.
Return a `Response` or throw an exception.

```php
throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException('No such order.');
```

A fatal error, for example "Allowed memory size exhausted", also ends the worker without a response.
An uncaught exception gives a `500` response.
By default, the worker then reloads (see [the `exception` strategy](reload-strategies.md#exception)).

## Sessions

Use the Symfony session.
The default session storage of Symfony works, and each client gets its own session.

```php
$session = $request->getSession();
$session->set('cart', $cart);
```

Do not use `session_start()` or `$_SESSION` yourself.
PHP sends no session cookie from a worker, so the next request does not find the data.
Do not write output, or a new session can fail (see [output](#output-headers-and-cookies)).
See [Sessions in a long-running worker](troubleshooting.md#sessions-in-a-long-running-worker).

## File uploads

Read uploaded files from `$request->files` and move them with `move()`.

```php
$file = $request->files->get('avatar');
if ($file !== null && $file->isValid()) {
    $file->move($targetDirectory, 'avatar.png');
}
```

- `$_FILES` stays empty. `is_uploaded_file()` and `move_uploaded_file()` return `false`.
- The temporary files do not exist after the request. Move each file that you want to keep.
- `upload_max_filesize`, `post_max_size` and `max_file_uploads` have no effect. The limit is the size of the whole request: `max_package_size` (default 10485760 bytes, 10 MB) or `body_size_cap` of a server. A larger request gets a `413`.

## Limits, timeouts and memory

| php-fpm | This bundle | Default |
|---------|-------------|---------|
| `pm.max_children` | [`servers[].processes`](configuration.md#servers) | 2 × the number of CPU cores |
| `pm.max_requests` | [`max_requests` strategy](reload-strategies.md#max_requests) | off; `requests` is `1000` |
| `request_terminate_timeout`, `max_execution_time` | [`servers[].max_execution_time`](configuration.md#max-execution-time) | `0` seconds, no limit |
| `post_max_size`, `client_max_body_size` for PHP | [`max_package_size`](configuration.md#top-level-keys) | 10485760 bytes |
| `memory_limit` | `memory_limit` of the CLI `php.ini` | it is for the whole life of a worker |

- The CLI sets the PHP `max_execution_time` to `0`. Set `servers[].max_execution_time` to have a limit.
- `memory_limit` counts the memory of all requests that a worker handled. Turn on the [`memory` strategy](reload-strategies.md#memory) to replace a worker before it reaches the limit.
- `max_input_vars` still works for form data.
- A slow call blocks its worker. See [Blocking IO](troubleshooting.md#blocking-io-on-the-event-loop).

```yaml
workerman:
  servers:
    - name: web
      listen: http://127.0.0.1:8080
      processes: 8
      max_execution_time: 30
  reload_strategy:
    max_requests:
      active: true
    memory:
      active: true
```

## php.ini and OPcache

The workers use the `php.ini` of the CLI, not the one of php-fpm.
Run `php --ini` to find the files.
Pool settings such as `php_value` and `.user.ini` files have no effect.
Check that the CLI loads your extensions.

OPcache is off for the CLI by default.
Turn it on:

```ini
opcache.enable=1
opcache.enable_cli=1
```

See [OPcache](deployment.md#opcache).

## Deploy

With php-fpm, new code can be active without a command.
Here the workers keep the old code until you replace them.

| What changed | What to run |
|--------------|-------------|
| Code inside methods, changed in place | `bin/console workerman:server reload` |
| Config, services, routes, or a new release directory | `restart` |

See the [deploy script](deployment.md#deploy-script) for the full rules, also for `cache:clear`.
See [Restart without downtime](deployment.md#restart-without-downtime) for a restart that keeps the server online.
Run the server with [systemd or Docker](deployment.md).
On your computer, use [`file_monitor`](reload-strategies.md#file_monitor) (see [Development](development.md)).

A change in a `.env` file needs a `restart` in production.
See [Changes in `.env` files](reload-strategies.md#changes-in-env-files).

## Database connections

A connection now stays open for many requests.
The database server can close it while it waits.
A transaction that one request leaves open would also stay open.

With `doctrine/doctrine-bundle`, the bundle [checks the connections and rolls back open transactions](configuration.md#doctrine).
It does this for Doctrine DBAL connections in HTTP requests only.
Check other connections, for example a `PDO` or Redis client that you make, in your code.
See [Database connections going stale](troubleshooting.md#database-connections-going-stale).

## The web server in front

php-fpm speaks FastCGI.
This server speaks HTTP, so nginx uses `proxy_pass` and not `fastcgi_pass`.
You can also run the server without a web server in front.

- The server does not run PHP files of `public/`. Each request goes to Symfony, unless a middleware answers it.
- Let the web server send static files, or use the [static files middleware](middlewares.md#static-files-middleware).
- Behind a proxy, set the [trusted proxies](reverse-proxy.md#trusted-proxies). Without them, the client IP and the scheme are those of the proxy.

See [Reverse proxy](reverse-proxy.md) for full nginx and Caddy examples.

## Scheduled jobs and queue workers

Your cron jobs that run `bin/console` still work.
The server can also run them for you:

| Job | Page |
|-----|------|
| A command or method on a plan | [Scheduler](scheduler.md) |
| A process that runs all the time | [Supervisor](supervisor.md) |
| `messenger:consume` and Symfony Scheduler | [Messenger](messenger.md) |

## After the move

- Read the logs: [Logging and monitoring](logging-monitoring.md) and [Access log](access-log.md).
- Add a [health check](health-check.md).
- With Sentry, see [the Sentry integration](configuration.md#sentry).

```bash
bin/console workerman:server status
```

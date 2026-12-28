# Middlewares

A middleware is a small class that runs for every HTTP request.
It can look at the request before the Symfony controller runs.
It can also change the response before the server sends it.
Use middlewares for things like login checks, logging and static files.

## Write a middleware

A middleware is a service that implements `CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface`.
The method `__invoke` gets the request and a `$next` callable.
Call `$next($request)` to run the next layer and get its response.
Do not call `$next` if you want to answer the request yourself.

```php
<?php

use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
use Workerman\Protocols\Http\Response;

final readonly class MyMiddleware implements MiddlewareInterface
{
    public function __invoke(Request $request, callable $next): Response
    {
        // Before the controller: look at the request or change it.
        if ($request->header('X-Custom') === null) {
            return new Response(400);
        }

        $response = $next($request);

        // After the controller: look at the response or change it.
        $response->header('X-Processed-By', 'MyMiddleware');

        return $response;
    }
}
```

The request is a `CrazyGoat\WorkermanBundle\Http\Request`.
It extends the Workerman request.
The response is a Workerman response, not a Symfony response.

> **Note:** A middleware cannot change a streamed response (a Symfony `StreamedResponse`).
> The server sends it while the controller layer runs, so it is already gone when `$next()` returns.
> A header that you add to it is not sent.

To change a request header, use `$request->setHeader($name, $value)`.
The method changes the request itself.
The old name `withHeader()` still works, but it is deprecated.
Be careful with the `X-Forwarded-*` headers.
Read [Middleware header re-injection](security.md#middleware-header-re-injection-trusted-proxy-bypass) first.

## Register a middleware

First, make the class a service.
The service can be private.
The bundle makes the services of the `middlewares` lists public when it builds the container.
If a service ID does not exist, the build fails with a clear message.
Then write its service ID in the `middlewares` list of a server.

```yaml
# config/services.yaml
services:
  App\Middleware\MyMiddleware:
```

```yaml
# config/packages/workerman.yaml
workerman:
  servers:
    - name: 'Symfony webserver'
      listen: http://127.0.0.1:8080
      processes: 4
      middlewares:
        - App\Middleware\MyMiddleware
```

Each server has its own list.
A middleware in one server does not run in another server.

### The check of the middlewares

The build of the container fails if a service in a `middlewares` list does not implement `MiddlewareInterface`.
The build cannot check a service that a factory creates, because the class is not known.

`start` and `restart` also create each middleware one time, in a separate process.
If a constructor throws, the command stops with one error that names the service, the server and the reason.
`restart` does this check before it stops the old server, so the old server continues.
The check also runs when the config cache is fresh.
It runs as the `user` and `group` of the workers.

`restart --zero-downtime` does not run this check. The new workers report the error, and the old server continues.

The check boots the application, one time for each `start` or `restart`.
When a warm-up of the config cache runs, one process does both.
The check has the time limit of `cache_warmup_timeout` (30 seconds by default).
`WORKERMAN_CACHE_WARMUP_TIMEOUT` replaces it. A slow boot of the application needs a higher value.

A middleware that connects to a service in its constructor stops `start` when that service is down.
Do one of these:

- Connect at the first request, not in the constructor. This is the better choice.
- Let your service manager start the server again. See [A dependency that starts later](deployment.md#a-dependency-that-starts-later).

`reload` does not run the check.
A worker that cannot create a middleware writes the class, the reason, the file and the line to `log_file`.
Then it tries again.
The wait is 1 second, then 2, 4 and so on, up to `restart.max_delay`.
The wait starts at `restart.delay` when you set it.
The workers recover without a restart when the cause is gone.
If the worker cannot save its restart state in the directory of `pid_file`, each wait is 5 seconds.

The messages hide passwords: in a URL, and after names such as `password`, `secret`, `token` or `api_key`.
This cannot find every form. Do not put secrets into the message of an exception.

## Order of middlewares

The middlewares run in the order of the `middlewares` list.
The first middleware is the outermost layer.
It sees the request first and the response last.

```
Request -> Middleware 1 -> Middleware 2 -> ... -> Symfony controller -> ... -> Middleware 2 -> Middleware 1 -> Response
```

Put checks like login and rate limits first.
Then they run before the other layers and before the controller.

The deprecated `serve_files` and `root_dir` options also add a static files layer.
This layer is always the last one, so it is the innermost layer.
Your own middlewares run before it.
They can block a static file, add a header to it or log it.
The order does not depend on how you write the config.
A static files middleware that you register yourself in the list works like any other middleware.

## Static files middleware

`CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware` serves files from a directory.
It replaces the deprecated `serve_files` and `root_dir` options.

```yaml
# config/services.yaml
services:
  workerman.middleware.static_files:
    class: CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware
    arguments:
      $rootDirectory: '%kernel.project_dir%/public'
```

```yaml
# config/packages/workerman.yaml
workerman:
  servers:
    - name: 'Symfony webserver'
      listen: http://127.0.0.1:8080
      processes: 4
      middlewares:
        - workerman.middleware.static_files
```

The constructor has four arguments:

| Argument | Type | Default | What it does |
|----------|------|---------|--------------|
| `$rootDirectory` | string | required | The directory with the public files. It must exist at start. It must not be empty or `/`. Read [The check of the root directory](#the-check-of-the-root-directory). |
| `$allowedExtensions` | list of strings | `[]` | Only files with these extensions are served. An empty list allows all extensions, except the blocked files. |
| `$followSymlinks` | bool | `false` | When `false`, a file that you reach through a symbolic link is not served. |
| `$precompressed` | list of strings | `[]` | Pre-compressed encodings to serve when the client advertises them via `Accept-Encoding`, in preference order. Supported values are `br` and `gzip`; unknown values are ignored. An empty list serves the plain file for every request. |

### The check of the root directory

The server does a check of the root directory before it starts.
It does this check for this middleware and for the `root_dir` of a server with `serve_files`.

- If a directory is empty or `/`, or leads to `/`, `start` and `restart` show one error message and stop with a non-zero exit code.
- If a directory is missing, `start` and `restart` show one error message and stop with a non-zero exit code.
- A path with an `%env()%` value and a middleware from a factory get the same check. The server creates each middleware of the `middlewares` list before the workers start.
- The server does not do the check for a `phar://` path.

### A root directory that disappears

The server keeps running when a root directory disappears after the start.

- A worker starts and reloads without the directory.
- A static file request then goes to the next layer. Your application gives the 404 answer, and dynamic routes work as before.
- Each worker writes one line to the log file when the directory is missing. It writes one more line when the directory is back.
- When the directory is back, the worker serves the files again. A restart is not necessary.
- The server trusts the configured path. If you replace a root directory with a symbolic link while the server runs, the worker follows the link on the next request.
- If the root was a symbolic link when the worker resolved it, the worker keeps the target directory. It reads the link again when that directory is gone, or after a reload.
- A root that leads to `/` is not used.
- A directory that appears and disappears often gives at most two log lines per worker in 60 seconds. A later request logs the last state.
- If you changed the path in the configuration, restart the server.

`restart --zero-downtime` keeps the old server when a root directory is missing.

The server also does the check for a lazy middleware of the `middlewares` list.
It creates the real object at start and in each worker, so `lazy` has no effect for these middlewares.
A class that is `final` needs `lazy: CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface` before PHP 8.4 or Symfony 7.3.

The check does not reach a lazy middleware inside another object, for example behind a decorator. It also does not reach a middleware that your code creates during a request.

### Pre-compressed static files

Build tools (Vite, Webpack) can write `app.js.br` and `app.js.gz` next to `app.js`.
With `$precompressed`, the middleware sends the compressed file instead of the plain file.
It does this when the client accepts the encoding.
`Accept-Encoding: *` accepts each encoding that the header does not name:

```yaml
# config/services.yaml
services:
  workerman.middleware.static_files:
    class: CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware
    arguments:
      $rootDirectory: '%kernel.project_dir%/public'
      $precompressed: ['br', 'gzip']
```

Example: a request for `/build/app.js` has `Accept-Encoding: br, gzip`.
The middleware checks your encodings in order and sends `app.js.br` with `Content-Encoding: br`.
The `Content-Type` comes from the original file name (`application/javascript` for `.js`).
Each encoding has its own `ETag`.
While the option is on, every response has `Vary: Accept-Encoding`.
The middleware sends the plain file when the client accepts none of your encodings.
It also sends the plain file when the compressed file does not exist.

The middleware sends a compressed file only when the plain file exists and passes all checks.
`$allowedExtensions` applies to the name of the plain file, so `br` and `gz` are not necessary in the list.
The denylist applies to the plain file and to the compressed file.
A request for `/build/app.js.br` still needs `br` in the list, when the list is not empty.

With `$followSymlinks: true`, a compressed file can be a symlink.
Then the denylist and the allowlist apply to the target.
The target passes the allowlist when its name passes with or without the final `.br` or `.gz`.
For example, with `['js']` the link `app.js.br` can point to `app.3f2a.js.br`, but not to `data.bin`.
If the target does not pass, the middleware sends the plain file.

The `static_files` key of a server does not work for a middleware that you register as a service.
It only works for the deprecated `serve_files` and `root_dir` options.
Always use the constructor arguments.
Read [Static files protection](security.md#static-files-protection) for the list of blocked files and for safe settings.

### What the middleware does with a request

1. If the method is not `GET` or `HEAD` (for example `POST`, `PUT` or `DELETE`), the middleware calls `$next`. It never sends a file for these methods.
2. If `$allowedExtensions` is set and the path ends with another extension, the answer is 404.
3. If the path is not a file in the root directory, the middleware calls `$next`. The next layer can be your controller. A path outside of the root directory is never served.
4. If the file is blocked (for example a dotfile or a `.php` file), the answer is 404. It is the same answer as for a file that does not exist.
5. If the request headers say that the client has the newest file, the answer is 304 with no body.
6. Otherwise the answer to `GET` is 200 with the file, or 206 or 416 for a [`Range` request](#range-requests).
   The answer to `HEAD` is 200 with the same headers and the `Content-Length` of the file, but with no body.

### Headers of a static file

A 200 or 206 answer has these headers:

| Header | Value |
|--------|-------|
| `Last-Modified` | The time of the last change of the file, in GMT. |
| `ETag` | A quoted value made from the change time, the size and a keyed hash of the path of the file. |
| `Cache-Control` | `public, max-age=3600, must-revalidate` |
| `Vary` | `Accept-Encoding`, only when `$precompressed` is not empty. |
| `Accept-Ranges` | `bytes`. See [Range requests](#range-requests). |
| `Content-Encoding` | `br` or `gzip`, only for a pre-compressed file. |

The client can keep the file for one hour.
After that, the client asks again with `If-None-Match` or `If-Modified-Since`.
The answer is 304 when:

- `If-None-Match` is `*`, or one of its entity tags is the `ETag` of the file. A list and several header lines are fine. A `W/` prefix has no effect.
- There is no `If-None-Match`, and the `If-Modified-Since` date is the same as or later than the change time of the file.

The rules follow RFC 9110:

- When the request has `If-None-Match`, the middleware ignores `If-Modified-Since`. This is also true for an empty or wrong value.
- An entity tag without quotes does not match.
- The middleware ignores an `If-Modified-Since` value that is not a correct HTTP date, for example `tomorrow` or a date with the wrong weekday.

A 304 answer has the same `ETag`, `Last-Modified`, `Cache-Control` and `Vary` as the 200 answer.
It has no `Content-Type` and no `Content-Length`.
Each pre-compressed file has its own `ETag`.

The `ETag` does not use the inode. Two servers with the same file, path, size, change time and `kernel.secret` give the same `ETag`.
The key of the hash is `kernel.secret`, so set `APP_SECRET` to a long random value.
With an empty secret, the hash has no key.
A client cannot read the path from the `ETag`, but it can compute the hash of a guessed path and compare.
A file with new content, but with the same size and the same change time, keeps its `ETag`.

### Range requests

A client can ask for a part of a file with the `Range` header.
So it can continue a stopped download, or seek in a video.
The answers to `GET` and `HEAD` have `Accept-Ranges: bytes`.

The middleware supports one range: `bytes=0-3`, `bytes=4-` or `bytes=-4`.

| Request | Answer to `GET` |
|---------|-----------------|
| One correct range | 206 with these bytes and `Content-Range`. |
| A range that starts after the end of the file, or `bytes=-0` | 416 with `Content-Range: bytes */<size>`. |
| A wrong value, another unit, or more than one range | 200 with the whole file. |

An empty file has no bytes, so the answer to `bytes=-4` for it is 200 with the empty file. Another range gives 416.

`If-Range` uses a strong comparison.
The value must be equal to the `ETag` or to the `Last-Modified` value of the file.
A tag with `W/` never matches.
If the value does not match, the answer is 200 with the whole file.

The server checks `If-None-Match` and `If-Modified-Since` first, so a 304 answer stays 304.
`HEAD` ignores `Range`.

With `$precompressed`, the range applies to the bytes of the file that the server sends, for example `app.js.br`.
In this case `If-Range` works only with an `ETag`, not with a date.
A compressed file and its plain file can have the same change time.

The middleware remembers the result of the path lookup for a short time.
The time is 60 seconds for a file and 5 seconds for a missing file.
A new file can need a few seconds to show up.
The cache is per worker.

## Compression middleware

`CrazyGoat\WorkermanBundle\Middleware\CompressionMiddleware` compresses response bodies with gzip.
It is off by default. It needs the PHP extension `ext-zlib`.

If a reverse proxy is in front of the server, let the proxy compress and do not use this middleware.
The proxy does this work outside of the PHP workers. See [Reverse proxy](reverse-proxy.md#compression).
Use the middleware when clients connect to the server without such a proxy.

> **Security:** compression can leak secrets (the BREACH attack).
> Read [Compression and BREACH](security.md#compression-and-breach) before you enable it.

```yaml
# config/services.yaml
services:
  CrazyGoat\WorkermanBundle\Middleware\CompressionMiddleware:
    arguments:
      $minSize: 1024
      $level: 6
      $types: ['text/html', 'application/json', 'text/css', 'application/javascript']
```

```yaml
# config/packages/workerman.yaml
workerman:
  servers:
    - name: 'Symfony webserver'
      listen: http://127.0.0.1:8080
      processes: 4
      middlewares:
        - CrazyGoat\WorkermanBundle\Middleware\CompressionMiddleware
```

Put it first in the list. Then it sees the final response of all other layers.

| Argument | Type | Default | What it does |
|----------|------|---------|--------------|
| `$minSize` | int | `1024` | Only a body with more bytes than this is compressed. 0 or more. |
| `$level` | int | `6` | The gzip level, from 1 (fast) to 9 (small). |
| `$types` | list of strings | `text/html`, `text/plain`, `text/css`, `text/xml`, `text/javascript`, `application/javascript`, `application/json`, `application/xml`, `image/svg+xml` | The media types to compress. Letter case and parameters such as `charset` of the response do not matter. Wildcards are not supported. Your list replaces the default list. |

A wrong argument gives an error that names it, when the server creates the middleware.

A response gets gzip when all of these are true:

- `Accept-Encoding` of the request allows `gzip` or `*`, with a q-value above 0. The q-value of `identity`, if the client sends one, is not higher.
- The method is not `HEAD`, and the status is not 204, 206 or 304.
- The media type is in `$types`. A response without a `Content-Type` counts as `text/html`.
- The body is bigger than `$minSize`.
- The response has no `Content-Encoding`, `Content-Range`, `Transfer-Encoding` or `Cache-Control: no-transform`.

The middleware never compresses:

- A file response: a static file or a `BinaryFileResponse`. For static files, use [pre-compressed files](#pre-compressed-static-files).
- A `StreamedResponse` (see the note in [Write a middleware](#write-a-middleware)).
- `text/event-stream`, also when you add it to `$types`.

A `BinaryFileResponse` that holds its data in an `SplTempFileObject` is not a file response for the middleware.
It is a normal body, so the rules above apply.

Headers that the middleware changes:

- A compressed response gets `Content-Encoding: gzip` and the `Content-Length` of the compressed body.
- A response with a listed media type gets `Accept-Encoding` in `Vary`, also when it stays uncompressed. A cache then keeps the two variants apart.
- A strong `ETag` of a compressed response becomes weak (`W/"..."`).
  `Response::isNotModified()` of Symfony accepts the weak value. Your own code must compare `If-None-Match` in the weak way too.
  A 304 answer to a client that has the weak value also has the weak value.
  The middleware does not change a 304 answer of a static file.
  `If-Match` needs a strong value, so a weak `ETag` never matches it. If you use the `ETag` with `If-Match` (optimistic locking), send `Cache-Control: no-transform` with such a response.

The compression uses CPU in the worker. A worker handles one request at a time, so a very big body delays the next requests.

## Move from serve_files and root_dir

The options `serve_files`, `root_dir` and `static_files` of a server are deprecated.
To move to the middleware:

1. Register `StaticFilesMiddleware` as a service. Use the value of `root_dir` as `$rootDirectory`.
2. Use the value of `static_files.allowed_extensions` as `$allowedExtensions`.
3. Add the service ID to the `middlewares` list of the server.
4. Remove `serve_files`, `root_dir` and `static_files` from the server.

If you keep both, the static files layer from the old options runs after your middlewares.
See [UPGRADE.md](../UPGRADE.md) for the deprecation list.

## See also

- [HTTP server](http-server.md): listen, workers, limits and streamed responses.
- [Configuration reference](configuration.md): every config key.
- [Security](security.md): static files protection and header rules.

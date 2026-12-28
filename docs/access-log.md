# Access log

A server can write one line for each request.
The option is off by default. When it is off, the server does not build or write a line. `access_log: false` also turns it off.

```yaml
# config/packages/workerman.yaml
workerman:
  servers:
    - name: web
      listen: http://127.0.0.1:8080
      processes: 4
      access_log: '%kernel.logs_dir%/access.log'
      health_check: /_health
```

The long form has one more key:

```yaml
# config/packages/workerman.yaml
workerman:
  servers:
    - name: web
      listen: http://127.0.0.1:8080
      health_check: /_health
      access_log:
        path: '%kernel.logs_dir%/access.log'
        health_checks: false
```

`health_checks: false` leaves out the requests that the [health check](health-check.md) answers.
A route of your own, for example `/health`, is always in the log.

## The line

```text
2026-10-03T18:12:15+00:00 203.0.113.7 "GET /products/5" 200 5123 12.408
```

The fields, in order:

1. The time when the server wrote the line.
2. The address of the client.
3. The method and the path, in quotes.
4. The status.
5. The bytes of the response body.
6. The milliseconds from the start of the request until the response was given to the connection.
7. The [request ID](request-id.md), only for a server with `request_id: true`.

### What is not in the line

The line has no query string, no header values, no cookies and no body.
A secret in the path itself, for example `/reset/TOKEN`, is in the log. Protect the file.

A byte of the path that is not a printable ASCII character is written as `\xHH`.
`"` and `\` are written in the same way.
So a client cannot start a second line or send control characters to your terminal.
The server cuts a path after 2048 characters.

### Client address

The address follows [`trusted_proxies`](reverse-proxy.md#trusted-proxies) of Symfony.
The server uses the same rules as `Request::getClientIp()`, with your `trusted_headers`.
`X-Forwarded-For` and `Forwarded` count only when the peer is a trusted proxy.
If the two headers conflict, the line has the peer address.

With the [PROXY protocol](http-server.md#proxy-protocol), the peer is the address from the PROXY header.
On a [Unix socket](reverse-proxy.md#client-address-on-a-unix-socket), the peer is `127.0.0.1`.
A middleware that changes these request headers also changes the address in the log.

### Status, bytes and time

| Response | Status and bytes |
|----------|------------------|
| Normal response | The status and the length of the body that the server sends. With the compression middleware, the compressed length. |
| File response or static file | The length of the file, or of the range. |
| `StreamedResponse` | The bytes of the content, without the chunk frames. A stream that fails after its start keeps the status that was sent, for example 200. |
| `HEAD` answer of a controller or a static file, and 304 | 0 bytes. |
| Exception in your app | The status that your app or the server sends, for example 500. |
| Trusted host check | 400. |

The bytes and the status are what the server **gave to the connection**, not what the client received.
If the client goes away, the line still has the full length of the response.

The time ends before `kernel.terminate`.
For a big file (2 MB or more) and for a slow client, the time does not include the transfer.
The time of a `StreamedResponse` includes your callback.

Pipelined requests on one connection get one line each.

These requests have no line:

- Requests that Workerman rejects before your app, for example a wrong request line (400) or a body that is too big (413).
- Connections that the PROXY protocol check closes.
- A request that ends the worker, for example with `exit()` or a fatal error.
- A request that the [`max_execution_time`](configuration.md#max-execution-time) limit stops. The limit writes its own line to `log_file`.

## Where the log goes

`path` is a file. The server makes the directory if it does not exist.
A new file gets mode 0640, or a narrower one.
The worker writes it, so the `user` of the server needs write permission.

The server can also write to `php://stdout` or `php://stderr`, for example in a container.
Use this only in the foreground (`start` without `-d`).

Each worker writes the whole line with one append. The workers can share a file.

### Under load

The write is a normal, blocking write in the worker, after the response.
The server opens the file for each line.
So you can measure the cost of the log when your requests are very short.
We did one test on macOS with 4 workers and an almost empty response.
The server answered 26,000 requests per second without the log and 14,000 with it.
This is about 0.13 ms for each request.
A slow disk, a network file system or a full pipe stops the worker until the write ends.
With `php://stdout`, a reader that does not read, for example a stuck log collector, blocks all workers.

If the server cannot write the log, the requests still work.
Each worker writes one warning to `log_file`.

### Rotation

The server opens the file for each line.
So you can rename or delete it, and the next line makes a new file. No signal or reload is needed.
Use `logrotate` without `copytruncate`, which can lose lines:

```text
/var/www/myapp/current/var/log/access.log {
    daily
    rotate 14
    compress
    delaycompress
    missingok
    notifempty
    nocreate
}
```

If you also use the block with `*.log` from [Logging and monitoring](logging-monitoring.md), put the access log into a different directory. `logrotate` does not accept a file in two blocks.
[`log_file_max_size`](configuration.md#log-file-size) applies only to `log_file`, not to the access log.
The server never cuts the access log.

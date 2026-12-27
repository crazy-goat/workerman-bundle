# HTTP server

Each entry in `workerman.servers` is one HTTP server.
It has one listening socket and some worker processes.
A worker is a child process that handles requests.
This page tells what a server does with a request.
The config keys are in the [configuration reference](configuration.md#servers).

## Listen address

`listen` is required.
A server without `listen` does not start.
Use `http://` or `https://`, for example `http://0.0.0.0:80`.
The server does not support WebSocket listeners (`ws://`, `wss://`) yet. It rejects them at start.
The reasons are in [WebSocket support](websocket.md).

For `https://` you also need `local_cert` and `local_pk`.
The bundle checks both files before the start.
Read [SSL certificate and key validation](security.md#ssl-certificate-and-key-validation).

```yaml
# config/packages/workerman.yaml
workerman:
  servers:
    - name: 'Web'
      listen: 'http://0.0.0.0:80'
      processes: 4
      reuse_port: true
```

## Workers

`processes` is the number of workers of the server.
If you leave it out, the bundle starts the number of CPUs times 2.
In a container it uses the CPU limit, not the CPUs of the host.
Each worker has its own Symfony kernel.
The kernel is booted once, when the worker starts.
It is reused for all requests of this worker.
After each request the bundle resets the services that need it.

`reuse_port: true` lets each worker open the listening port itself.
The system then spreads new connections between the workers.
The default is `false`: the workers share one socket.

When a worker is too big or too old, it is restarted.
Read about this in [reload strategies](reload-strategies.md).

## The way of a request

1. The request goes through the [middlewares](middlewares.md).
2. The last layer is the Symfony controller. It turns the request into a Symfony request and calls the kernel.
3. The server sends the response.
4. The kernel finishes the request (the `kernel.terminate` event).
5. The connection is closed if it has to be closed. Then the reload strategy can ask for a reload.

## Errors

If something throws an error while the server handles a request, the client gets an error page.
The worker keeps running.

| Answer | When |
|--------|------|
| 400 `Bad Request` | The request is bad, for example a header with control bytes, a broken upload or a wrong method. |
| 500 `Internal Server Error` | Everything else, for example an error in a middleware. |

The 500 error is written to the log.
The 400 error is only written to the debug log, so that nobody can fill the log.

## Limits and timeouts

| Key | What it does |
|-----|--------------|
| `max_package_size` | The maximum size of one request. The default is 10 MB. |
| `servers[].body_size_cap` | The maximum size of one request for this server. It replaces `max_package_size`. |
| `connection_timeout` | The maximum time to wait for a complete request. The default is 120 seconds. |
| `keepalive_timeout` | The maximum time that an idle keep-alive connection stays open. The default is 30 seconds. |
| `servers[].max_execution_time` | The maximum time for one request. It is off by default. See [Max execution time](configuration.md#max-execution-time). |

Read the defaults in the [configuration reference](configuration.md#top-level-keys).
Read why they matter in [Connection timeouts](security.md#connection-timeouts-slowloris-protection) and [body_size_cap](security.md#body_size_cap-per-server).

## Keep-alive

The server keeps a connection open after a response, so that the client can send the next request.
The server closes the connection after the response when:

- the request uses HTTP/1.0,
- the request has the header `Connection: close`, or
- the response of the application has the header `Connection: close`.

The response then has the header `Connection: close`.
A file of 2 MB or more is sent in parts. The server closes the connection after the last part.
The server first ends its side of the connection.
For up to 1 second it then reads and discards what the client still sends.
So input that the server did not read does not reset the connection.
The connection closes at once when the client closes its side.
The timeouts still close a connection when the client does not read.
An HTTP/1.0 response that fails after a part of it was sent closes at once: a clean end would look like a complete response.

A timer looks at all connections.
It runs every quarter of the shortest timeout that is not `0`, but not more than once per second.
With the defaults it runs every 7 seconds.
If both timeouts are `0`, there is no timer.
It closes a connection that is idle for too long:

- A connection that has not finished a request is closed after `connection_timeout`.
- A connection that has finished a request is closed after `keepalive_timeout`.

A connection that is still sending a big response is not idle.
It stays open as long as the server can send bytes.
If the server can send no bytes for the timeout, it closes the connection.

A closed connection first sends the rest of its data.
If the server can send no bytes for one more timeout window, it destroys the connection.
This frees the socket, the data and the open file.
If `connection_timeout` and `keepalive_timeout` are both `0`, this never happens.
A client that stops reading can then hold the socket, the data and the open file until the worker stops.
Do not set both timeouts to `0` on a public server.

The server can send more bytes only when the operating system has free space in the socket buffer.
A very slow client can thus lose the end of a large response.
A higher `keepalive_timeout` prevents this.

## Connection limit

`servers[].max_connections` limits the open connections of one worker.
The default is `null`: there is no limit.

```yaml
workerman:
  servers:
    - name: web
      listen: http://0.0.0.0:8080
      processes: 4
      max_connections: 1000
```

The limit is per worker and per server.
This example accepts at most 4 × 1000 connections.
You can use `'%env(int:MAX_CONNECTIONS)%'`; a value below 1 stops the start.

### What a full worker does

A worker with `max_connections` open connections stops the accept.
It accepts again when one of its connections closes.
A worker never has more than `max_connections` connections.

Every open connection counts: a busy one, an idle keep-alive one, and one that has not finished the TLS handshake.
A connection that sends the last data of a response also counts.
A connection that the server closes after a response counts for up to 1 more second, until the client closes its side.
The close frees the slot at once.
If your code replaces the `onClose` callback of a connection, a check that runs each second frees the slot.

The server rejects nothing and sends no response to a client that waits.
The operating system completes the TCP connect and puts the client into the [backlog](#backlog) of the socket.
The client gets an answer only after a worker accepts it.
`connection_timeout` starts at that accept, so set a timeout on your clients and health checks.

### `reuse_port`

With `reuse_port: false` (the default), all workers of a server share one socket.
A worker that is not full takes the waiting client.
A client waits only when all workers are full.

With `reuse_port: true`, each worker has its own socket, and Linux gives each new connection to one of them.
A full worker does not change that choice.
A client that Linux gave to a full worker waits for that worker, also when other workers are free.
Do not use `max_connections` together with `reuse_port: true`, unless such a wait is acceptable.

With `max_requests`, `ttl` and `idle_ttl`, the workers of a server [take turns](reload-strategies.md#one-worker-at-a-time-with-reuse_port) to reload.

Each socket has its own queue of new connections.
On Linux, a worker answers the connections in its queue before a `reload` or a reload strategy ends it.
These responses have `Connection: close`.
Some connections can still be reset:

- A connection that completes between the last check of the queue and the close of the socket.
- All connections in the queue when `max_execution_time` stops the worker, or when the worker crashes.
- A request that does not end within `stop_timeout` at a plain `reload`, or at a reload by a strategy.

`net.ipv4.tcp_migrate_req=1` (Linux 5.14 or newer) lets Linux move such a connection to another worker.
See the [measured result](reload-strategies.md#one-worker-at-a-time-with-reuse_port) for `max_requests`.

### Keep-alive and timeouts

Idle keep-alive connections can hold all slots.
Then new clients wait until `keepalive_timeout` closes an idle connection.
This timer runs each quarter of the shortest timeout, so the wait can be a quarter longer.
If you set `max_connections`, keep `keepalive_timeout` low and do not set it to `0`.
A connection that never sends a complete request holds its slot for `connection_timeout`.

### One client can hold all slots

`max_connections` counts connections, not clients.
One client needs only `max_connections` idle or incomplete connections to block a worker for all other clients.
It can do this again after each timeout.
Without the limit, such connections do not block other clients until the file descriptors end.
Thus the limit makes this attack easier.
Put a limit per client in your proxy or firewall.
The option is off by default.

### File descriptors

Each connection uses one file descriptor.
The worker also needs descriptors for the listening socket, log files, database connections and files that it sends.
Set `max_connections` below `ulimit -n` of the server process.
The difference must hold all other descriptors that your application opens.

At `start` and `restart`, the server writes a warning to `log_file` in these cases:

- `max_connections` is equal to or higher than `ulimit -n`.
- `max_connections` is 1024 or higher and Workerman uses `select()`.

The server still starts. A warning is not a guarantee: `max_connections` can be below the limit and still too high for your application.
When a worker has no free descriptor:

- On Linux, new clients wait in the backlog, and the worker uses 100% of one CPU core.
- On macOS, the client of a new connection sees a closed connection.
- A request on an open connection cannot open a file.
- The server writes nothing about this to the log.

Without the `event` extension, or with [`event_loop: select`](configuration.md#event-loop), Workerman uses `select()`.
`select()` cannot watch a descriptor with the number 1024 or higher.
Open files and database connections also use these numbers.
When the worker watches more than 1024 sockets, it logs `System call select exceeded the maximum number of connections 1024`.
It can then use 100% of one CPU core.
Use the `event` loop, or keep all descriptor numbers below 1024.

A reload or a stop does not change: a full worker stops like any other worker.

## Socket options

`servers[].socket` sets options of the listening socket.
It works with `http://` and `https://`, and `backlog` also works with `http+unix://`.

```yaml
workerman:
  servers:
    - name: web
      listen: http://[::]:8080
      socket:
        backlog: 1024
        ipv6_v6only: false
```

Other options of the PHP socket context are not available.
Restart the server after you change an option.
The options stay when [`--listen`](commands.md#values-for-one-run) replaces the address.

### `backlog`

A new connection waits in a queue until a worker accepts it.
`backlog` is the length of this queue.
When it is not set, Workerman uses 102400.
When the queue is full, a new client must wait or gets an error.
A small queue shows a load balancer earlier that the server is full.

The kernel cuts the value to its own limit, without a message.
On Linux, the limit is `net.core.somaxconn`, often 4096 (128 before Linux 5.4).
On macOS, it is `kern.ipc.somaxconn`.
For a longer queue, raise the limit of the system too.
In a container, the limit of the container counts.

`ss -ltn` shows the length in the `Send-Q` column (`ss -lx` for a Unix socket).
With `reuse_port: false`, all workers of a server share one queue.
With `reuse_port: true`, each worker has its own socket, and each queue has this length.

### `ipv6_v6only`

This option is for an IPv6 address, mostly `[::]`.
`true` accepts only IPv6 clients.
`false` accepts IPv6 and IPv4 clients.
When it is not set, the server does not change the system setting.
You can use `%env()%` for both options; a bad value stops the start.
On Linux, this is `net.ipv6.bindv6only`, and its default accepts both.

A server on an IPv4 address or on a Unix socket ignores the option.
`start` and `restart` then write a warning to the log file.
A host name gets no warning, also when it resolves to IPv4.

With `true`, one server can listen on `0.0.0.0` and another on `[::]` with the same port.

## Send buffer

A connection keeps the data that the client does not take yet.
`max_send_buffer_size` is the limit of this buffer in bytes.

```yaml
workerman:
  max_send_buffer_size: 4194304
```

The default of Workerman is 1048576 (1 MB).
You can only raise it.
The server refuses a lower value, because a stream then fails earlier.

- The limit does not cut a normal response, also when the response is larger.
- A big file waits until the buffer is empty, and then continues.
- The server reads the next request of a connection after it has sent the last response. So a client that sends many requests at once (pipelining) gets each response, in order. See [pipelining](#pipelining).
- A [`StreamedResponse`](#files-and-streamed-responses) cannot wait. When the buffer is full, the server closes the connection and logs a warning. A higher value gives a slow client more time.

A higher value uses more memory for each slow client.
A worker can run out of `memory_limit` with a very high value and many slow clients.

The server sets the value before it starts the workers.
It applies to all connections of the server processes, also to connections that your code opens with Workerman.
If your application sets `TcpConnection::$defaultMaxSendBufferSize` in a worker, its value wins.

### Pipelining

A client can send more requests before it has the first response.
While the send buffer holds data, the server does not read from the connection.
So such a client must read the responses while it sends.

A client that sends a large amount of requests and reads only after that can stall:

1. The buffers of the operating system fill up, and the client cannot send more.
2. The client does not read, so the server cannot send.
3. After [`connection_timeout`](#limits-and-timeouts) without progress, the server closes the connection. See [keep-alive](#keep-alive).

The server does not use more memory while it waits.

A client that reads slowly and sends without end can fill the receive buffer of the connection.
When this buffer is larger than `max_package_size` (or `body_size_cap`), the server ends the connection after the current response.
The client gets no response for the remaining requests, and must send them again.

If your code calls `pauseRecv()` on the connection while it handles a request, the server does not resume the connection for you.
Call `resumeRecv()` after the response is sent, for example in `onBufferDrain`.

## PROXY protocol

A TCP load balancer passes the bytes of the client on, and cannot add `X-Forwarded-For`.
The server then sees only the address of the load balancer.
With the PROXY protocol, the load balancer sends the address of the client in a header before the first request.
The bundle reads version 1 (text) and version 2 (binary) of this header, as the [specification](https://www.haproxy.org/download/2.9/doc/proxy-protocol.txt) describes them.
An HTTP proxy such as nginx or Caddy in `http` mode does not need this option. See [reverse proxy](reverse-proxy.md).

```yaml
# config/packages/workerman.yaml
workerman:
  servers:
    - name: web
      listen: http://0.0.0.0:8080
      proxy_protocol:
        enabled: true
        trusted_sources: ['10.0.0.5', '10.0.1.0/24']
```

With the option on, **each** connection must start with the header.
A client that connects without the load balancer, such as a health check, gets no answer.

`trusted_sources` lists the addresses of your load balancers, as IP addresses or CIDR ranges, IPv4 or IPv6.
It is required: the server does not start with an empty list or with a wrong entry.
An IPv4 entry also matches the IPv4-mapped form (`::ffff:10.0.0.5`) that a `[::]` listener sees.
You can use `'%env(csv:PROXY_SOURCES)%'`.

> **Security:** each host in `trusted_sources` can claim any client address.
> List only your load balancers, keep the range small, and close the port for all other hosts with a firewall.
> A range such as `0.0.0.0/0` lets each client choose its own address.

### HAProxy example

```
defaults
    mode tcp
    timeout connect 5s
    timeout client 60s
    timeout server 60s

frontend web
    bind :80
    default_backend app

backend app
    server app1 10.0.1.20:8080 send-proxy-v2 check
```

Use `send-proxy` instead of `send-proxy-v2` for version 1.
In nginx, the `stream` module sends version 1 with `proxy_protocol on;`.

To test the server without a load balancer, add `127.0.0.1` to `trusted_sources` and add the route from [Check your setup](reverse-proxy.md#check-your-setup).
Then send the header and a request yourself, on the host of the server:

```
printf 'PROXY TCP4 203.0.113.7 127.0.0.1 51234 8080\r\nGET /whoami HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n' | nc 127.0.0.1 8080
```

`client_ip` in the answer must be `203.0.113.7`.
`curl --haproxy-protocol` cannot show this, because it sends your own address in the header.
Remove the entry and the route after the test.

### What the application sees

| Value | Content |
|-------|---------|
| `REMOTE_ADDR`, `REMOTE_PORT`, `getClientIp()` | The client address from the header. |
| `$request->connection->getRemoteIp()` and `getRemotePort()` in a [middleware](middlewares.md) | The same client address. |
| `$request->connection->context->proxyPeerAddress` in a middleware | The address and port of the load balancer, for example `10.0.0.5:51234`. |

`SERVER_NAME` and `SERVER_PORT` stay the address and port of the server. The bundle ignores the destination in the header.
A header with `UNKNOWN` (version 1), or with `LOCAL`, `UNSPEC` or a Unix address (version 2), has no client address.
The application then sees the address of the load balancer.

### With Symfony `trusted_proxies`

Symfony compares `trusted_proxies` with `REMOTE_ADDR`, and this is now the address of the client, not of the load balancer.

- With only a TCP load balancer in front, do not set `trusted_proxies`. The address of the load balancer has no effect there.
- With an HTTP proxy before the load balancer (for example a CDN), list the addresses of that HTTP proxy. Symfony then reads `X-Forwarded-*` only when the header gives such an address.
- Do not use the value `REMOTE_ADDR`. It trusts each client, so each client can send its own `X-Forwarded-For`.

### Scheme and host when you turn the option on

An entry of `trusted_proxies` for your TCP load balancer no longer matches, because `REMOTE_ADDR` is now the client.
Symfony then ignores `X-Forwarded-Proto`, `X-Forwarded-Host` and `X-Forwarded-Port` from it.
Without a new setting, `isSecure()`, generated URLs and secure cookies can change.

- A load balancer that passes the bytes on sends the `Host` header of the client. Check [trusted hosts](reverse-proxy.md#trusted-hosts).
- If the load balancer ends TLS, and only TLS clients can reach it, mark each request as HTTPS:

```php
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;

#[AsEventListener(priority: 4096)]
final class HttpsBehindLoadBalancer
{
    public function __invoke(RequestEvent $event): void
    {
        $event->getRequest()->server->set('HTTPS', 'on');
    }
}
```

The listener applies to all servers of the application. If another server takes plain HTTP, its requests get `HTTPS` too. In this case, check `SERVER_PORT` in the listener.

- If the load balancer is an HTTP proxy that sets `X-Forwarded-*`, do not use `proxy_protocol`. Use [trusted proxies](reverse-proxy.md#trusted-proxies).

### Rules

- The option works only with `http://`. With `https://` or `http+unix://`, the server does not start. The load balancer can end TLS and send plain HTTP with the header.
- The header is read once, before the first request. All requests of a keep-alive connection have the same address. A second header is a bad request (400).
- The server closes a connection at once, without an HTTP answer, when the peer is not trusted or the header is wrong or missing. It writes at most one warning in 10 seconds per worker to the log, with the number of the other closed connections.
- A connection that waits for its header uses a slot of [`max_connections`](#connection-limit). A load balancer sends the header directly after the connect, so only a host in `trusted_sources` can leave it unfinished.
- `connection_timeout` starts when the server accepts the connection, so it closes a connection with an incomplete header. With `connection_timeout: 0`, such a connection can stay open without limit. Do not use `proxy_protocol` with `connection_timeout: 0`; `start` and `restart` write a warning to the log file.
- A very wide range (for example `0.0.0.0/0`, `::/0` or `::ffff:0.0.0.0/96`) is allowed, but each client in it can then choose its address. `start` and `restart` write a warning to the log file.
- A version 2 header can have at most 4096 bytes after its first 16 bytes. The bundle skips the TLV fields, and does not check their checksum.

## Output of the application

An HTTP worker catches the text that your code writes to the PHP output.
This includes `echo`, `print`, `var_dump()` and the warnings that PHP shows with `display_errors`.
The client does not get the text.
Make each response with a `Response` object.

The worker writes one `[WARN]` line for each request with output:

```
[WARN] Server "web": 6 bytes of application output during GET /cart were not sent to the client: hello\n
```

Where the text goes:

| Start mode | Debug mode of the kernel | Result |
|------------|--------------------------|--------|
| Daemon | on or off | The line goes to `log_file`. |
| Foreground | off | The line goes to `log_file` and to the terminal. |
| Foreground | on | The terminal gets a header line and then the text as it is. `log_file` does not get the text. |

- The line has at most 2000 bytes of the text. The text on the terminal in debug mode has at most 64 KiB. Longer text has the mark `[truncated]`.
- Control characters in the line are escaped, so the text cannot add a line to the log.
- The text can hold private data, for example from `var_dump()`. Protect the log file and the terminal output.
- The line names the request that was running. This assumes one request at a time in each worker.

The worker also catches the output of the start of the worker, of `kernel.terminate` listeners, of timers and of shutdown functions.
The line for the output of a timer appears at the next request, or when the worker stops or reloads.
A process that your code forks does not log output.
The output of the callback of a `StreamedResponse` still goes to the client.
The workers keep two output buffers open. So `ob_get_level()` is 2 higher than in a normal CLI script.
The second buffer takes the output when your code closes one buffer too many.
Buffers that your code leaves open are closed at the end of the request.

Task and process workers do not catch output.

### Limits

PHP says that the headers are sent (`headers_sent()` is `true`) after text reaches the standard output.
It stays so until the process ends.
Then a native session cannot start, and the worker sends no Early Hints.
This can still happen in these cases:

- Your code closes all output buffers, for example with `while (ob_get_level() > 0) { ob_end_clean(); }`, and then writes text.
- The server process writes text with PHP output before it starts the workers.

The worker writes one `[WARN]` line when it finds this state. The line names the file that wrote the text.
In the first case, the server replaces the worker after the request, because only a new process can use sessions again.
Code that does this in each request restarts a worker for each request. Remove such code.
In the second case, the server does not replace the worker, because a new worker has the same fault.

A write to `STDOUT`, `php://stdout` or `STDERR` and the output of a child process do not go through the PHP output.
The worker does not catch them, and they do not change `headers_sent()`.
`dump()` of Symfony writes to `php://stdout` in the CLI, so its text goes to the terminal or to `stdout_file`.

## Files and streamed responses

The server sends a Symfony response in the way that fits its type.

- A normal response is sent at once.
- A `BinaryFileResponse` sends the file.
- A `StreamedResponse` is sent in chunks with `Transfer-Encoding: chunked`. Then the memory does not grow with the size of the body. HTTP/1.0 clients get the body without chunks, and the connection is closed after it.
- For a `HEAD` request, the server sends the headers and no body.
- Symfony can remove the body of a file response. Then the server sends no file and does not open it.
  This happens with a `1xx`, `204` or `304` status.
  It also happens with the `X-Sendfile` or `X-Accel-Redirect` hand-off, where the server in front sends the file.
  The hand-off reply keeps the `Content-Length` of the file that `prepare()` set.
  The server does not delete the file of a hand-off, also with `deleteFileAfterSend()`, because the server in front reads the file later.
  Delete such files yourself, for example with a scheduled task.
- A `204` or `304` response has no `Content-Length` and no default `Content-Type`.
  A `304` response keeps a `Content-Length` that the application sets after `prepare()`.
- Each response has a `Date` header. The server adds it when the response has none.
  The `400`, `413` and `431` answers that Workerman sends for a bad request have no `Date`.

### X-Sendfile and X-Accel-Redirect

Some applications and libraries answer with an empty response and an `X-Sendfile` or `X-Accel-Redirect` header.
They expect the web server to send the file.
The bundle can do this. The option is off by default.
Read the [security note](security.md#x-sendfile-and-x-accel-redirect) before you enable it.

```yaml
# config/packages/workerman.yaml
workerman:
    x_sendfile:
        enabled: true
        header: X-Sendfile          # or X-Accel-Redirect
        roots:
            - '%kernel.project_dir%/var/private-files'
```

```php
return new Response('', 200, [
    'X-Sendfile' => $this->projectDir . '/var/private-files/report.pdf',
    'Content-Disposition' => 'attachment; filename="report.pdf"',
]);
```

The value of the header is an absolute path of a file. This is also true for `X-Accel-Redirect`.
An nginx internal URI (for example `/protected/report.pdf`) does not work, because the bundle has no `location` map.
The server uses the value as it is. It does not decode `%XX`.

The server sends the file only if the status of the response is `200`:

- The file replaces the body of the response.
- The headers of the application stay, for example `Content-Disposition`, `Content-Type`, cookies, `Cache-Control` and `ETag`.
- The server sets `Content-Length`, and `Last-Modified` if the application sets none.
- `HEAD`, a single `Range` and `If-Range` work as for a `BinaryFileResponse`.
- Symfony adds `Content-Type: text/html` to a response that has no type. The server replaces a `text/html` type with the type of the file name extension.

With a different status (for example `302`, `304` or `403`), the server removes the header and sends the response of the application.
The server removes `X-Sendfile` and `X-Accel-Redirect` from every response.
Only the header that you set in `header` selects a file.

A `BinaryFileResponse` always sends its own file. The server only removes the two headers from it.
With the option on, `deleteFileAfterSend()` works as usual.

Each worker resolves the `roots` when it starts.
If a root is a symlink (for example `current` in a deployment), move the symlink and then run `reload`.
Until the reload, a worker sends files only from the old target. A worker that starts again for another reason, for example after an exception, uses the new target at once.
If a root does not exist when a worker starts, the server writes an error to the log and answers `404` for its files.

The server answers `404` if the value does not name one readable regular file in one of the `roots`.
It writes a warning with the value to the log. The client does not get the path.

With the option on, the server removes the `X-Sendfile-Type` and `X-Accel-Mapping` headers of each request.
So a `BinaryFileResponse` sends its file itself, also if your application calls `BinaryFileResponse::trustXSendfileTypeHeader()`.
With the option off, the header goes to the client, and a proxy in front of the server can use it.
Without such a proxy, do not let Symfony trust `X-Sendfile-Type`. See [the security note](security.md#binaryfileresponse-and-the-x-sendfile-type-request-header).

`response_chunk_size` is the size of the chunks of a streamed response.
The default is 8192 bytes.
Values below 8192 are raised to 8192.
0 and negative values are rejected.

The server writes the chunks of a streamed response in one step.
A slow client cannot take data in between.
If the send buffer of the connection is full (1 MB, or [`max_send_buffer_size`](#send-buffer)), the server stops the response and closes the connection.
The client then sees a broken chunked body.
The server writes a warning to the log.

The server also stops your callback.
To do this, it throws an error from the output buffer.
The error starts at your `echo`, `print`, `printf()`, `ob_flush()`, `fwrite()` or `fputcsv()` call.
Your `finally` blocks run.
Do not catch this error.
A `catch (\Throwable)` block that continues lets the callback run to the end, and the server drops the output.

The error also stops output from a function that a PHP function calls, for example an `array_map()` callback.

The server cannot safely stop all output.
A function such as `fpassthru()`, `readfile()`, `passthru()` or `stream_copy_to_stream()` first runs to its end.
The same applies to `curl_exec()` when it writes the body itself.
`SplFileObject::fwrite()` on `php://output` also does not stop your callback.
The server drops the output.
Your callback then stops at its next `echo`.
If all the output of your callback is of these kinds, the callback runs to its end.

In two rare cases, a part of a cut body can still reach the standard output of the worker.
The first case is one write that gives more than 4 MB of output through a compression or decompression filter on `php://output`.
The second case is a `curl_exec()` call that writes the body itself and also prints from a progress callback.

A single chunk of 4 MB or more (or of two times `response_chunk_size`, if that is more) does not stop the callback.
A later, smaller chunk stops it.

So do not stream a very big body to a client that can be slow, or send it with a file response.

If your code throws an error in the middle of a streamed response, the headers are already sent.
The client cannot get a 500 answer any more.
The server writes the error to the log and closes the connection.
The client sees a body that has no valid end.
An error before the first byte still gives a normal 500 answer.

A middleware cannot change a streamed response.
The server has already sent it when `$next()` returns.
A header that you add then is not sent.

## Early hints (103)

A `103 Early Hints` response tells the client which files to load before the final response is ready.
The option is off by default.
Turn it on for each server:

```yaml
workerman:
  servers:
    - name: 'Symfony webserver'
      listen: http://127.0.0.1:8080
      early_hints: true
```

Install `symfony/web-link`.
Then call `sendEarlyHints()` in a controller that extends `AbstractController`:

```php
public function index(): Response
{
    $response = $this->sendEarlyHints([new Link('preload', '/style.css')]);

    // slow work

    return $this->render('index.html.twig', response: $response);
}
```

The bundle writes this response to the connection at once:

```
HTTP/1.1 103 Early Hints
Link: </style.css>; rel="preload"

```

The final response follows later.

### Rules

- The bundle sends a hint only during `Kernel::handle()`. A call from a streamed response callback, or after the request ends, sends nothing.
- A call from another `Fiber` sends nothing.
- Only HTTP/1.1 requests get a `103`.
- The `103` contains only `Link` headers. It contains no cookies.
- The bundle removes a `Link` value that has a control character, for example CR or LF.
- The bundle defines the PHP function `headers_send()` when the worker starts, if the function does not exist.

### Before you turn it on

- Browsers mostly use `103` only over HTTP/2 or HTTP/3. Thus you usually need a proxy in front of the bundle.
- Some nginx versions use the `103` as the final response. Then they can hang on upstream keep-alive connections. In our tests, nginx 1.28.3 hung. nginx 1.30.9 dropped the `103`.
- nginx sends a `103` to the client only with the `early_hints` directive.
- Do a test with your proxy before you use this option in production.
- Symfony sends no hints when `headers_sent()` is `true`. See [the limits of the output capture](#limits).

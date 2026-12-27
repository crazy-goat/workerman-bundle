# Request ID

A server can give each request an ID.
With the ID you can find all log lines of one request.
The option is off by default.

```yaml
# config/packages/workerman.yaml
workerman:
  servers:
    - name: web
      listen: http://127.0.0.1:8080
      request_id: true
```

Restart the server after you change the option.

## Where the ID is

| Place | Name |
|-------|------|
| Response header | `X-Request-Id` |
| [Access log](access-log.md) | The last field of the line |
| Monolog records | `extra.request_id` |
| Symfony request | The attribute `_request_id` and the header `X-Request-Id` |
| Your code | `CrazyGoat\WorkermanBundle\Http\RequestId::current()` |

`RequestId::current()` is `null` outside a request, for example in a task or in a process.

The server replaces an `X-Request-Id` header that your application puts on the response.

## Which ID the request gets

The server makes a new random ID of 32 hexadecimal characters.
It keeps the `X-Request-Id` header of the request only when both of these are true:

- The peer is a [trusted proxy](reverse-proxy.md#trusted-proxies) of Symfony.
- The value has 1 to 128 characters from `A-Z a-z 0-9 . _ : + / = @ -`.

In all other cases the server replaces the header.
So your application never reads an ID that an unknown client chose.

On a Unix socket, the peer counts as `127.0.0.1`.
If `127.0.0.1` is a trusted proxy, every local process that can open the socket can choose the ID.

With [`proxy_protocol`](http-server.md#proxy-protocol), the peer is the client address from the PROXY header.
The load balancer is not the peer. So the server replaces the header of the load balancer.
It keeps the header only when the client address is itself a trusted proxy.

A proxy often passes the header of the client to the server.
Set the header in your proxy, or remove it there.
In nginx, for example: `proxy_set_header X-Request-Id $request_id;`.

## Monolog

With MonologBundle, the bundle adds a processor to all channels.
The default format of Monolog shows it at the end of the line, in `%extra%`.

## Limits

- A request that Workerman rejects before your app has no ID.
- With your own `workerman.http_request_handler`, the server replaces the request header, but your handler must send the response header.
- A log record that your code writes after the request has no ID.

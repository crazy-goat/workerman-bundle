# Health check

A server can answer a health check without your application.
Use it for the probes of Kubernetes, Docker or a load balancer.
The option is off by default.

```yaml
# config/packages/workerman.yaml
workerman:
  servers:
    - name: web
      listen: http://0.0.0.0:8080
      processes: 4
      health_check: /_health
```

The path starts with `/`, and `/` alone is not allowed, because the check would replace your home page.
It has no spaces, `?` or `#`.
Write the path itself. An environment variable (`%env()%`) does not work here.
Each server has its own setting.

## The answer

| State of the worker | Status | Body |
|---------------------|--------|------|
| The worker runs | 200 | `OK` and a line break |
| The worker stops | 503 and `Connection: close` | `Stopping` and a line break |

The server answers `GET` and `HEAD` only.
`HEAD` gets the same headers without the body.
The answer has `Content-Type: text/plain` and `Cache-Control: no-store`.
It has no version, host name, process ID or other data of your app.
Each client that can reach the server can call it.

The path must be equal byte for byte.
The server ignores the query string.
`/_health/`, `/_Health` and `/%5Fhealth` are other paths.
Other methods and other paths go to your app as before.

## Who wins

The health check runs before all other layers.
A middleware, a static file or a Symfony route with the same path never sees a `GET` or `HEAD` request for it.
The reason: a probe must not depend on the code of your app.

So the check also skips these things:

- Your middlewares. Do not put a login check on the path: it does not run.
- The [`trusted_hosts`](security.md#trusted-host-enforcement) check. A probe needs no special `Host` header.
- The counters of the [reload strategies](reload-strategies.md). A probe is not a request for `max_requests` or `idle_ttl`.

The [access log](access-log.md) of the server logs the probes. Set `health_checks: false` to leave them out.

## What it tells

A 200 answer means: one worker of this server started, and it reads requests.
The worker booted the Symfony kernel when it started.

It does **not** mean:

- Your app works. The check runs no code of your app and calls no database.
- All workers are fine. The system gives each new connection to one of the free workers.

A worker answers one request at a time.
A blocked worker cannot answer the check.
If all workers are busy or blocked, the probe gets no answer and ends at its timeout.
So set `timeoutSeconds` and `failureThreshold` with room for slow requests.
If not, Kubernetes restarts a pod that is only busy.

A worker with [`max_connections`](http-server.md#connection-limit) accepts no new connection when it is full.

## When you see 503

A worker that stops accepts no new connections.
So a probe on a new connection goes to another worker, or it gets no answer when all workers stop.
A probe gets 503 only on a connection that was open before the stop.
Each stop closes an idle connection at once, so the probe must arrive before the close.
A graceful stop (`SIGQUIT`, `stop -g`, `reload -g`, `graceful_sigterm` or `restart -d --zero-downtime`) keeps it for a short time.
In the foreground a fast stop (`SIGINT`, or `SIGTERM` without `graceful_sigterm`) reaches the workers after about one second.
Until then the answer stays 200.
Treat no answer in the same way as 503.

Kubernetes stops a container with `SIGTERM`. Set [`graceful_sigterm: true`](configuration.md), so that the worker finishes its requests.

If the kernel cannot boot, the server does not answer. The probe fails.

## Probes of Kubernetes

This example was **not** run on a real cluster.

```yaml
readinessProbe:
  httpGet:
    path: /_health
    port: 8080
  periodSeconds: 5
livenessProbe:
  httpGet:
    path: /_health
    port: 8080
  initialDelaySeconds: 10
  periodSeconds: 10
  timeoutSeconds: 5
  failureThreshold: 6
```

The server must listen on an address that the kubelet can reach, for example `0.0.0.0`, not `127.0.0.1`.
For `https://`, add `scheme: HTTPS` to `httpGet`.

## PROXY protocol

With [`proxy_protocol`](http-server.md#proxy-protocol), each connection must start with a PROXY header.
The probe of the kubelet sends no such header, so the server closes it.
Point the probe at a second server without `proxy_protocol`, and give it the same option:

```yaml
# config/packages/workerman.yaml
workerman:
  servers:
    - name: web
      listen: http://0.0.0.0:8080
      proxy_protocol:
        trusted_sources: ['10.0.0.0/8']
    - name: probe
      listen: http://0.0.0.0:8081
      processes: 1
      health_check: /_health
```

The second server has its own workers. Its answer tells nothing about the workers of `web`.

## Unix socket

The check works on a [Unix socket](reverse-proxy.md#unix-socket).
The kubelet cannot call a Unix socket, so use an `exec` probe:

```bash
curl --fail --unix-socket /run/app/app.sock http://localhost/_health
```

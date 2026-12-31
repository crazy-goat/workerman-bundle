# Metrics

The server can give metrics in the Prometheus text format. The option is off by default.

```yaml
workerman:
  metrics:
    enabled: true
    listen: '127.0.0.1:9100'
```

`GET http://127.0.0.1:9100/metrics` then gives the values. Each other path gets 404.

If another process uses the address, `start` stops with an error.
`restart` stops the old server first, so then no server runs. Check the address before you change `listen`.

A process of its own, `[Metrics]`, serves the endpoint. So a busy HTTP worker does not block a scrape.

## Metrics

Each metric has the labels `server` (the name of the server) and `worker` (the number of the worker, from 0).
No label has a URL or data of a client. Only HTTP workers have metrics.
Scheduler tasks, supervised processes and Messenger consumers have none.

| Metric | Type | Meaning |
|--------|------|---------|
| `workerman_requests_total` | counter | Requests that the worker got, with health checks. |
| `workerman_connections` | gauge | Open connections of the worker. |
| `workerman_worker_memory_bytes` | gauge | Memory that PHP got from the system, as `memory_get_usage(true)`. |
| `workerman_worker_restarts_total` | counter | Times a new process took the place of the worker, for any reason: reload, crash or kill. |
| `workerman_worker_reloads_total` | counter | Times the worker stopped itself or got a reload. It has the label `reason`. |
| `workerman_worker_last_update_timestamp_seconds` | gauge | Unix time of the last save of these values. |

The values of `reason` are:

| Reason | Meaning |
|--------|---------|
| `max_requests`, `memory`, `exception`, `always` | The [reload strategy](reload-strategies.md) with this name. |
| `custom` | Your own reload strategy. |
| `ttl` | `reload_strategy.ttl` or `reload_strategy.idle_ttl`. |
| `max_execution_time` | [Max execution time](configuration.md#max-execution-time). |
| `output` | The application sent output directly, so the worker is replaced. |
| `reload` | A reload from outside: the `reload` command or the file monitor. |

A crash or a `SIGKILL` (also from `hard_execution_time`) has no reason.
It shows in `workerman_worker_restarts_total` only.

## Freshness

Each worker saves its values one time each second, and when it stops.
A worker that runs a request cannot save, so its values stay old until the request ends.
Use `workerman_worker_last_update_timestamp_seconds` to find such a worker:

```
time() - workerman_worker_last_update_timestamp_seconds > 30
```

A worker that dies from a crash or a kill loses the requests of its last second.
A `restart` of the server sets all counters to 0.
During a restart without downtime, a scrape can reach the old or the new server.

## Protect the endpoint

The endpoint has no password and no TLS. Anyone who can connect can read the values.

- Keep the default address `127.0.0.1`. Then only processes on the same host can connect.
- In a container, Prometheus often needs another address, for example `0.0.0.0:9100`.
  Then do not publish the port. Only the network of Prometheus may reach it. Use a firewall or a network policy.
- For access from other hosts, put a reverse proxy with authentication and TLS in front of the address.
- Do not route `/metrics` of your public host name to this port.

## Cost

With the option off, there is no `[Metrics]` process and no cost for a request.
With the option on, a request adds one number in memory. Each worker writes one small line each second.
The values pass through a file in the directory of `pid_file` that has no name.
So only the processes of this server can reach it.
If the server cannot create such a file, the worker has no metrics.

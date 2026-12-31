# Workerman runtime for Symfony applications
![PHP ^8.2](https://img.shields.io/badge/PHP-^8.2-777bb3.svg?style=flat)
![Symfony ^6.4|^7.0|^8.0](https://img.shields.io/badge/Symfony-^6.4|^7.0|^8.0-374151.svg?style=flat)
[![Tests Status](https://img.shields.io/github/actions/workflow/status/crazy-goat/workerman-bundle/tests.yaml?branch=master)](https://github.com/crazy-goat/workerman-bundle/actions/workflows/tests.yaml)
[![License](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

[Workerman](https://github.com/walkor/workerman) is an event-driven PHP framework.
This bundle runs your Symfony application on Workerman, as an HTTP server, a task scheduler and a process supervisor.

## Why use it

- It can replace php-fpm, nginx, cron and supervisord. You need only PHP, with no Go and no external binaries.
- A worker keeps the Symfony kernel and the container between requests, so requests are faster.
- Most applications need few code changes, or none. Read [Migration from php-fpm](docs/migration-from-php-fpm.md) first.

This is a fork of [luzrain/workerman-bundle](https://github.com/luzrain/workerman-bundle). See [Differences from upstream](docs/fork-differences.md).

## Requirements

- PHP 8.2 or newer.
- `ext-pcntl` and `ext-posix`.
- Symfony 6.4, 7 or 8.
- Workerman 5.2.3 or newer.
- Linux or macOS. Windows is not supported.

Optional: `ext-event`, `ext-inotify`, `ext-zip` and `dragonmantank/cron-expression`.
See [Getting started](docs/getting-started.md#requirements) for what each one does.

## Install

```bash
composer require crazy-goat/workerman-bundle
```

Add the bundle to `config/bundles.php`:

```php
<?php
// config/bundles.php

return [
    // ...
    \CrazyGoat\WorkermanBundle\WorkermanBundle::class => ['all' => true],
];
```

## Quick start

Create `config/packages/workerman.yaml`. This is the smallest config that works:

```yaml
# config/packages/workerman.yaml
workerman:
  servers:
    - name: 'webserver'
      listen: http://127.0.0.1:8080
```

Start the server with your application's console.
The `bin/console` below refers to **your application's** Symfony console, **not** the `bin/` directory shipped by this bundle.

```bash
bin/console workerman:server start
bin/console workerman:server start -d   # daemon mode
```

Stop the server with `bin/console workerman:server stop`. All commands are in [Commands](docs/commands.md).

Open `http://127.0.0.1:8080` in your browser.

`listen` and `name` are required.
The default number of workers is 2 times the number of CPUs.
On Linux, a lower CPU limit of a container counts instead of the CPUs of the host.

The next steps are in [Getting started](docs/getting-started.md): dev and prod config, static files and ports below 1024.
The scripts in this bundle's `bin/` directory are for development of the bundle, see [`bin/README.md`](bin/README.md).

### Config cache and runtime user

The bundle loads a configuration cache file only when the user of the process owns it.
If you warm the cache as `root` and run the server as another user, the server does not start.
Read [Deployment](docs/deployment.md#config-cache-and-the-runtime-user) for the fix.

If a server from a version before 0.25 is running, stop it before you upgrade.
See [Upgrading to 0.25](UPGRADE.md#upgrading-to-025).

## Documentation

The full list of pages is in the [documentation index](docs/README.md).

| Topic | Page |
|-------|------|
| First run | [Getting started](docs/getting-started.md) |
| All config keys and environment variables | [Configuration](docs/configuration.md) |
| `workerman:*` commands | [Commands](docs/commands.md) |
| Listen address, TLS, workers and limits | [HTTP server](docs/http-server.md) |
| Code before and after the controller | [Middlewares](docs/middlewares.md) |
| When a worker is replaced | [Reload strategies](docs/reload-strategies.md) |
| Periodic tasks with `#[AsTask]` | [Scheduler](docs/scheduler.md) |
| Long-running processes with `#[AsProcess]` | [Supervisor](docs/supervisor.md) |
| Symfony Messenger consumers | [Messenger](docs/messenger.md) |
| systemd, Docker and Kubernetes | [Deployment](docs/deployment.md) |
| nginx and Caddy | [Reverse proxy](docs/reverse-proxy.md) |
| PHAR and binary builds (experimental) | [Build and packaging](docs/build-packaging.md) |
| Hardening | [Security](docs/security.md) |
| Common problems | [Troubleshooting](docs/troubleshooting.md) |
| Breaking changes | [UPGRADE.md](UPGRADE.md) |

## Contributing

See [CONTRIBUTING.md](https://github.com/crazy-goat/workerman-bundle/blob/master/CONTRIBUTING.md) for the development process.

## License

This bundle is open-sourced software licensed under the [MIT license](LICENSE).

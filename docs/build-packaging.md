# PHAR and Standalone Binary Packaging

WorkermanBundle supports packaging your entire Symfony application into a single-file PHAR archive or a standalone binary for simplified deployment.

## Quick Start

### PHAR Build

```bash
# Build a PHAR archive (requires PHP on target system)
php -d phar.readonly=0 bin/console workerman:build:phar

# Run from the PHAR
php app.phar workerman:server start -d
php app.phar cache:clear
php app.phar doctrine:migrations:migrate
```

### Standalone Binary Build

```bash
# Build a self-contained binary (no PHP required on target)
php -d phar.readonly=0 bin/console workerman:build:bin

# Run from the binary
./app.bin workerman:server start -d
```

## Configuration

The `build` keys, an example and the checksum keys are in [configuration.md](configuration.md#build).

### `--unsafe-no-checksum`

Bypasses the mandatory checksum requirement and allows the download without SHA-256 verification.
Use only when:
- You are downloading from a trusted, local mirror
- You have verified the binary integrity through out-of-band means

Without this flag, the build **fails** with an error when no `--sfx-checksum` or `build.sfx.sha256`
is configured.

```bash
# Warning: skips checksum verification
php -d phar.readonly=0 bin/console workerman:build:bin --unsafe-no-checksum
```

## Security

### `exclude_patterns` regex defence (issue #334)

User-supplied `exclude_patterns` are applied as PCRE regexes against every
file path during the build. To prevent accidental denial-of-service
through a pathological pattern (e.g. `(a+)+`, `(.+)*`, `(a|a)+`), the
build performs defense-in-depth:

1. **Structural lint at compile time.** Every pattern is scanned for
   nested unbounded quantifiers — a group whose body already contains a
   quantifier and is itself followed by a quantifier (`+`, `*`, `?`,
   `{n,m}`). Such patterns are rejected with `InvalidArgumentException`
   before the build ever traverses the source tree.
2. **PCRE compile check.** Each compiled regex is dry-run against a
   short probe string to confirm PCRE accepts it. Patterns that PCRE
   itself rejects are surfaced with a clear error message.
3. **Bounded PCRE limits for the whole filtering pass.** While the
   PHAR is built, `PcreLimitGuard` sets `pcre.backtrack_limit` to
   1,000,000 (raised from PHP's default) and `pcre.recursion_limit` to
   100,000 once for the entire pass and restores the previous values
   afterwards, even when the build fails. Setting them once instead of
   around every `preg_match` call keeps the filter cheap on large trees
   (#568). If a limit still trips (catastrophic backtracking on a
   pattern the structural lint allowed through), `matches()` returns
   `false` (the file is not excluded) instead of hanging the build.

Recommended safe idioms:

```yaml
workerman:
    build:
        exclude_patterns:
            # Good — simple glob-style, no nested quantifiers
            - '#\.git/#'
            - '#/tests/#'
            - '#^vendor/#'
```

If you need the matching power that nested quantifiers provide, rewrite
your pattern with **atomic groups** (`(?>...)`) — PCRE's native solution
to catastrophic backtracking:

```yaml
workerman:
    build:
        exclude_patterns:
            # Good — atomic group prevents backtracking
            - '#(?>src/foo|src/bar)+/#'
```

## How It Works

### PHAR Mode

The build command creates a PHAR archive containing your entire Symfony application (source, vendor, config). The embedded stub:

1. Detects the runtime directory (outside the PHAR)
2. Publishes `APP_CACHE_DIR` and `APP_LOG_DIR` to `$_SERVER`, `$_ENV` and `getenv()` (a value you already set wins), pointing at writable paths
3. Creates `var/cache`, `var/log`, `var/run` directories with restrictive permissions (0700)
4. Boots Symfony Console for full CLI access

See [Runtime environment](#runtime-environment) for the rules.

### BIN Mode

Builds on top of PHAR mode by concatenating:
```
[phpmicro.sfx] + [optional custom_ini header] + [app.phar]
```

The `phpmicro.sfx` is a static PHP interpreter. It's downloaded automatically from `https://download.workerman.net/php/php{VERSION}.micro.sfx`, or you can provide a local file via `--sfx-file` option.

If the extraction of a downloaded archive fails, the bundle removes only the files that the extraction created. Files that existed before stay, but they can have the new content.

### Writable Paths

In PHAR/BIN mode, all writable paths (cache, logs, PID files) are redirected outside the archive to the runtime directory:

| Path | Normal Mode | PHAR/BIN Mode |
|------|-------------|---------------|
| Cache | `{project}/var/cache/` | `{runtimeDir}/var/cache/` |
| Logs | `{project}/var/log/` | `{runtimeDir}/var/log/` |
| PID file | `{project}/var/run/` | `{runtimeDir}/var/run/` |
| Restart backoff state | `{project}/var/run/restart/` | `{runtimeDir}/var/run/restart/` |

The runtime directory defaults to the directory containing the PHAR/BIN file, and can be overridden with `WORKERMAN_RUNTIME_DIR` env var.

## Runtime environment

This section shows what a PHAR or a binary finds when it runs.
The examples use `app.phar`. A binary uses `./app.bin` in the same way.

### Directories

- The application code is inside the archive. You cannot write there. `%kernel.project_dir%` is a `phar://` path.
- The runtime directory is the directory of the PHAR or BIN file. It does not depend on your current directory.
- `WORKERMAN_RUNTIME_DIR` sets a different runtime directory.
- At each start, the file creates `var/cache`, `var/log` and `var/run` there, with mode 0700. If it cannot, it stops with an error.

```bash
WORKERMAN_RUNTIME_DIR=/var/lib/myapp php app.phar workerman:server start -d
```

The bundle moves its own paths from `%kernel.project_dir%` to the runtime directory, for example `log_file`.
It does not move the paths of your application.
Set a path outside the archive for uploads and for a SQLite file.

### PID file

The default `pid_file` is under `%kernel.project_dir%`.
With the default `getProjectDir()` of the Symfony kernel, that is a path inside the archive.
Then the `status` and `stop` commands do not find the server. They report `Workerman is not running`.
Set an absolute path outside the archive before you build:

```yaml
workerman:
  pid_file: /var/lib/myapp/workerman.pid
```

### Environment variables

The server does not read a `.env` file, also not one next to the PHAR or BIN file.
The build does not put the `.env` files into the archive.
Set real environment variables, for example in your shell or in the systemd unit.

```bash
APP_ENV=prod DATABASE_URL='mysql://app@db/app' php app.phar workerman:server start -d
```

Use the same variables for each command, also for `stop`.

| Variable | Default | What it does |
|----------|---------|--------------|
| `APP_ENV` | the environment of the build command | The Symfony environment. |
| `APP_DEBUG` | off | Use `1` or `0`. The text `false` turns debug **on**. |
| `WORKERMAN_RUNTIME_DIR` | the directory of the file | The runtime directory. |
| `APP_CACHE_DIR` | `<runtime dir>/var/cache` | The base of the Symfony cache. Symfony adds the environment name. |
| `APP_LOG_DIR` | `<runtime dir>/var/log` | The Symfony log directory. `log_file` of the bundle does not use it. |

The other variables are in [configuration.md](configuration.md#environment-variables).

### Cache

The archive has no cache. The server makes it in the runtime directory at the first start.

> **Note:** A new archive does not replace the old cache. In `prod`, the server then uses the old routes and services.

After you replace the file, clear the cache before you start:

```bash
php app.phar workerman:server stop
# replace app.phar
APP_ENV=prod php app.phar cache:clear
APP_ENV=prod php app.phar workerman:server start -d
```

## Limitations

- **No file monitor reload** — code updates require a restart (files are frozen inside the archive)
- **No `.env` file** — the server does not read one, see [Environment variables](#environment-variables)
- **phar.readonly must be Off** — both build commands fail otherwise. Pass `-d phar.readonly=0` to PHP, or set `phar.readonly=0` in php.ini during build
- **BIN builds are architecture-specific** — Linux x86_64 by default
- **User uploads must not go into PHAR** — configure upload paths outside the archive

## Commands

All options of `workerman:build:phar` and `workerman:build:bin` are in [Commands](commands.md#workermanbuildphar).

## References

- [webman PHAR packaging](https://webman.workerman.net/doc/en/others/phar.html)
- [webman binary packaging](https://webman.workerman.net/doc/en/others/bin.html)
- [static-php-cli](https://github.com/crazywhalecc/static-php-cli)
- [phpmicro](https://github.com/dixyes/phpmicro)

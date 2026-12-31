# PHAR and Standalone Binary Packaging

You can pack your whole Symfony application into one PHAR file or one binary.
This makes deployment simpler.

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

Downloads the file without a SHA-256 check.
Use it only when:
- You are downloading from a trusted, local mirror
- You checked the file in another way

Without this option, a build that downloads the file **fails** if you set no `--sfx-checksum` and no `build.sfx.sha256`.

```bash
# Warning: skips checksum verification
php -d phar.readonly=0 bin/console workerman:build:bin --unsafe-no-checksum
```

## What stays out of the archive

The build always leaves out these files:

| Name | Where |
|---|---|
| `.env` and each name that starts with `.env.` | At each depth, for example `config/.env` |
| `.git` | At each depth, for example the repository of a package that Composer installed from source |
| Each other name that starts with `.env` | Only at the project root |
| `build/`, `.github/`, `docs/`, `var/` | Only at the project root. A package can need a directory with such a name. |
| `tests/` | Only at the project root. `--include-tests` keeps it. |
| `*.phar`, `*.bin` | Only at the project root |
| `phpunit.xml`, `.php-cs-fixer`, `phpstan.neon`, `rector.php` | Only at the project root |

To leave out more files, use [`exclude_patterns` and `exclude_files`](configuration.md#build).

## Security

### `exclude_patterns` regex defence (issue #334)

The build applies your `exclude_patterns` as PCRE regular expressions to every file path.
A bad pattern such as `(a+)+`, `(.+)*` or `(a|a)+` can make the build hang.
The build protects itself in three steps:

1. **Check of the structure.** The build looks for nested quantifiers.
   This is a group that has a quantifier inside and also has a quantifier after it (`+`, `*`, `?`, `{n,m}`).
   The build rejects such a pattern with `InvalidArgumentException` before it reads the source files.
   It also checks lookbehind groups and the groups after them.
   It does not reject alternation in a repeated group, such as `(a|aa)+`.
2. **PCRE compile check.** The build runs each expression one time on a short text.
   If PCRE rejects a pattern, you see a clear error message.
3. **PCRE limits.** While it builds the PHAR, `PcreLimitGuard` sets `pcre.backtrack_limit` to 1,000,000.
   It sets `pcre.recursion_limit` to 100,000.
   It sets them one time for all files, so large projects stay fast (#568).
   Then it restores the old values, also when the build fails.
   A pattern can pass step 1 and still hit a limit.
   Then the build stops with a `RuntimeException` that names the pattern and the path.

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

The build rejects a group that has a quantifier inside it and also after it, also when the group is atomic.
So `(?>a+)+` fails. Remove the outer quantifier and write `(?>a+)`.
PCRE does not backtrack into an **atomic group** (`(?>...)`):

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
2. Reads the `.env` files of the runtime directory, if there are any
3. Publishes `APP_CACHE_DIR` and `APP_LOG_DIR` to `$_SERVER`, `$_ENV` and `getenv()` (a value you already set wins), pointing at writable paths
4. Creates `var/cache`, `var/log`, `var/run` directories with restrictive permissions (0700)
5. Boots Symfony Console for full CLI access

See [Runtime environment](#runtime-environment) for the rules.

### BIN Mode

Builds on top of PHAR mode by concatenating:
```
[phpmicro.sfx] + [optional custom_ini header] + [app.phar]
```

The `phpmicro.sfx` is a static PHP interpreter. It's downloaded automatically from `https://download.workerman.net/php/php{VERSION}.micro.sfx`, or you can provide a local file via `--sfx-file` option.

If the extraction of a downloaded archive fails, the bundle removes only the files that it created.
Files that existed before stay, but they can have the new content.

### Writable Paths

In PHAR/BIN mode, all writable paths (cache, logs, PID files) are redirected outside the archive to the runtime directory:

| Path | Normal Mode | PHAR/BIN Mode |
|------|-------------|---------------|
| Cache | `{project}/var/cache/` | `{runtimeDir}/var/cache/build-{id}/` |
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

The default `pid_file` is under `%kernel.project_dir%`, which is inside the archive.
The bundle moves it to the runtime directory, so the default is `<runtime dir>/var/run/workerman.pid`.
The server and the `status`, `stop`, `reload`, `restart` and `connections` commands use the same path.
The status file and the other state files of the server are next to the PID file.

A `pid_file` outside `%kernel.project_dir%` stays where you set it.
Use the same `WORKERMAN_RUNTIME_DIR` for each command.

### Environment variables

Set real environment variables, for example in your shell or in the systemd unit.

```bash
APP_ENV=prod DATABASE_URL='mysql://app@db/app' php app.phar workerman:server start -d
```

Use the same variables for each command, also for `stop`.

You can also put a `.env` file into the runtime directory, which is by default the directory of the PHAR or BIN file.
The file is not read from your current directory.
The build does not put the `.env` files into the archive.

- A real environment variable wins over each file.
- The files are read only when `.env` is there.
- The order is `.env`, `.env.local`, `.env.<APP_ENV>`, `.env.<APP_ENV>.local`. A later file wins.
- These are the rules of `loadEnv()` in the Symfony Dotenv component. So the `test` environment does not read `.env.local`.
- `.env.local.php` is **not** read.
- Some variables come only from the real environment, see below.
- A reload does not read the files again. Restart the server after you change them.
- The values go to `$_SERVER` and `$_ENV`, not to `getenv()`.
- The application needs `symfony/dotenv`. Without it, the PHAR or BIN file prints a warning and does not read the files.
- A syntax error in a file, or a file that you cannot read, stops the command.

A file cannot set these variables, because they control the runtime paths and the safety checks:
`WORKERMAN_RUNTIME_DIR`, `WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE`, `APP_CACHE_DIR`, `APP_BUILD_DIR`,
`APP_SHARE_DIR`, `APP_LOG_DIR`, `APP_RUNTIME`, `APP_RUNTIME_OPTIONS`, `SYMFONY_DOTENV_PATH` and `SYMFONY_DOTENV_VARS`.
A value in a file has no effect. The command prints a warning with the name of the variable and of the file.

`APP_ENV` can have only letters, digits and `_`.
The runtime directory must not have a directory with a name that starts with `.env.`.

#### Who can own the files

The command checks `.env` and each `.env.*` file in the runtime directory before it reads them.
It checks them only when `.env` is there. If a check fails, the command stops and names the file.

When `root` runs the command:

- `root` owns the file and each directory above it.
- The group and other users cannot write to them.
- A symbolic link and its target follow the same rules.

When a different user runs the command:

- That user or `root` owns the file and the link to it.
- Other users cannot write to the file or to its directory.
- A group can write to the directory only if the user is in that group.

A directory with the sticky bit, for example with mode 1777, is also refused.
Other users cannot replace your files there, but they can add a missing `.env.local`.

`WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE` does not change these checks.

To repair the files for a server that `root` starts:

```bash
chown root:root /opt/myapp /opt/myapp/.env
chmod go-w /opt/myapp /opt/myapp/.env
```

> **Warning:** The files control the application. A value can also run a command with the `$(...)` syntax of Symfony Dotenv.
> Only the people that you trust can write to the runtime directory.

| Variable | Default | What it does |
|----------|---------|--------------|
| `APP_ENV` | the environment of the build command | The Symfony environment. |
| `APP_DEBUG` | off | `1`, `true`, `on` and `yes` turn debug on. All other values turn it off. |
| `WORKERMAN_RUNTIME_DIR` | the directory of the file | The runtime directory. |
| `APP_CACHE_DIR` | `<runtime dir>/var/cache/build-<id>` | The base of the Symfony cache. Symfony adds the environment name. |
| `APP_LOG_DIR` | `<runtime dir>/var/log` | The Symfony log directory. `log_file` of the bundle does not use it. |

The other variables are in [configuration.md](configuration.md#environment-variables).

### Cache

The archive has no cache. The server makes it in the runtime directory at the first start.

Each build has a build ID, which is a hash of the content of the archive.
The directory name also has a hash of the path of the file.
The cache is in `var/cache/build-<id>/<environment>`, where `<id>` holds both hashes.
So a new archive makes a new cache, and you do not run `cache:clear`.
The same content at the same path gives the same directory.

Replace the file, then restart the server:

```bash
# replace app.phar
APP_ENV=prod php app.phar workerman:server restart -d
```

The cache directories of old builds stay. The server does not read or remove them.
Delete them when no old server runs. `var/cache/<environment>` of an older version of the bundle is also not used.

The build ID is not used in two cases:

- You set `APP_CACHE_DIR`.
- Your kernel has its own `getCacheDir()`.

In these cases, run `cache:clear` after you replace the file.

## Limitations

- **No file monitor reload** — code updates require a restart (files are frozen inside the archive)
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

# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- A worker that cannot boot no longer keeps its old restart wait after a reload that arrives while it starts or waits (#1404)
- A client of a Unix socket never has a random peer address. Before, the access log could show random bytes, and `request_id` could ignore the `X-Request-Id` of a trusted proxy (#1408)

## [0.44.0] - 2026-12-28

### Changed

- **Breaking**: `root` no longer starts the server when another user can change the cache directory, the container files in it or a directory above it. With debug on, it only writes a warning. See [UPGRADE.md](UPGRADE.md#a-root-start-refuses-a-cache-that-another-user-can-change) (#1402)

### Fixed

- When `root` runs a server command and another user can change the directory of `pid_file`, the command checks on Linux that the process is a Workerman master before it sends a signal (#1402)
- `root` creates missing runtime directories with the same rules as the runtime files (#1402)

### Internal

- CI splits each leg with end-to-end tests over two runners, and the coverage leg over three, so each test job ends in 5 minutes. Tests with the group `alone` run after all others, without parallel tests (#1398) (#1400)

## [0.43.0] - 2026-12-28

### Internal

- `composer test` runs the tests in parallel and needs less than 5 minutes, not about 30. `composer test:serial` runs them one after the other. Four CI matrix legs run the end-to-end tests on pull requests and pushes, and the weekly run still uses all tests in every leg (#1394)

## [0.42.0] - 2026-12-28

### Changed

- **Breaking**: a missing static files root no longer cancels a reload or stops a new worker. The server keeps running, static file requests go to the application, and the files are served again when the directory is back. Before, workers restarted again and again, or a reload kept the old workers. A root that leads to `/` is now refused, and `lazy` middlewares are created at start. See [UPGRADE.md](UPGRADE.md#a-missing-static-files-root-no-longer-cancels-a-reload) (#1243)

## [0.41.0] - 2026-12-28

### Fixed

- `file_monitor` with `inotify` now watches a `source_dir` again after its parent directory, or a higher one, is deleted and created again. Before, changes in it did not reload the workers (#1390)
- `PharBuilder::build()` now throws the `RuntimeException` for an alias with a null byte on PHP 8.6, and not a `ValueError`. An alias that is not valid is now refused before the build directory is created or an old archive is deleted (#1388)
- The PHAR stub now uses a user value of `APP_CACHE_DIR` or `APP_LOG_DIR` from `$_ENV` or `getenv()` when `$_SERVER` holds an empty string. Before, it used the default directory (#1389)
- `start -d` and a zero-downtime restart no longer leave a hung `WorkerMan: master process`, for example with the `grpc` extension. A direct `SIGTERM` or `SIGQUIT` to the master then left this process and a zombie master (#1156)
- `workerman:server stop` no longer logs the warning `Refusing to kill orphaned intermediate fork` for a daemon whose master has parent PID 1 (#1156)

### Internal

- `SentryRequestScopeTest` runs alone, the trusted proxy test restores the proxies when it fails, `WMB_TEST_TMP` sets the directory of two end-to-end tests, and `MarkdownLinkTest` skips in a copy without `.git` (#1386)
- `AGENTS.md` names the PHAR E2E job, the Docker test image job and the lowest Workerman leg, and [docs/supervisor.md](docs/supervisor.md) says that a signal can end `sleep()` early (#1387)

## [0.40.0] - 2026-12-28

### Added

- At `start` and `restart`, the server now writes a warning when `max_connections` of a server does not fit the file descriptor limits (#1268)
- A server can give each request an ID with the new option `servers[].request_id`. The `X-Request-Id` response header, the access log and the Monolog records have it. It is off by default (#1312)
- `StaticFilesMiddleware` answers `Range` requests (one range, `If-Range` with a strong comparison, 416). A client can continue a stopped download and seek in a video. A `GET` with a `Range` header now gets 206 or 416 for a static file, not 200 with the whole file. Its `GET` and `HEAD` answers have `Accept-Ranges: bytes` again. See [docs/middlewares.md](docs/middlewares.md#range-requests) (#1280)
- New option `servers[].hard_execution_time` (seconds, default `0`: off). The master kills an HTTP worker with `SIGKILL` when one request runs longer, also in a call that `max_execution_time` cannot stop, and starts a new worker. See [docs/configuration.md](docs/configuration.md#hard-execution-time) (#1316)
- New option `metrics` (default: off). A process of its own serves `/metrics` in the Prometheus text format on `127.0.0.1:9100`: requests, connections, memory, restarts and reload reasons of each HTTP worker. A busy worker does not block the scrape. The endpoint has no access control. See [docs/metrics.md](docs/metrics.md) (#1310)

### Changed

- **Breaking**: a supervised process has the worker name `[Process] <name>` and not `[Process]`. `status`, `status --format=json`, the process title and the Workerman log show it. See [UPGRADE.md](UPGRADE.md#worker-names-of-supervised-processes) (#1318)

### Fixed

- `bin/console`, also `workerman:server start`, now works when the `APP_RUNTIME` environment variable names the runtime of the bundle. A front controller that returns an object that is not a kernel still ends with exit code 1. The message now names the type (#1378)

## [0.39.0] - 2026-12-28

### Changed

- **Breaking**: Workerman 5.2.3 or newer is required. With 5.2.0 to 5.2.2 a worker could end with an `Error`. See [UPGRADE.md](UPGRADE.md#workerman-523-or-newer-is-required) (#1307)

### Fixed

- A missing log directory does not end the master any more. The lines of the log are lost, and one warning goes to `error_log` until a write works again. A status or connections file that cannot be written does not end the master either. `stop` through the front controller also works then. (#1368)
- **Breaking**: `stop`, `reload`, `status` and `connections` through the front controller now exit with code 1 when no server runs. Before, they exited with code 0. See [UPGRADE.md](UPGRADE.md#front-controller-commands-exit-with-code-1-when-no-server-runs) (#1369)
- **Breaking**: the PHAR build now keeps `.env`, `.env.*` and `.git` out of the archive at each depth, not only at the project root. See [UPGRADE.md](UPGRADE.md#the-phar-build-leaves-out-nested-env-and-git) (#1371)
- **Breaking**: the server now closes the connection after a response of the application that has `Connection: close`. A `StreamedResponse` now also sends this header. See [UPGRADE.md](UPGRADE.md#connection-close-of-the-application-closes-the-connection) (#1374)
- **Breaking**: static files no longer send `Accept-Ranges: bytes`, because they ignore `Range` and send the whole file. A `BinaryFileResponse`, also from `x_sendfile`, supports `Range` as before. See [UPGRADE.md](UPGRADE.md#static-files-have-no-accept-ranges-header) (#1346)
- **Breaking**: `start` and `restart` of `root` with a `user` now stop when the `user` cannot write the directory of the route cache and that cache is missing. With debug on, an out-of-date route cache also stops them. Before, each request got status 500. See [UPGRADE.md](UPGRADE.md#a-root-start-without-a-route-cache-stops) (#1377)
- An interval task now runs again after at most one interval when the clock of the host is set back (#1366)
- The hold of a shared lock of an interval task now ends one interval after the clock of the host is set back. Before, the task missed runs until the old time (#1379)

### Internal

- A PHPUnit test in a separate process, and a forked test child, no longer stop the shared test daemon. SIGINT and SIGTERM stop the daemon, also during an end-to-end test (#1232) (#1288)
- The test of the fast cache warmup checks the poll delays, not the wall-clock time (#1175)
- The PharBuilder tests with a failed build use their own archive names (#1217)
- The file watcher tests create the watchers with their constructors (#1275)
- `bin/docker-test` and `bin/docker-test-worktree` start the container with `--init` (#1272)
- `bin/docker-test-worktree` refuses a path with `:`. It names the container and the `vendor/` volume with the basename and a checksum of the path, so old `wmb-vendor-<basename>` volumes are not used again. `--publish` no longer leaves a `tail` process after a stop (#1162)
- `bin/docker-test-worktree` refuses a symlinked `var` directory before it deletes the cache (#1163)
- A set `WMB_LISTEN_ADDR` gives the tests their own cache directory, also with the default ports (#1167)
- The PHAR end-to-end test installs the bundle of the checkout and checks the cache and log directory of the kernel (#1215) (#1216)
- CI builds the Docker test image and runs tests from a linked worktree in it (#1164)
- CI runs one test leg with the lowest Workerman version that `composer.json` allows (#1307)
- The PHPStan cognitive-complexity limits are now 20 for each function (it was 30) and 140 for each class (it was 150). The code over the limits was split without a change of behaviour (#1198)

## [0.38.0] - 2026-12-28

### Deprecated

- The `workerman.runtime_dir` option, which never had an effect, is deprecated. Use `WORKERMAN_RUNTIME_DIR`. See [UPGRADE.md](UPGRADE.md#runtime_dir-is-deprecated) (#1341)

### Fixed

- **Breaking**: with debug off, a reload after `bin/console workerman:server start` or `restart` no longer keeps the classes that the console command loaded. The command now replaces itself with a new process, as in debug mode. See [UPGRADE.md](UPGRADE.md#start-and-restart-replace-the-console-process-with-debug-off-too) (#1362)
- **Breaking**: with `reuse_port: true`, the workers of a server now take turns when `max_requests`, `ttl` or `idle_ttl` reloads them, so a connection is not refused. A worker can reload later and serve more requests than before. See [UPGRADE.md](UPGRADE.md#with-reuse_port-the-workers-of-a-server-reload-in-turns) (#1359)
- **Breaking**: a scheduler or a supervised process that cannot boot the application now waits longer before each new try, also with `restart.delay: 0`. With `restart.delay` above `0`, the delay applies to the scheduler too. See [UPGRADE.md](UPGRADE.md#a-scheduler-or-a-process-that-cannot-boot-waits-before-the-next-start) (#1354) (#1303)
- A cron or date task no longer runs two times when its timer fires a little early (#1302)
- A Messenger consumer that cannot save its restart state now waits 5 seconds after a failed run (#1354)
- The error messages of Messenger consumers and scheduled tasks in the Workerman log hide passwords (#1354)
- Static files, error responses, health checks and responses of a middleware now have a `Date` header (#1281)
- `servers[].processes` and `servers[].body_size_cap` now accept an explicit `null`. It gives the default (#1269)
- `StaticFilesMiddleware` now serves a pre-compressed file for `Accept-Encoding: *` (#1255)
- `start` and `restart` now warn when a server ignores `local_cert`, `local_pk`, `socket_mode`, `socket_user` or `socket_group` because of its `listen` scheme (#1259)
- **Breaking**: `workerman:build:phar --include-tests` now adds only `tests/`. It no longer packs `.env`, `var/`, `build/`, `docs/` or `.git/`. See [UPGRADE.md](UPGRADE.md#--include-tests-adds-only-the-tests-directory) (#1218)
- **Breaking**: `start` and `restart` now refuse a `pid_file` that ends with `.status` or `.server-status`, because another server can use this path for its status file. See [UPGRADE.md](UPGRADE.md#a-pid_file-cannot-end-with-status-or-server-status) (#1338)
- The server now starts when `APP_CACHE_DIR` is set and your kernel does not use it. `start` reads the config cache from the cache directory of the kernel (#1347)
- The `ext-grpc` start warning now ignores a `GRPC_ENABLE_FORK_SUPPORT` from `.env`, sees `grpc.enable_fork_support` in `php.ini`, and has its own text for `0` (#1350)
- **Breaking**: a plain `stop` or `reload` and a reload strategy no longer cut a running file download. The worker finishes it, for at most `stop_timeout`. A request that ends too late for `max_execution_time`, and pipelined input above `max_package_size`, no longer cut it either. See [UPGRADE.md](UPGRADE.md#a-plain-stop-or-reload-finishes-what-already-arrived) (#1345)
- A plain `stop` or `reload` answers a request that already arrived but that the worker has not read, also without `reuse_port` (#1358)
- **Breaking**: a response with `Connection: close` and a health check no longer reset the connection when input is unread. Over TLS the server sends `close_notify`. See [UPGRADE.md](UPGRADE.md#the-server-ends-its-side-first-before-it-closes-a-connection) (#1344)
- **Breaking**: `WorkerStoppingEvent`, the kernel shutdown and the span flush now happen after the last request of a stop or reload, so no request boots the kernel again. See [UPGRADE.md](UPGRADE.md#workerstoppingevent-comes-after-the-last-request) (#1345)
- A worker with the `select` event loop no longer misses a stop or reload signal until its next timer or network event. It wakes once a second (#1360)
- A scheduled task runs again after a change of `user` when an old task file of the earlier user stays. The scheduler removes the file, or writes one line that names it (#1337)
- **Breaking**: workers now write to `log_file` when `root` starts the server with a `user`. A log directory that the server creates belongs to that user. In other cases the group of that user can write a file of `root:root`, and `start` warns when the workers still cannot write. See [UPGRADE.md](UPGRADE.md#log-file-permissions-on-a-root-start) (#1261)
- A stop no longer removes a Unix socket file that another server made, and a server waits up to 5 seconds for another server that starts at the same time on the same path (#1260)
- **Breaking**: the `status` command now shows a line with `[busy]` for a process that does not answer, for example a process that blocks in its method. It waits for each process, at most `status_timeout`. See [UPGRADE.md](UPGRADE.md#status-waits-for-each-process) (#1296)
- **Breaking**: `php public/index.php restart -d --zero-downtime` no longer does a normal restart. It refuses the option and names the console command. See [UPGRADE.md](UPGRADE.md#the-front-controller-refuses-restart--d---zero-downtime) (#1355)
- **Breaking**: a server command of a user who cannot signal the master now says that the permission is missing, not that the server is not alive. See [UPGRADE.md](UPGRADE.md#a-command-of-another-user-says-that-the-permission-is-missing) (#1317)
- **Breaking**: `restart` now checks the static files roots, the sockets and the server options before it stops the old server. A refused start through `public/index.php` now gives one line and exit code 1. `reload` warns about a missing static files root. See [UPGRADE.md](UPGRADE.md#a-refused-start-through-publicindexphp-gives-one-line-and-exit-code-1) (#1244)
- A wrong value from `%env()%` no longer stops `stop`, `status`, `connections` and `reload` of a running server (#1286)
- No `.fingerprint` file stays after a refused start, or after `stop` through `public/index.php` (#1283)
- `file_monitor` now reloads the workers after a removed or moved file, and watches a `source_dir` directory that is created again (#1274)
- **Breaking**: `start` and `restart` now stop when OpenSSL refuses the TLS certificate or key, for example a key that is too small. See [UPGRADE.md](UPGRADE.md#a-certificate-that-openssl-refuses-stops-the-start) (#1278)
- **Breaking**: a `StreamedResponse` no longer sends output that the callback discards, and drops the unsent rest of the body when the callback throws. A cut is also reported when the callback then throws another error, and the logger no longer gets the exception object. See [UPGRADE.md](UPGRADE.md#a-streamedresponse-does-not-send-discarded-output) (#1246)
- Buffered Sentry logs and metrics of a scheduled task, a supervised process and a Messenger consumer are no longer lost. The bundle now flushes Sentry, with a time limit of `stop_timeout`, before each process ends (#1309)
- **Breaking**: a wrong host or port in `servers[].listen` now stops the start with an error that names the server. Before, a text port started the server on a random port. Port `0`, a `/` at the end and an IPv6 zone work as before. See [UPGRADE.md](UPGRADE.md#an-invalid-listen-host-or-port-stops-the-start) (#1271) (#1356)
- **Breaking**: with the `X-Sendfile` or `X-Accel-Redirect` hand-off to a proxy, the server no longer deletes a `deleteFileAfterSend()` file. It deleted the file before the proxy could read it. See [UPGRADE.md](UPGRADE.md#a-file-of-an-x-sendfile-hand-off-is-not-deleted) (#1033)
- The check of the static files root no longer reads the arguments of a factory as the root directory. `start` stopped with a wrong error for a `StaticFilesMiddleware` from a factory (#1245)

### Security

- **Breaking**: an empty static files root, or `/`, is now refused. An empty root served the files of the working directory. See [UPGRADE.md](UPGRADE.md#an-empty-static-files-root-or-is-refused) (#1242)

### Internal

- The zero-downtime test waits until the slow request runs before it starts the restart (#1351)
- `bin/check-upgrade-exceptions.php` no longer reads type names from the exception hierarchy tree (#1235)
- A failed test of the runtime files no longer leaves a running server (#1339)
- The timeout tests of `ServerWorkerTest` leave no open connection (#1239)
- The file permission tests are skipped when PHPUnit runs as `root` (#1247)
- `SchedulerWorkerSigchldTest` now names the signal that ended a process, not an exit code (#1236)
- The docs say what happens when `connection_timeout` and `keepalive_timeout` are both `0` (#1238)

## [0.37.0] - 2026-12-27

### Changed

- **Breaking**: a PHAR or BIN file no longer reads the `.env` files again on a reload, also in debug mode. Restart the server. See [UPGRADE.md](UPGRADE.md#a-phar-or-bin-file-does-not-read-env-files-again-on-a-reload) (#1327)
- **Breaking**: `start` and `restart` now exit with a code other than 0 when the server does not start. With `-d`, the command waits until the master has started the workers. See [UPGRADE.md](UPGRADE.md#a-start-that-fails-gives-an-exit-code) (#1258)
- **Breaking**: `start` and `restart` now create each middleware one time before the workers start, and stop when one fails. See [UPGRADE.md](UPGRADE.md#start-checks-the-middlewares) (#1254)

### Fixed

- **Breaking**: in debug mode, a reload after `bin/console workerman:server start` or `restart` now loads new code, configuration and env values. The command replaces itself with a new process, which does not boot the kernel. See [UPGRADE.md](UPGRADE.md#in-debug-mode-start-and-restart-replace-the-console-process) (#1263)
- **Breaking**: with `ext-grpc`, HTTP, scheduler, supervisor and Messenger workers no longer hang or crash when they end, for example after an exception, `max_requests`, `reload` or `stop`. They now end with `SIGKILL` after their shutdown functions. See [UPGRADE.md](UPGRADE.md#with-ext-grpc-each-worker-ends-with-sigkill) (#1306) (#1265)
- `StaticFilesMiddleware` now serves a pre-compressed file when the plain file passed `$allowedExtensions`. `br` and `gz` are not necessary in the list (#1231)
- **Breaking**: with a `pid_file` without the `.pid` suffix, `status` and `connections` no longer delete the PID file. The status file is now `<pid_file>.server-status`, see [UPGRADE.md](UPGRADE.md#status-file-of-a-pid_file-without-the-pid-suffix) (#1311)
- Scheduled tasks now run when `root` starts the server with a `user` and only `root` can write to the directory of `pid_file`. The task files are then in its subdirectory `workerman.scheduler` (#1325)
- `root` closes an existing `workerman.scheduler` or `restart` directory to other users (mode `0700`). `start` writes a `[WARN]` line when scheduled tasks cannot run because of the rights of the directory (#1325)
- A PHAR or BIN file now reads the `.env` files in its runtime directory. Real environment variables win. The command refuses a file that other users can change, and a file cannot set the runtime paths or the safety switches. See [build-packaging.md](docs/build-packaging.md#environment-variables) and [UPGRADE.md](UPGRADE.md#env-files-next-to-a-phar-or-bin-file-are-read) (#1327)
- `status`, `stop`, `reload`, `restart` and `connections` now find a server that runs from a PHAR with the default `pid_file` and `getProjectDir()` (#1328)
- `APP_DEBUG=false` no longer turns debug on in a PHAR or BIN file (#1329)
- A new PHAR or BIN file in the same directory no longer uses the cache of the old one. See [UPGRADE.md](UPGRADE.md#each-build-of-a-phar-or-bin-file-has-its-own-cache) (#1330)
- With `WORKERMAN_RUNTIME_DIR` and no PHAR, `status`, `stop` and the other commands now use the same PID file as `start`. See [UPGRADE.md](UPGRADE.md#workerman_runtime_dir-applies-to-each-command) (#1328)
- A large file is no longer cut when the client uses HTTP/1.0 or sends `Connection: close`, or when the worker drains. The server closes the connection after the last byte. A range of 2 MB or more no longer leaves the connection marked as busy (#1112)
- A `204` or `304` response of the application no longer gets a `Content-Length: 0` and the default `Content-Type` (#1279)
- `CompressionMiddleware` now finds an entity tag with a comma in `If-None-Match` (#1279)
- The server now starts when the kernel overrides `getCacheDir()` and `APP_CACHE_DIR` is not set. The config cache is read from the cache directory of the kernel. See [UPGRADE.md](UPGRADE.md#the-config-cache-is-in-the-cache-directory-of-the-kernel) (#1264)
- In debug mode, the first `start` after a change in a PHP config file, an imported file or an `#[AsTask]` attribute now uses the new configuration. See [UPGRADE.md](UPGRADE.md#in-debug-mode-each-start-boots-the-kernel-to-build-the-config-cache) (#1257)
- In debug mode, a change of a task, a process or a Messenger transport outside `workerman.yaml` now applies at the next `start` (#1295)
- **Breaking**: output of the application in an HTTP worker no longer breaks later native sessions of the worker. The server catches the output and logs it instead. This does not work when code closes all output buffers and then writes text. The server then logs a warning and replaces the worker. See [UPGRADE.md](UPGRADE.md#output-of-an-http-worker-goes-to-the-log) (#1331)
- One `echo` or PHP warning on the screen no longer switches Early Hints off for the rest of the worker life (#1297)
- `start` and `restart` print the reason on STDERR when the server cannot listen, also with `-d`. `restart` no longer prints `Workerman restarted.` after a failure (#1258)
- The port check before the start now also checks `https://` servers (#1258)
- `restart --zero-downtime` through `public/index.php` no longer stops the server without `-d`, and no longer starts one when no server runs (#1258)
- The messages about a failed start of a worker hide passwords (#1254)
- An HTTP worker that cannot start now waits longer before each new try, also with `restart.delay: 0`. It recovers when the cause is gone (#1254)
- A service in `middlewares` that does not implement `MiddlewareInterface` now fails the build of the container (#1254)
- The scheduler log names a wrong cron expression or a missing `dragonmantank/cron-expression`, not `Invalid interval` (#1332)
- A graceful stop or reload no longer waits for idle keep-alive connections. A busy client gets `Connection: close` and moves to another worker. See [UPGRADE.md](UPGRADE.md#a-graceful-stop-or-reload-closes-idle-connections) (#1267)
- A reload with `reuse_port: true` on Linux now answers the connections that wait in the queue of the old worker, also for `max_requests` and the other reload strategies. See [UPGRADE.md](UPGRADE.md#a-reload-with-reuse_port-answers-the-queued-connections) (#1322)

### Security

- `StaticFilesMiddleware` now checks a cached path again before each answer, so the symlink rules also apply to a cached file (#1109)
- With `$followSymlinks: true`, the target of a pre-compressed file that is a symlink must now pass the list of blocked files and `$allowedExtensions` (#1109)
- **Breaking**: `workerman:build:phar` now stops when an `exclude_patterns` entry fails with a PCRE error, for example at the backtrack limit. Before, the file went into the PHAR. The check for nested quantifiers now also reads the groups after `(?<=` and `(?<!`. See [UPGRADE.md](UPGRADE.md#exclude_patterns-that-fail-now-stop-the-build) (#1110)

## [0.36.0] - 2026-12-26

### Added

- New page [migration-from-php-fpm.md](docs/migration-from-php-fpm.md): what changes for an application that moves from php-fpm (#892)
- New page [exceptions.md](docs/exceptions.md) lists every exception type of the bundle, when it is thrown and what you do (#894)

### Changed

- [build-packaging.md](docs/build-packaging.md#runtime-environment) has a new section about the directories, environment variables and cache of a PHAR or BIN file. The `build` keys are now in [configuration.md](docs/configuration.md#build) (#893)
- The README is short and links to the full [documentation index](docs/README.md). The comparison with the upstream bundle is now in [fork-differences.md](docs/fork-differences.md) (#895)
- The user documentation has shorter and clearer sentences (#897)

### Fixed

- The docs no longer say that a PHAR or BIN file reads a `.env` file next to it, or that `APP_CACHE_DIR` and `APP_LOG_DIR` have no effect there (#893)

### Internal

- The CHANGELOG has an `### Internal` subheading for changes that users do not notice. `bin/check-changelog.php` fails when it is not the last subheading of a version (#896)
- `ExceptionsDocTest` keeps [exceptions.md](docs/exceptions.md) in step with `src/Exception` (#894)
- `composer lint` warns about sentences over 25 words in the user pages. The warning never fails lint (#897)
- `DocsIndexTest` fails when a page in `docs/` is missing from the documentation index (#895)

## [0.35.0] - 2026-12-26

### Added

- **Breaking**: on by default with `doctrine/doctrine-bundle`: HTTP workers now roll back a transaction that a request left open and close a dead database connection before a request. The new option `integrations.doctrine` sets the check interval or turns this off. See [configuration.md](docs/configuration.md#doctrine) and [UPGRADE.md](UPGRADE.md#doctrine-transactions-end-with-the-request) (#918)
- On by default with `sentry/sentry-symfony`: each HTTP request has its own Sentry scope, also for Workerman middlewares, and a worker that stops flushes the client. The new option `integrations.sentry` turns this off. See [configuration.md](docs/configuration.md#sentry) (#1000)
- HTTP workers now send `WorkerStartedEvent` after the kernel boots and `WorkerStoppingEvent` when they stop. A listener that throws is logged and the worker continues. See [events.md](docs/events.md#http-worker-events) (#920)
- The `warm` option lists services that each HTTP worker builds when it starts, before the first request. Private services work too. A service that throws is logged, and an unknown ID stops the container build. See [configuration.md](docs/configuration.md#warm) (#1009)
- The new `workerman.messenger` list runs Symfony Messenger consumers in their own processes, next to the HTTP server, also for `scheduler_default`. Each process runs `messenger:consume`, so retries, the failure transport and the service reset work. `symfony/messenger` stays optional. See [messenger.md](docs/messenger.md) (#995)
- New option `log_file_max_size`: the size at which Workerman cuts `log_file` and deletes the older half. `0` never cuts the file, for use with logrotate. Without the option, the limit stays 10 MB. See [configuration.md](docs/configuration.md#log-file-size) (#1005)
- New command `workerman:debug:state`, only in debug mode: it lists the shared services that write their own properties after the construction and are not reset between requests. The list contains hints and is not complete. See [commands.md](docs/commands.md#workermandebugstate) (#1006)
- `start` and `restart` now write a warning to the log when a cache pool uses `cache.adapter.apcu` and the loaded `apcu` extension is off for CLI. The docs show how to [share data between workers](docs/troubleshooting.md#share-data-between-workers) with APCu (#1012)
- An interval task can run one time right after the scheduler starts, with `immediate: true` in `#[AsTask]` or in the `workerman.task` tag. A crash of the scheduler does not repeat the run before one interval is over. See [scheduler.md](docs/scheduler.md#run-right-after-the-start) (#1001)
- A task with `lock: 'shared'` runs on one replica only, with a `symfony/lock` factory from `workerman.scheduler.lock_factory`. See [scheduler.md](docs/scheduler.md#more-than-one-replica) (#998)
- `workerman.scheduler.enabled` and `workerman.processes.enabled` turn the scheduler or the supervised processes off on a replica (#998)
- New `async` option for `#[AsProcess]` and the `workerman.process` tag. The method gets the `Worker`, sets up timers or connections and returns, and the event loop keeps the process alive. An exception in a timer or connection callback dispatches `ProcessErrorEvent` and the process starts again (the restart delay is off by default), and a stop or reload closes the connections and removes the timers. See [supervisor.md](docs/supervisor.md#processes-on-the-event-loop) (#1003)
- New server option `health_check`: a path that answers `GET` and `HEAD` with 200, or with 503 while the worker stops, without the application. Off by default. See [health-check.md](docs/health-check.md) (#921)
- New server option `access_log`: one line for each request with time, client address, method, path, status, body bytes and milliseconds. No query string and no header values. Off by default. See [access-log.md](docs/access-log.md) (#924)
- New server option `max_execution_time`: a request that takes longer gets `503` (or a closed connection), one log line and a new worker. Off by default. A blocking socket read, `curl_exec()`, a SQLite lock wait or a similar call is stopped only after it returns. If it then throws, the worker stops when the request ends. An expiry counts for `restart.delay`. See [configuration.md](docs/configuration.md#max-execution-time) (#919)
- New reload strategies `ttl` (with `jitter`) and `idle_ttl` restart HTTP workers after a time, never during a request. Both are off by default. See [reload-strategies.md](docs/reload-strategies.md#ttl) (#1008)
- `workerman:server status --format=json` prints the status as one JSON document with stable keys. The exit code is 0 when the server runs, 3 when it does not run and 1 on an error. A worker that gives no answer is in the list with `answered: false`. See [commands.md](docs/commands.md#status-as-json) (#922)
- On by default with `open-telemetry/sdk`: the bundle sends the last spans before an HTTP worker, a scheduler, a scheduler task, a supervised process or a Messenger consumer ends. Without a tracer provider nothing changes. With a slow collector, a stop can take up to `stop_timeout` seconds longer, and then the process is killed with `SIGALRM`. A scheduler task can send a span of the scheduler again. The new option `integrations.opentelemetry` turns this off. See [opentelemetry.md](docs/opentelemetry.md) (#1014)
- `workerman:server restart -d --zero-downtime` starts the new server next to the old one and stops the old one only when the new HTTP workers listen. It works on Linux, for daemons with `reuse_port: true`. See [deployment.md](docs/deployment.md#restart-without-downtime) (#997)

### Changed

- An HTTP worker now shuts the kernel down when it stops or reloads, so the `shutdown()` method of each bundle runs (#920)

### Fixed

- `docs/troubleshooting.md` now names the right reset interface, `Symfony\Contracts\Service\ResetInterface` (#1006)
- Two runs of a scheduled task could overlap when a run that ended deleted the task PID file at the same moment (#1230)
- The scheduler could block the first run of a task with its own lock, and the run was skipped (#1230)

### Security

- `start` and `restart` now stop with an error when root starts the server and it cannot use the PID, log or stdout file. (#1323)
- In daemon mode, the PID, status, log and stdout files are no longer world-writable. (#1323)
- The documentation now says when an application can trust the `X-Sendfile-Type` request header, and the proxy examples remove this header of the client. Check your proxy if your application calls `BinaryFileResponse::trustXSendfileTypeHeader()`. (#1323)
- The `ETag` of a static file uses a hash of the file path that is keyed with `kernel.secret`. All `ETag` values change once, so clients download each cached file again. (#1323)
- The answer to a `HEAD` request never has a body now, also when a middleware returns one or an exception stops the request. (#1323)
- A client that sends many requests at once now gets one complete response for each request, in order. A client that does not read the responses can be disconnected. See [pipelining](docs/http-server.md#pipelining). (#1323)
- **Breaking**: `REMOTE_ADDR` of an IPv6 client has no brackets now, and an IPv4 client of an IPv6 listener has its IPv4 address. The same applies to `$request->connection->getRemoteIp()`. See [UPGRADE.md](UPGRADE.md#the-client-address-has-no-brackets) (#1323)
- When root starts the server and another user can change the directory of the PID, fingerprint, stdout, log or status file, the server now writes the file with the rights of that user. Ownership of these files can change. See [UPGRADE.md](UPGRADE.md#runtime-files-in-a-directory-that-another-user-can-change) (#1323)

## [0.34.0] - 2026-12-26

### Changed

- `file_monitor` now watches `.env`, `.env.local`, `.env.local.php`, `.env.<environment>` and `.env.<environment>.local` by default, and in debug mode each worker reads the `.env` files again when it starts. So a reload makes a new value visible. See [UPGRADE.md](UPGRADE.md#file_monitor-watches-the-env-files) (#1011)
- **Breaking**: `start` and `restart` now stop with one error if the `root_dir` of a server with `serve_files` does not exist, or if the root of a `StaticFilesMiddleware` from `_defaults.bind` or a parent definition does not exist. Before, the workers of that server restarted again and again. See [UPGRADE.md](UPGRADE.md#a-missing-static-files-root-stops-the-start) (#977)
- **Breaking**: `max_requests.requests` must be at least 1 and `dispersion` must be from 0 to 100. Other values now fail at boot. See [UPGRADE.md](UPGRADE.md#max_requests-values-are-validated). Thanks @rootsiemen (#1123)
- **Breaking**: `Runner::run()` now throws `CacheWarmupException` if the cache re-warm fails after an environment change. A `WorkermanExceptionInterface` or `\RuntimeException` catch handles this exception. The exception keeps the original failure as its previous exception. See [UPGRADE.md](UPGRADE.md#runner-throws-cachewarmupexception-if-the-cache-re-warm-fails) (#1040)
- `MasterFingerprintTest` now verifies that the code closes the stream before it removes the temporary file. (#1177)
- Lint: the PHPStan cognitive-complexity limit is now 30 per function or method (it was 40). `bin/check-changelog.php`, `bin/check-upgrade-exceptions.php` and a `GithubWorkflowsTest` method were split into smaller functions without a behaviour change. (#1198)

### Fixed

- `StaticFilesMiddleware` now handles conditional requests as RFC 9110 says. It ignores `If-Modified-Since` when the request has `If-None-Match`, and when the value is not an HTTP date. A `W/` entity tag now matches, and an entity tag without quotes does not. A 304 answer has the `ETag`, `Last-Modified`, `Cache-Control` and `Vary` of the 200 answer, and `CompressionMiddleware` does not change it. The `ETag` now includes the file size, so each client cache gets each static file again one time after the upgrade. A worker also sees a changed file after it sent a 304 (#904)
- `StaticFilesMiddleware` now reads an upper-case `Q=` in `Accept-Encoding`. Before, `gzip;Q=0` still got the pre-compressed file (#999)
- A cut `StreamedResponse` no longer runs its callback to the end. A refused chunk now stops the callback with an internal error, at the latest at its next `echo`, so a long generator no longer blocks the worker. A PHP function such as `fpassthru()` first runs to its end. See [http-server.md](docs/http-server.md#files-and-streamed-responses) (#955)
- A reload (also from the file monitor) no longer starts a restart loop when a static files root directory was deleted. The old workers continue and the log shows why (#977)
- The server now does the check of the static files root also in a PHAR, for a path outside of the archive. It writes a warning to the log when the path of a middleware uses an `%env()%` value and thus has no check (#977)
- The server now destroys a closed connection that still has data to send, after one more timeout window in which it could send no bytes. Before, a client that stopped reading a big download kept the socket, the send buffer and the file handle open until the worker stopped. A very slow client can now lose the end of a large response; a higher `keepalive_timeout` prevents this (#952)
- A failed SFX extraction now removes only the files and directories that it created. Files that existed before stay, but they can have the new content. Thanks @rootsiemen (#1180)
- The server now rejects a `local_cert` / `local_pk` pair that does not parse or does not match, with an error that names the files. Thanks @rootsiemen (#1183)
- A non-2xx `BinaryFileResponse` (404, a 416 from a bad `Range`) now has an empty body and `Content-Length: 0` instead of the whole file. Thanks @rootsiemen (#1032)
- `SfxDownloader::fetch()` now converts a `ZipArchive::extractTo()` warning into a `RuntimeException` that names the entry, and the extraction rollback and archive cleanup also run when a throwing error handler is installed, so a failed extraction can no longer leave extracted entries and the bad archive on disk (#1181)
- `bin/check-exception-usage.php` and `bin/check-upgrade-exceptions.php` now reject an empty `--root=` value with exit code 2 and a usage hint instead of resolving it to the working directory via `realpath('')` and silently checking the wrong tree; `ExceptionUsageLintTest` and `UpgradeExceptionsLintTest` cover the empty-value case (#1044)
- `PharHelper::resolveRuntimePath()` now rewrites a path to the runtime directory only when it is exactly the project directory or starts with it followed by a `/`, so a sibling directory that merely shares the name prefix (e.g. `/application/...` with project directory `/app`) is left unchanged instead of being rewritten to `/runtime...` (#914)
- `BinaryFileResponseStrategyTest` now covers the X-Accel-Redirect hand-off branch (prepare() maps the file path via `X-Accel-Mapping` to the `X-Accel-Redirect` URI, the bundle hands it over with the prepared Content-Length and no body, and throws `LogicException` when the mapping is absent) and pins a 1xx case (103) in `emptyStatusProvider` plus the GET-path test, so the documented claim that 1xx statuses take the bodyless path is verified (#1034)
- `bin/check-upgrade-exceptions.php` no longer reports a namespace-qualified third-party exception type (e.g. `Symfony\...\NotFoundHttpException` in a `use` line, without a leading backslash) as undeclared: only names in the `CrazyGoat\WorkermanBundle\...` namespace are checked, and `use X as Y;` aliases plus every type of a multi-catch clause are now scanned; the `bin/README.md` and CHANGELOG wording for the inline-span matching now says exactly what the code does (#1105)
- `StaticFilesMiddleware` now decodes the request path once with `rawurldecode()` before lookup, so percent-encoded file names (`/hello%20world.txt`, percent-encoded UTF-8 names) are served instead of falling through to the application with a 404; `%2e%2e`, `%00` and double-encoded sequences are still blocked by the existing guards (#905)
- `Runner` now refreshes the configuration cache after a change to a tracked environment variable, even if Symfony already built the container. (#1037)
- `Runner::getCacheDir()` now initializes the kernel before it reads `APP_CACHE_DIR`. It uses the value that the kernel factory sets. (#1166)
- `MasterFingerprint::writeTo()` now names the temporary file in the exception and error log if it cannot rename or remove the file. (#1176)
- For media types other than `multipart/form-data`, the converter now passes parsed POST fields to Symfony when Workerman detects a multipart boundary. `getContent()` returns an empty string, as it does for `multipart/form-data`. The converter does not change the `Content-Type` header or upload validation (#1113)

### Security

- Each HTTP response now gets only the headers of its own request. The bundle sends a copy of the response object, so a middleware can return the same object for many requests. Headers that stay on a connection after a request, for example from the native Workerman session, are removed before the next request. Streamed, `HEAD`, 204 and 304 answers now send the native session cookie of their own request; a session that a stream callback opens cannot send its cookie (#1289)
- When root starts the server, it now changes the `restart/` state directory of the restart delay only if no other user can redirect that work. When the workers cannot use that directory, the server runs without the delay and writes a warning to the log. The bundle now only adds the search permission to the PID directory and removes none. See [UPGRADE.md](UPGRADE.md#the-restart-delay-needs-a-state-directory-that-is-safe-to-use) and [supervisor.md](docs/supervisor.md#restart-delay) (#1289)
- When root starts the server with a Unix socket, it now writes a warning to the log if a user other than root can change a directory in the socket path. See [security.md](docs/security.md#unix-socket-directory) (#1289)
- HTTP workers now run in the Symfony web mode: the bundle sets `APP_RUNTIME_MODE=web=1&worker=1` in each of them if you did not set the variable. So Symfony uses its web error pages there, also after a `bin/console` start. See [UPGRADE.md](UPGRADE.md#http-workers-run-in-web-mode) (#1289)
- **Breaking**: when root starts the server, `start` and `restart` now stop with an error if the system does not know the `user` or `group`, or if the process cannot switch to them. A worker that still has the IDs of root instead of them stops the server before it runs application code. See [UPGRADE.md](UPGRADE.md#an-unusable-user-or-group-stops-the-start) (#1289)
- `RequestConverter` now rejects a header name that contains a control character with `MalformedRequestException` (HTTP 400), and the method check now rejects a trailing newline. Thanks @rootsiemen (#1117)

### Added

- `servers[].proxy_protocol` reads the PROXY protocol header (v1 and v2) from the load balancers in `trusted_sources`, so `REMOTE_ADDR` and `REMOTE_PORT` are the address of the client behind a TCP load balancer. It is off by default and works only with `http://`. See [http-server.md](docs/http-server.md#proxy-protocol) (#1013)
- A new option `event_loop` (`auto`, `select` or `event`) chooses the event loop of all processes. The default `auto` keeps the behaviour of Workerman. `start` and `restart` stop with an error when `event` has no `ext-event`. See [configuration.md](docs/configuration.md#event-loop) (#1015)
- A server can set more TLS options in `ssl_options`: `passphrase`, `cafile`, `verify_peer`, `crypto_method` (the minimum TLS version), `ciphers` and `disable_compression`. See [security.md](docs/security.md#more-tls-options) (#923)
- `restart` now checks the certificate, the key and `ssl_options` of each `https://` server before it stops the old server. Before, a bad certificate stopped the old server and the new one did not start (#923)
- When root starts the server with another `user`, the start now fails if that user cannot read `local_cert`, `local_pk` or `ssl_options.cafile`. Before, such a server started and refused every client (#923)
- An encrypted private key without a passphrase no longer makes OpenSSL ask for it on the terminal, also not after the key file was replaced while the server runs (#923)
- New option `x_sendfile`, off by default. With it, the server sends a file for a `200` response with an `X-Sendfile` or `X-Accel-Redirect` header, only from the directories in `x_sendfile.roots`. It removes `X-Sendfile` and `X-Accel-Redirect` from every response. See the [security note](docs/security.md#x-sendfile-and-x-accel-redirect) (#1017)
- An entry of `file_monitor.source_dir` can be a single file, also a file that is created later. An absent entry now writes a warning to the log, except for a `.env` file. See [reload-strategies.md](docs/reload-strategies.md#what-source_dir-takes) (#1011)
- `workerman:server start` and `restart` have the options `--listen`, `--processes`, `--max-requests` and `--server`. They replace the YAML values for one run and do not change the config cache. See [commands.md](docs/commands.md#values-for-one-run) (#1010)
- New option `servers[].max_connections`: a worker with that many open connections accepts no new one until a connection closes. The default is `null` (no limit). With `reuse_port: true`, a client can wait for a full worker while other workers are free. See [http-server.md](docs/http-server.md#connection-limit) (#1002)
- A server can listen on a Unix socket: `listen: 'http+unix:///run/app/app.sock'`, with the new server options `socket_mode` (default `0660`), `socket_user` and `socket_group`. The server removes an old socket file at start, but never a socket that another server uses. See [reverse-proxy.md](docs/reverse-proxy.md#unix-socket) (#991)
- `CompressionMiddleware` compresses responses with gzip. It is opt-in and needs `ext-zlib`. Read the BREACH note before you enable it. See [middlewares.md](docs/middlewares.md#compression-middleware) (#999)
- `StaticFilesMiddleware` can serve pre-compressed `.br` and `.gz` files with the `$precompressed` argument. Thanks @rootsiemen (#1007)
- New server option `early_hints` (default `false`). When it is on, `AbstractController::sendEarlyHints()` sends a `103 Early Hints` response with the `Link` headers to HTTP/1.1 clients before the final response. Check your proxy first. See [http-server.md](docs/http-server.md#early-hints-103). Thanks @rootsiemen (#1018)
- A [Development](docs/development.md) page: a `when@dev` config, the Symfony profiler and toolbar in workers, and Xdebug. An end-to-end test with `symfony/web-profiler-bundle` checks that each request has its own saved profile (#1004)
- New server options `servers[].socket.backlog` and `servers[].socket.ipv6_v6only`. The kernel cuts `backlog` to its limit (Linux: `net.core.somaxconn`). See [http-server.md](docs/http-server.md#socket-options) (#1016)
- New option `max_send_buffer_size`: it raises the send buffer of each connection, which is 1 MB in Workerman. See [http-server.md](docs/http-server.md#send-buffer) (#1016)

## [0.33.0] - 2026-12-03

### Added

- The test daemon ports are configurable with `WMB_PORT_HTTP`, `WMB_PORT_SECOND` and `WMB_PORT_THIRD` (defaults unchanged: 8888, 9999 and 9991). `tests/App/TestPorts.php` is the single source for the kernel, the readiness checks, the wait script and every test client, so parallel host worktrees no longer clash; the readiness check follows `WMB_LISTEN_ADDR` and supports bracketed IPv6, a custom port set caches per bind address, and `bin/docker-test-worktree --publish` forwards the overrides and maps the resolved ports; see `AGENTS.md` and `CONTRIBUTING.md` (#868)

### Changed

- Test coverage: the test app enables Symfony sessions; SessionTest proves that a request without the session cookie cannot see another request's value on the same single-worker server and that migrate() issues a new id, and docs/troubleshooting.md explains the request scope (#930)
- CI now builds a PHAR from the `e2e/` application and boots, reloads, restarts and stops it, failing on a non-zero exit or a missing HTTP response; the container creates `PharCapabilities` through `probe()` so the build command boots, and the old `test:build:bin` script is renamed to `test:build:bin:options` because it only tests command options (#937)
- Test coverage now includes code that runs in fixture subprocesses and in the test daemon: those processes write serialized coverage to `var/coverage-subprocess/`, and `bin/merge-coverage.php` merges it into the Clover report before the threshold check (#931)
- Test suite: the source-text assertions listed in #936 are replaced by behaviour tests or removed where a behaviour test already exists, and `TaskTest` no longer tests PHP `flock()` directly; the PHAR-mode file monitor skip is now proved through `createWorkers()` (#936)
- Lint: PHPStan now caps cognitive complexity with `tomasvotruba/cognitive-complexity` 1.3.0 at 40 per function or method and 150 per class, for every analysed path; the limit is inclusive, closures count into the enclosing method, and there is no baseline or ignore, so the limits only go down. `ExcludePattern`'s nested-quantifier guard (the ReDoS check for `exclude_patterns`), `bin/check-upgrade-exceptions.php`, `bin/kb-lint.php` and the `ServerWorker` constructor (its worker callbacks and the idle-connection sweeper are now private methods) were split into smaller functions without a behaviour change; see `CONTRIBUTING.md` (#1198)
- Comments: a custom php-cs-fixer rule `CrazyGoat/no_narrative_comments` (`tools/php-cs-fixer/`) now runs over all PHP in the repository (`src/`, `tests/`, `benchmarks/`, `bin/`, `e2e/`, `tools/` and the root tool configs). Docblocks keep only bare `@param`, `@param-out`, `@return`, `@throws` and `@var` types, `@deprecated`, `@internal` and `@see <target>` without descriptions, and `@phpstan-*`, `@psalm-*` and `@template*` verbatim; `//`, `#` and `/* */` comments are removed unless they are tool directives (`@phpstan-ignore*`, `@codeCoverageIgnore*`, `phpcs:`, `@psalm-suppress`). `composer lint` fails on a violation and `composer lint-fix` removes it. The existing narrative comments (about 8,100 lines) were removed, PHPUnit doc annotations were migrated to attributes and PHPBench annotations to `PhpBench\Attributes`. `LICENSE` now carries the symfony/scheduler MIT notice for `JitterTrigger`, whose `@author` tag was the only attribution; see `CONTRIBUTING.md` (#1194)
- **Breaking**: the bundle now requires Workerman 5.2 or newer (`workerman/workerman: ^5.2`) instead of `^5.0`. The 10 MB `workerman.log` cut-off that the logging and deployment docs describe exists only from Workerman 5.1.4, and CI tests the 5.2 line, so a 5.0.x install behaved differently from the documentation; see [UPGRADE.md](UPGRADE.md#upgrading-to-033) ([#993](https://github.com/crazy-goat/workerman-bundle/issues/993))
- Test coverage: `SfxDownloader` extraction rollback now covers a mid-extraction failure on a later entry (the extracted entries and their auto-created parent directories are removed, the pre-existing tree is left alone), the `error_log()` warnings for a symlink, an empty directory and a file that cleanup cannot remove, and the short-write guard in `writeStream()` ([#933](https://github.com/crazy-goat/workerman-bundle/issues/933))
- Test coverage: `ServerWorkerTest` now asserts the Workerman `Worker` settings copied from the server config — `name`, listen address, `user`, `group`, `count` (an explicit `processes` and the `Utils::cpuCount() * 2` default), `transport` (`ssl` for `https`, `tcp` otherwise), `reusePort` and the TLS context `local_cert` / `local_pk` — instead of only checking that construction does not throw (#935)
- Test coverage: the `ProcessStartEvent`, `TaskStartEvent` and `ProcessErrorEvent` getters, including `ProcessErrorEvent::setError()`, and the `Utils::reload(reloadAllWorkers: true)` parent-process signal path now run in CI (#942)
- Test coverage: `MasterFingerprint::writeTo()` directory-create, temp-open, chmod, write and rename failures are covered, including temp-file cleanup (the `fclose() === false` condition cannot be forced through a user stream wrapper without a production seam); `ServerManager::writeMasterFingerprint()` skip, success and failure paths and the grpc start-up warnings are covered ([#941](https://github.com/crazy-goat/workerman-bundle/issues/941))
- Test coverage: `StaticFilesMiddleware` now tests a missing root directory, an `If-None-Match: *` request and the refresh of an expired realpath cache entry ([#940](https://github.com/crazy-goat/workerman-bundle/issues/940))
- Test coverage: a `services_resetter` whose `reset()` throws is covered over two requests — both responses stay correct, the error is logged with the Throwable, and the resetter runs once per request — and `ServerManager::prepareWorkerStart()` is covered for `start`, `start -d` and `restart -d -g`, including `Worker::$command`, daemon mode and the reset of signal handlers to `SIG_DFL` ([#939](https://github.com/crazy-goat/workerman-bundle/issues/939))
- Test coverage: a reload verdict is now proved end to end. The `HttpRequestHandlerTest` reboot path installs a temporary counting `SIGUSR1` handler and asserts exactly one signal for a true verdict, none for a false one and one on the handled-error path; `MaxRequestsReloadE2ETest` starts a real single-worker server on a free ephemeral port with the `max_requests` strategy and asserts that the worker PID changes after the third request ([#934](https://github.com/crazy-goat/workerman-bundle/issues/934))
- Test coverage: the non-Linux `ps` paths in `ProcessInspector` — parent PID, process command, liveness, process state and the non-Linux `matchesFingerprint()` branch — now run on Linux CI through an injectable `ps` runner and platform seam, with normal, empty, zombie, garbage and failed `ps` output covering every lifecycle decision and the exact `ps` argv pinned per call site. The documented exception is the non-Linux identity check: an unavailable or unrecognised `ps` is treated as alive and matched, so `stop` still works on hosts with `exec()` disabled ([#932](https://github.com/crazy-goat/workerman-bundle/issues/932))
- Test coverage: `PharBuilder` now rebuilds over an existing archive, falls back to the default `App\Kernel` stub and reports an uncreatable build directory; the new `PharFileFilterTest` covers `includeTests`, folder excludes, blank/`'0'` entries and the project dir itself; `BuildPharCommand` covers `--include-tests` ([#938](https://github.com/crazy-goat/workerman-bundle/issues/938))

### Fixed

- The PHAR stub now publishes `APP_CACHE_DIR` and `APP_LOG_DIR` through `$_SERVER`, `$_ENV` and `getenv()`, keeps a user-provided value, and falls back to the runtime directory, so a plain `MicroKernelTrait` kernel writes cache and logs outside the read-only archive; the e2e app no longer overrides those paths ([#916](https://github.com/crazy-goat/workerman-bundle/issues/916))
- `docs/build-packaging.md` no longer claims the PCRE limits for `build.exclude_patterns` are set around every `preg_match` call (they are set once per filtering pass since #568), and `docs/security.md` gains a ReDoS section for exclude patterns (#1196)
- `SymfonyController` now logs the Throwable itself (under the `exception` context key) when a `services_resetter` reset fails, instead of only the exception message, file and line, so PSR-3 loggers such as Monolog keep the stack trace (#1189)
- `servers.*.processes` values below 1 are now rejected at config validation: `0` and negative values used to pass and were then silently clamped to one worker by Workerman, hiding a typo (#1182)
- `bin/docker-test-worktree` now works in a real linked git worktree: it mounts the repository's common `.git` dir (from `git rev-parse --git-common-dir`, resolved when relative, with the caller's git environment cleared) read-only at its host path so `git ls-files` succeeds in the container, removes the whole `var/cache/<env>` (all envs, not only the workerman config cache) before and after a run (also on failure), refuses a symlinked `var/cache` and removes a symlinked env dir as a link so cleanup never follows it outside the worktree, and the image reuses an existing group when the host GID is taken (macOS GID 20), so `groupadd` no longer fails (#867)
- `UtilsTest` now restores the SIGUSR1 handler it saved instead of resetting it to `SIG_DFL`, and its `tearDown()` asserts that the bootstrap's `SIG_IGN` guard is still in place, so a later test that sends SIGUSR1 can no longer kill PHPUnit under a random test order ([#915](https://github.com/crazy-goat/workerman-bundle/issues/915))
- The non-Linux fingerprint check now compares the UID of the target PID, read via `ps -o uid= -p <pid>`, instead of the caller's own UID from `posix_getuid()`: a different process that reused the recorded PID previously passed the check whenever it ran under the same user. When `ps` cannot read the target UID (for example `exec()` disabled), the check falls back to the current process UID, so `stop` still works on those hosts; start time stays unavailable on non-Linux, so this is PID + UID verification, not full identity ([#1188](https://github.com/crazy-goat/workerman-bundle/issues/1188))
- `bin/docker-test-worktree` now parses its arguments before touching Docker: `--help` works without Docker installed, the image auto-build runs after the worktree is resolved and the port overrides are validated, and it builds the requested worktree instead of the caller's directory, refusing clearly when the worktree has no `Dockerfile` (#1161)
- `Utils::reload()` no longer fails silently when the signal cannot be delivered: it returns false and writes an `error_log()` warning when `posix_kill()` cannot signal the target process (dead or unpermitted parent), and returns true when the signal is delivered (#1170)

## [0.32.0] - 2026-11-06

### Added

- `workerman.restart` adds an exponential restart delay for supervised processes and for HTTP workers whose kernel boot fails: `delay`, `max_delay`, `max_failures` and `healthy_after`, with per-process `restartDelay` / `maxRestartDelay` (`restart_delay` / `max_restart_delay` tag attributes) overrides. State is kept per worker slot in `var/run/restart/`, a run at least `healthy_after` seconds long resets the counter, an intentional reload forgets the slot, the wait reacts to stop and reload signals, and one "unhealthy" line is logged per slot at `max_failures`. `delay: 0` keeps the old behaviour (#994)
- `graceful_sigterm` (default `false`) treats `SIGTERM` like `SIGQUIT`, so Docker and Kubernetes can let a running request finish; `graceful_stop_timeout` (default `30`) kills the workers after that time. The Docker example uses `STOPSIGNAL SIGQUIT`; the deployment docs explain the timeout interaction with `terminationGracePeriodSeconds` (#910)

### Removed

- **Breaking**: WebSocket listeners (`ws://`, `wss://`) are now rejected at startup with a clear error instead of accepting the configuration and closing the connection on the first message; `ListenScheme` no longer exposes `Ws`/`Wss`, and the README, security and HTTP-server docs list only `http://` and `https://`. Real WebSocket support is tracked in [#909](https://github.com/crazy-goat/workerman-bundle/issues/909); see [UPGRADE.md](UPGRADE.md#upgrading-to-032) (#908)

### Fixed

- A graceful stop (`SIGQUIT`, or `SIGTERM` with `graceful_sigterm`) is bounded by `graceful_stop_timeout` (default 30 seconds): the master kills the workers after it instead of waiting forever. `workerman:server stop -g` waits for that timeout. The hung daemonize intermediate after a direct signal is tracked in #1156 (#911)
- **Breaking**: a negative task `jitter` and an integer `schedule` outside `1`–`31536000` seconds now fail at container build with a clear error instead of being silently ignored or saturating to `PHP_INT_MAX`; `docs/scheduler.md` documents the limits. See [UPGRADE.md](UPGRADE.md#scheduler-jitter-and-integer-schedule-are-validated) (#981)
- Live-server tests now fail instead of skipping when CI sets `WORKERMAN_REQUIRE_LIVE_SERVER=1`, the test scripts wait for port 9991 too, and the bootstrap reports a daemon that did not bind its port (#925)
- **Breaking**: `log_file` now rejects stream paths (`/dev/stdout`, `/dev/stderr`, `/dev/fd/1`, `/dev/fd/2`, `/dev/tty`, `/proc/self/fd/N`, `php://...`) at config time with a clear error instead of emitting a PHP warning on every log line; run the server in the foreground to send logs to stdout. See [UPGRADE.md](UPGRADE.md#log_file-rejects-stream-paths) (#985)
- `response_chunk_size` now defaults to 8192 bytes (the effective minimum) in the config, `StreamedResponseStrategy` and the docs; values from 1 to 8191 are raised to 8192, and 0 or a negative value is rejected at config time, so the default no longer contradicts the documented behaviour (#913)
- `workerman:server restart -g -d` and `start -g -d` now start in daemon mode: the daemon flag is set directly on `Worker::$daemonize` instead of relying on the first mode in the command line (#957)
- In daemon mode the bundle now keeps file descriptor 2 on `stdout_file` (`MasterWorker::resetStd()`), so a Monolog `php://stderr` handler opened after the daemon starts writes to the stdout log instead of an eventpoll fd and no longer makes requests fail with an empty reply (#990)
- In daemon mode, when the `error_log` ini setting is empty, the bundle points it at `stdout_file` when a worker starts, so worker `error_log()` lines are no longer lost (#917)
- A scheduler reload no longer lets a running task overlap with a new run: a scheduler start no longer deletes a task PID file (it only removes a symlink), so a locked file blocks the new run until the old child ends, while a stale file the process can open and owns is reused; a task child removes its own PID file while it still holds the lock, including on the `exit()`/fatal-error hand-off path, so it cannot delete a newer run's file (#973)
- Scheduler task children now end through a bare `php -n -r 'exit(<code>);'` process hand-off instead of `exit()` in the fork, so PHP shutdown (and libevent's cleanup of the inherited `EventBase`) never runs; this restores SIGCHLD reaping and stop/reload handling on the `ext-event` loop, stops the growing `<defunct>` children and avoids the signal-11 exit crash. Destructors and `register_shutdown_function()` callbacks in task children no longer run; if `pcntl_exec` is unavailable, SIGKILL is the backstop (#1023)
- `PharBuilder::build()` now validates `exclude_patterns` and `exclude_files` before creating the archive, so a rejected pattern no longer leaves a mapped `Phar` alias behind and a later build in the same process fails with `alias ... is already used` on PHP 8.5; `PharBuilderTest` covers the build sequence (#908)
- `MaxJobsRebootStrategy::shouldReboot()` now requests a reload at the selected job limit, not one request later. With zero dispersion, the limit equals `requests` (#967)
- `SfxDownloader::fetch()` now also fails fast with the directory-permissions message when a cached zip artifact sits in a destination directory that is no longer writable, instead of failing late per entry inside the extraction (a read-only directory that already holds every entry still re-extracts in place); a cached archive that does not open still reaches the poisoned-artifact cleanup path (#1052)
- `StaticFilesMiddleware` now answers `HEAD` on a static file with headers only (`Content-Length`, `Content-Type`, `Accept-Ranges`, `ETag`, `Last-Modified`, `Cache-Control`, as for `GET`) and no body, and still returns 304 on a matching `If-None-Match`; methods other than `GET` and `HEAD` (`POST`, `PUT`, `DELETE`, ...) are passed to the application instead of returning the file, so the denylist and allowlist 404 answers now apply to `GET` and `HEAD` only (#903)
- The CI matrix `sed` rewrite now matches digits in package names (`[a-z0-9-]+` instead of `[a-z-]+`), so a future `symfony/foo2bar`-style package is not silently skipped by the "Update Symfony constraints" step; `GithubWorkflowsTest` now replays the rewrite character class against every `symfony/*` key in `composer.json` (#1060)
- `bin/check-upgrade-exceptions.php` now also verifies every exception type named in `UPGRADE.md` outside the hierarchy tree — the `| Before | After |` table, per-version prose and the `use` / `catch` / `new` references in the PHP examples — against `src/Exception/`, so the table can no longer drift the way the tree did before #817; leading-backslash references (PHP built-ins like `\InvalidArgumentException`) count as external, and inline code spans are matched only when their backticks are not adjacent to another backtick, so a fenced block's closing fence cannot pair with an inline span (#1045)
- `bin/check-exception-usage.php` and `bin/check-upgrade-exceptions.php` now reject an empty `--root=` value with exit code 2 and a usage hint instead of resolving it to the working directory via `realpath('')` and silently checking the wrong tree; `ExceptionUsageLintTest` and `UpgradeExceptionsLintTest` cover the empty-value case (#1044)
- `TaskTest::testTaskIsRunning()` now waits with `Util\\Wait::until()` for a fresh scheduler timestamp (up to 10 s) instead of asserting against a single read with a fixed 4 s window, so the test no longer flakes on slow or loaded CI runners where the 1 s task tick is delayed (#1081)
- `ComposerAuditE2ETest::runAuditCommand()` now calls `markTestSkipped()` when `composer audit` fails with a network error (curl error, timeout, DNS resolution failure, refused, reset or unreachable connection) instead of failing the run, so a slow packagist.org no longer turns `ci-ok` red at random; any other unexpected exit code still fails the test, and `testNetworkErrorDetection` pins the network markers (#1080)
- `PharHelper::resolveRuntimePath()` now rewrites a path to the runtime directory only when it is exactly the project directory or starts with it followed by a `/`, so a sibling directory that merely shares the name prefix (e.g. `/application/...` with project directory `/app`) is left unchanged instead of being rewritten to `/runtime...` (#914)
- Every Guzzle client in `tests/` now goes through the shared `BoundedHttpClient::create()` factory with `connect_timeout` 0.2 and `timeout` 1 (a longer timeout wins where a test needs it; a zero or null bound is rejected), so a stalled response fails the test instead of hanging the suite; the curl client of `tests/build-phar-e2e-test.php` now also sets `CURLOPT_CONNECTTIMEOUT`; `BoundedHttpClientTest` pins the options and fails when a Guzzle client without timeouts or a `curl_init()` client without both curl timeouts is added; the `WorkermanCommandTest` copy of the helper and its per-file guard are replaced by the shared factory (#1028)
- `StreamedResponseStrategy` now sends only the head for a bodyless status (1xx, 204, 304): no `Transfer-Encoding: chunked` header, no chunks and no chunked terminator, and the stream callback never runs, so a 304 or 204 `StreamedResponse` no longer carries 5 body bytes the status does not allow (#1114)
- `BinaryFileResponseStrategy` now honours the `offset`/`maxlen` a `Range` request sets on a `BinaryFileResponse` backed by an `SplTempFileObject`, so the body contains only the requested range instead of the whole file with a 206 status and a mismatched `Content-Range` (#1115)
- `PollingMonitorWatcher` now resumes each tick at the source dir the previous tick stopped in instead of restarting at the first dir, so a later dir is reached even when an earlier dir fills the per-tick budget on its own; previously the later dir's parked iterator never got another turn and changes there were never detected (#1125)

### Changed

- Test coverage: the build-bin SFX guard (#926), `workerman:server` restart/error paths (#927), `warmUpCache()` failures (#928) and the streamed-response header-injection guards (#929) now run in CI
- Docs: the WebSocket spike decision is recorded in [docs/websocket.md](docs/websocket.md); `ws://` and `wss://` stay rejected in 0.32 (#909)
- `docs/deployment.md` "Stop time and graceful stop" and the `stop_timeout` row in `docs/configuration.md` now match the #987 fix: `stop_timeout` is the time a running request gets to end after a stop or reload without `-g`, and the table shows the new test results (#1024)
- `ProcessInspector` and `MasterFingerprint` now read their `/proc/{pid}` pseudo-files (stat, cmdline, status) through one shared internal `Util\ProcFileReader::read()` helper instead of repeating the `is_readable` + `file_get_contents` + empty-check preamble at seven call sites; fail-closed semantics (unreadable → sentinel) are unchanged at every site. The two cmdline reads now also suppress the PHP warning when the process exits between `is_readable()` and the read, as the stat and status reads already did. The ServerManager status and connections reads are not `/proc` reads and stay on their rename-then-read `consumeFile()` (#1056)
- `CacheWarmupTimeoutConfig::set()` and `CacheWarmupTimeoutConfig::parseEnvRaw()` (via `resolve()`) now throw the typed `InvalidCacheWarmupTimeoutException` at the source instead of a bare `\InvalidArgumentException`, so `Runner::__construct()` no longer needs its try/catch translation wrapper; the error message now quotes the raw input (`got "0"`) consistently across all three throw sites (#1063)
- `Runner::checkStaticRoots()` now throws the typed `InvalidStaticRootException` instead of a bare `\RuntimeException` when a configured static files root directory does not exist, so callers catching `WorkermanExceptionInterface` cover this path too (#1041)

### Security

- The development `composer.lock` now pins the remaining affected Symfony packages (`cache`, `config`, `dependency-injection`, `error-handler`, `filesystem`, `finder`, `http-kernel`, `process`, `routing`, `var-dumper`, `var-exporter`, `yaml`) at their patched 7.4.x releases, clearing the 2026-11-04 Symfony security advisories so `composer audit` in the Lint job passes again (#908)
- The development `composer.lock` now pins `symfony/http-foundation` 7.4.23 (was 7.4.17) to clear CVE-2026-108082, so `composer audit` in the Lint job passes again. The CI matrix now tests Symfony 8.1 instead of 8.0: Symfony 8.0 is end of life and every 8.0.x release is in the advisory range. The `composer.json` constraints stay; applications should update `symfony/http-foundation` to 6.4.50, 7.4.23 or 8.1.11 or later (#1094)
- `RequestConverter` now drops `X-HTTP-Method-Override: HEAD` on POST requests before the Symfony Request is built, so a POST carrying that header keeps its real POST method instead of being treated as HEAD: routing, `Response::prepare()` and the response strategies no longer emit a bodyless response that still declares the GET body length, which desynced keep-alive connections (the client sent a POST and waited for a body that never came). Other overrides (PUT, DELETE, PATCH, ...) are untouched, and genuine HEAD requests are unchanged; this matches Symfony 8.0, which ignores HEAD overrides (#1116)

## [0.31.0] - 2026-10-06

### Fixed

- `WORKERMAN_CACHE_WARMUP_TIMEOUT` is now strictly validated with `filter_var(..., FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])` in both `CacheWarmupTimeoutConfig::resolve()` and `WorkermanBundle::loadExtension()` (shared via the new `CacheWarmupTimeoutConfig::parseEnvRaw()` helper), so values like `45.9` or `60s` are rejected instead of being silently truncated by an `(int)` cast, and the error message quotes the raw input instead of the cast result (#842)
- `Runner::__construct()` now defaults `cacheWarmupTimeout` to `null` and resolves it via `CacheWarmupTimeoutConfig::resolve()`, so a direct `new Runner($factory)` honours `WORKERMAN_CACHE_WARMUP_TIMEOUT` instead of silently pinning the default; an invalid env value throws the typed `InvalidCacheWarmupTimeoutException` (#843)
- `composer.json` now declares `symfony/event-dispatcher-contracts` and `symfony/service-contracts` (`^2.5|^3.0`) instead of resolving them only transitively via `symfony/event-dispatcher` / `symfony/dependency-injection`; the CI matrix `sed` rewrite exclusion widened from `/deprecation-contracts/!` to `/contracts/!` to cover all three off-scheme packages (#808)
- `GithubWorkflowsTest` now replays the CI matrix `sed` rewrite against `composer.json` and pins that every `symfony/*` package off the framework versioning scheme is covered by a `/needle/!` exclusion (and that no exclusion is stale or overbroad), so workflow/composer drift fails locally instead of breaking the matrix (#807)
- `SfxDownloader::fetch()` now throws a `RuntimeException` naming the destination directory when a download is required but the directory is not writable, instead of failing late with a generic write error (#784)
- `SfxDownloader::writeStream()` now suppresses the raw PHP warning when the destination cannot be opened for writing and includes the underlying reason in the `RuntimeException`, mirroring `downloadWithRedirectCheck()` (#785)
- `StreamedBinaryFileResponseTest` content-type tests no longer skip when `symfony/mime` is not installed: explicit `Content-Type` headers are set before `prepare()` and the unknown-extension test covers both the `LogicException` without the Mime component and the `application/octet-stream` fallback with it; `symfony/mime` stays optional with a `suggest` entry in `composer.json` (#809)
- `composer bench` now runs PHPBench with `XDEBUG_MODE=off`, so an installed Xdebug no longer adds per-call overhead or inflates microbenchmark variance (#799)
- `ProcessInspector::killOrphanedIntermediateFork()` now accepts the parent PID captured while the master was still alive as ancestry proof (`ServerManager::stop()` passes its pre-kill read), instead of re-reading `getParentPid()` after the master died — a re-read after the intermediate reaped the master observed a gone `/proc/$master`, failed closed and leaked the intermediate. Fail-closed semantics (title check, refusal on unreadable reads) are unchanged (#790)

### Changed

- `RequestConverterBench` gains a `benchMultipartMultiRequest` subject (two flat files, a `files[]` list and a nested associative field) exercising the single-traversal upload conversion from #566 across all dispatch branches; the existing single-file `benchMultipartRequest` is unchanged (#798)
- Deduplicated `/proc/{pid}/stat` parsing (find last `)` then split) shared by `ProcessInspector` and `MasterFingerprint` into the internal `Util\ProcStatParser` helper, reused at all call sites including `getParentPid()` (#804)
- `ProcessInspector::getParentPid()` on Linux now reads the PPid from `/proc/{pid}/stat` field 4 (last-`)` split) instead of slurping the whole `/proc/{pid}/status` with a multiline regex, mirroring the `isProcessAlive()` optimization from #567 (#802)

## [0.30.0] - 2026-10-06

### Added

- `docs/logging-monitoring.md` tells where each log goes (Workerman log, stdout file, Monolog, task and process channels), how to rotate the files, how to read `status`, and how to make a health check. The Docker `HEALTHCHECK` in `docs/deployment.md` now sends a `Host` header, so it also works with `trusted_hosts`. `LoggingMonitoringDocTest` checks the config keys, the YAML examples and the links (#891)
- `docs/reverse-proxy.md` has a tested nginx config and Caddyfile, the Symfony trusted proxies and `trusted_hosts` rules, HTTPS and HTTP/2 at the proxy, the body size, timeout and keep-alive limits, and how to check the setup. `ReverseProxyDocTest` checks the config keys, the nginx block and the YAML examples (#890)
- `docs/deployment.md` says that a running request can be cut about 1 second after a stop (we saw it without the `event` extension), so it does not get `stop_timeout` seconds. `TimeoutStopSec` and the platform stop time must be at least `stop_timeout` plus 3 seconds, and `systemctl reload` returns before the new workers are up (#984)
- `docs/extending.md` says that the response strategy API is public and that a break gets a note in `UPGRADE.md` and the CHANGELOG (#878)
- `docs/deployment.md` has a tested Dockerfile (build, run, health check, stop with a request in flight), a Compose file, a Kubernetes example, and the rules for logs in a container, the stop time and gRPC. The Dockerfile examples of `docs/security.md` moved there. `DeploymentDocTest` checks the Dockerfile order, the YAML examples and the grace periods (#889)
- `docs/deployment.md` explains the host requirements, the user and group, OPcache, a systemd unit, a deploy script (`reload` or `restart`) and the config cache owner; the README text moved there. `docs/events.md` says that the error event is also sent when the configured method does not exist. `DeploymentDocTest` checks the config keys, the environment variables, the `stop_timeout` default and the unit file (#888)
- `docs/events.md` lists the four task and process events, when each is sent and the built-in log listeners; `docs/extending.md` lists the tags and explains how to write a response strategy and its priority. `EventsAndTagsDocTest` checks the events, the methods and the tags, and that the YAML examples parse (#887)
- `docs/supervisor.md` explains `#[AsProcess]`, the `workerman.process` tag, what happens when a process method ends and the `process` log channel; the README text moved there. `SupervisorDocTest` checks the attribute parameters and the YAML examples (#886)
- `docs/scheduler.md` explains `#[AsTask]`, the `workerman.task` tag, every schedule format, the fixed-rate rule, jitter, the run lock and task errors; the README text moved there. `SchedulerDocTest` checks the attribute parameters, the schedule examples and the YAML examples (#885)
- `docs/reload-strategies.md` explains every reload strategy and how to write your own; the README text and the table in `docs/troubleshooting.md` moved there. `ReloadStrategiesDocTest` checks that every strategy and every `reload_strategy` key is on the page (#884)
- `docs/http-server.md` and `docs/middlewares.md`; the README middleware text moved to them. The middleware page lists the static file headers (`Last-Modified`, `ETag`, `Cache-Control`) and the 304 rules. `HttpMiddlewareDocTest` checks the constructor arguments, the headers, the chunk size and that the middleware service examples parse and are public (#883)
- `docs/commands.md` lists `workerman:server` with all actions and options, the `connections` columns, `Utils::reload()` and both build commands; `CommandReferenceDocTest` checks that every command, long option and server action is in it (#882)
- `docs/configuration.md` lists every config key with its default and every environment variable; the README config tables moved there, and `docs/build-packaging.md` links to it (#881)
- Doc tests in `tests/Docs/`: every config key and its default must be in `docs/configuration.md`, every environment variable that the bundle reads must be in its table, and every YAML example with a `workerman:` root must pass the config tree (#881)
- Dev dependency `symfony/yaml`, used by the YAML example test (#881)
- `bin/lint.sh` runs every linter in one place (composer validate and audit, PHP-CS-Fixer, PHPStan level 8, Rector, `bin/kb-lint.php`, the CHANGELOG and exception-usage checks, `shellcheck` on all tracked shell scripts and `hadolint` on the Dockerfile) and `composer lint` / `composer lint-fix` now call it (#859)
- `bin/check-upgrade-exceptions.php` verifies that the exception-hierarchy tree in `UPGRADE.md` matches the types declared in `src/Exception/` (names and parent links), so the hand-fixed drift from #814 cannot silently return. Wired into `bin/lint.sh`, so the pre-push hook and the CI Lint job run it too (#817)
- `AGENTS.md`, `docs/release-workflow.md`, `.github/dependabot.yml` and `.github/pull_request_template.md` from the crazy-goat repository standard (#859)
- `bin/worktree-setup.sh` prepares a fresh worktree (#859)
- `docs/getting-started.md` with the requirements, install steps, a minimal config with `when@dev` and `when@prod` blocks, and the first start; the README has a short Requirements list (#879)

### Changed

- **Breaking**: `Runner::warmUpCache()` now throws `CacheWarmupException` (extends `KernelException` → `WorkermanException` → `\RuntimeException`) instead of a bare `\RuntimeException` on all seven failure paths (fork failure, waitpid failure, timeout, unexpected status, SIGTERM failure, unexpected signal, non-zero exit), so a single `WorkermanExceptionInterface` catch covers them while a `\RuntimeException` catch still works. See `UPGRADE.md` (#816)
- Docs: `docs/http-server.md` says that a file response Symfony made bodyless (a 1xx, 204 or 304 status, or the `X-Sendfile` / `X-Accel-Redirect` hand-off) sends no file and which `Content-Length` such a reply carries (#948)
- `bin/check-coverage.php` now needs the threshold argument. Without it, or with a value that is not a number from 0 to 100, it prints the usage and exits with code 2, so a caller that forgets the threshold can no longer pass the gate by accident. `composer coverage:check` already passes `80.0` (#839)
- Docs: the `StaticFilesMiddleware` example in `UPGRADE.md` has `public: true` (#884)
- Docs: the README says what `processes` defaults to: the number of CPUs times 2, and the container CPU limit is respected (#960)
- Docs: a middleware service must be `public: true`, because the server reads it from the container by its ID; the examples in the README, `docs/security.md` and `docs/middlewares.md` now say so (#883)
- Docs: the last middleware is no longer called "next to the controller"; the static files layer of `serve_files` and `root_dir` is the innermost layer, and `response_chunk_size` values below 8192 are raised to 8192 (#883)
- `docs/build-packaging.md` no longer has line numbers of the source code (#883)
- The command text moved from the README and `docs/build-packaging.md` to `docs/commands.md`; the old places link to it. `docs/commands.md` says that `-g` alone has no effect on `start` and that `-d` and `-g` should not be used together (#882)
- The getting started guide says that a worker reloads after 800 to 1000 requests and that the memory limit counts PHP memory (`memory_get_usage()`) (#881)
- The `build` example in `docs/build-packaging.md` writes the kernel class as `App\Kernel` in single quotes; the old `App\\Kernel` was wrong in YAML (#881)
- Docs fixes: `max_requests` examples use `requests: N`, the Doctrine example uses `SELECT 1` instead of `ping()`, the `memory` strategy text says `memory_get_usage()` instead of RSS, the first middleware is the outermost layer, both build commands need `phar.readonly=0`, `workerman:build:bin` lists `--phar-filename` and `--kernel-class`, and the fork text no longer claims zero per-request allocation (#880)
- The README and the config reference now say that `listen` is required: a server without `listen` does not start (#879)
- CI runs the shared `changes` and `docs` jobs, a `lint` job that only runs `bin/lint.sh`, test jobs gated on code changes and a `ci-ok` aggregator, which replaces the `ci` check (#859)
- `release.yaml` builds the GitHub Release notes from the CHANGELOG section of the tag with `gh release create --verify-tag` instead of a third-party action (#859)
- `bin/pick-issue.sh`, `bin/worktree.sh`, `bin/worktree-done.sh` and `docs/workflow.md` are the shared copies from crazy-goat/.github; the coder and review agents talk through the gitignored `findings.md` and `review.md` (#859)
- Dev dependency `guzzlehttp/guzzle` is bumped to `^8.2`; `WorkermanCommandTest` builds `NetworkException`/`NetworkTimeoutException` instead of the removed handler-context constructors (#873)

### Removed

- `docs/proof_of_work/`, `docs/process-changelog.md`, `docs/process-notices.md`, `bin/pick-issue.php` and `bin/gh-branch`; their role is taken by the shared workflow scripts (#859)

### Fixed

- `bin/install-git-hook.php` finds the hooks directory with `git rev-parse --git-path hooks`, so the installer works in linked worktrees and with `core.hooksPath` (#828)
- `Runner::__construct()` now throws `InvalidCacheWarmupTimeoutException` (extends `ValidationException` → `\InvalidArgumentException`) instead of a bare `\InvalidArgumentException` for a non-positive cache warmup timeout, so a single `WorkermanExceptionInterface` catch covers it while an `\InvalidArgumentException` catch still works. See `UPGRADE.md` (#815)
- `%env()%` values in `workerman.yaml` are no longer frozen at `cache:warmup`. The compiler pass records the used variable names, the cache warmer snapshots their values, and the server warms the cache again at start when a value changed, so `PORT` or `WORKERS` set at start win. Processors (`int:`, `bool:`, `file:`, ...) resolve like in a normal container and validation runs again on the new values. A config without `%env()%` starts from the cache as before, and a re-warm that cannot write the cache fails with a clear error instead of keeping stale values. `docs/configuration.md` and `docs/deployment.md` explain the behaviour (#996)
- A `BinaryFileResponse` that Symfony prepared as bodyless no longer sends the file. `prepare()` sets `maxlen = 0` for a 1xx, 204 or 304 status and for the `X-Sendfile` / `X-Accel-Redirect` hand-off, and Workerman reads a length of 0 as "the whole file", so a bodyless response shipped the entire file. It now emits the same bodyless response the HEAD path uses: the prepared headers, no file, and the `Content-Length` `prepare()` left (the file size for the sendfile hand-off, 0 for 1xx/204/304) (#948)
- `InotifyMonitorWatcher::start()` no longer throws a `TypeError` when `inotify_init()` fails (for example when `max_user_instances` is used up). It writes one log line and does not watch files, like when the inotify extension is missing (#836)
- `WorkermanCommandTest::testStopAndStartViaCli` uses an HTTP client with `connect_timeout` and `timeout`, and waits for the first 200 after the restart with the bounded reload probe. A stalled response now fails the test instead of hanging the suite. Two tests pin the options (#830)
- The isolated PHP subprocesses of the tests (`php -n`) now load `pcntl` and `posix` only when they are shared modules in the current PHP. Before, they failed with `pcntl_fork()` undefined on the official Docker PHP images, where pcntl is shared and posix is built in. The new helper `tests/IsolatedPhp.php` is tested for static and shared arrangements (#823)
- The tests `PharBuilderTest` and `UtilsTest` no longer use `GLOB_BRACE`, which does not exist in Alpine (musl) PHP builds and throws an error there. `PortableTestCodeTest` fails if it comes back (#813)
- The test class `FailingUnlinkStreamWrapper` declares the `$context` property, so the suite no longer prints 4 dynamic-property deprecations on PHP 8.2 and newer (#812)
- `bin/kb-lint.php --fix` no longer adds a second `## Tag index` heading when the heading is there but the index markers are missing. Lint and `--fix` now report an error with the line number, and `--fix` writes no index until the markers are added or the heading is removed (#838)
- A running request is no longer cut by `stop` or `reload` on the Select loop (no `ext-event`). Symfony Console turns on `pcntl_async_signals(true)` and the workers inherited it, so the stop signal ran in the middle of the request and `stop_timeout` did not help. The master now turns async signals off before it starts, and the scheduler registers `SIGCHLD` through the event loop. A supervised process or a task child now ends on a stop signal only when the event loop handles it (#987)
- `bin/install-git-hook.php` now fails with a message and exit code 1 when `chmod()` of the pre-push hook fails, and no longer prints success. A test covers the failure, a linked worktree and `core.hooksPath`. `CONTRIBUTING.md` says how the hooks folder is found (#829)
- The jitter of an interval schedule no longer adds up: the next run is counted from the planned time, not from the time with the jitter. Before, 200 runs of a `60` seconds schedule with a jitter of up to 30 seconds were about 3000 seconds late. A `jitter` that is not smaller than the interval can still skip a run (#969)
- `docs/troubleshooting.md` no longer says that `opcache_reset()` in a deploy script helps: a separate PHP process cannot reach the OPcache of the running server. Use `reload` (the master clears its OPcache) or `restart`. `docs/security.md` now tells to change the owner of the whole cache directory, not of one file (#888)
- A schedule that is a string of only digits, such as `#[AsTask(schedule: '60')]` or a quoted YAML `schedule: '60'`, is read as a number of seconds, like the number `60`. Before, the task was skipped with an "Unknown or bad format" error (#971)
- A string `jitter` in a task tag (for example `'30'` in YAML) no longer stops the scheduler with a `TypeError`, so that no task runs. A numeric string is cast to a number. Any other value fails at container build with a clear message. A task that cannot be set up is skipped with a log line and the other tasks still run (#970)
- A `StaticFilesMiddleware` service whose root directory does not exist now stops `start` with one clear error and a non-zero exit code, also with `-d`. The master process checks the directory before it starts the workers. Before, every worker stopped and was restarted again and again while `start -d` said `Start success.`. The check is skipped for a path with an `%env()%` value and in a PHAR (#965)
- A private middleware service no longer stops every worker at start. The services from `servers[].middlewares` are made public by the compiler pass, so `public: true` is not needed. A middleware ID that does not exist now fails at container build time with a clear message, not in a restart loop of the workers (#964)
- A slow request body on the second or a later request of a keep-alive connection is closed after `connection_timeout`, not after `keepalive_timeout`. The sweeper sees the first bytes of the new request in the receive buffer and starts the request timer (#907)
- A `BinaryFileResponse` with `deleteFileAfterSend(true)` is deleted right after the response is sent, also for files of 2 MB or more and on a keep-alive connection. Before, a small file stayed on disk until the connection closed, and a big file too, because Workerman replaced the cleanup callback. The `onBufferDrain` and `onClose` callbacks stay as a fallback (#906)
- The default number of workers respects the container CPU limit (cgroup v2 `cpu.max` and cgroup v1 `cpu.cfs_quota_us`) and does not use more than the CPUs of the host. On macOS it uses logical CPUs (`hw.logicalcpu`), not physical cores. `Utils::cpuCount()` takes an optional cgroup root for tests. In a container with a CPU limit the default is now lower; set `processes` to keep the old count (#912)
- An error inside a `StreamedResponse` callback after the head was sent no longer writes a second `500` response into the open body. The error is logged and the connection is closed (#901)
- `StreamedResponse` no longer loses data silently when the send buffer is full. The stream stops, a warning is logged and the connection is closed, so the client sees a broken body and not a body that looks complete. `StreamedResponseStrategy` takes an optional logger (#900)
- The keep-alive and connection timeouts no longer close a connection that is still sending data, for example a big file download to a slow client. A connection with no sent bytes between two sweeps is still closed (#899)
- `BinaryFileResponse` without a `Range` header now returns `200 OK` with no `Content-Range`, and a file of 2 MB or more is sent in full. Before, the Symfony length `-1` was passed to Workerman, which sent `206` and no body for big files (#902)
- A server with `serve_files: true` and `middlewares` now serves static files. Before, `withMiddlewares()` removed the static layer and every file request got a 404. The static layer is now kept apart, so the call order does not matter (#898)

## [0.29.0] - 2026-09-29

### Added

- Regression test asserting `ConfigLoader::warmUp()` keeps the produced cache directory and file non-world-writable even under a permissive umask (#779)
- `file_monitor.polling_interval` and `file_monitor.max_files_per_tick` configuration keys for the inotify-less polling fallback, defaulting to the previous hardcoded 3 s / 500 entries (#734)

### Changed

- The test bootstrap now pins a restrictive umask and hardens the daemon's `var/cache`/`var/log` trees, so `composer test` leaves no world-writable directories even when invoked with umask 0000 (#778)
- Removed the unnecessary `static` keyword from seven free-function closures in `tests/Fixtures/sigchld_test_runner.php` (#748)
- Trimmed and promoted `docs/helpers/faq.md` and `docs/helpers/decisions.md` back under the 300-line knowledge-base budget (#744)
- Documented that `StaticFilesMiddleware` is intentionally the innermost pipeline layer, so user middleware can short-circuit or decorate static-file responses (#730)
- `composer bench`'s aggregate report now shows a `set` column, so parameterised `RequestConverterBench` rows are self-identifying instead of rendering identical subject names (#736)
- CI now runs the root-only `ConfigLoader` permission tests in a dedicated root job and fails the job if they skip, so the foreign-uid/foreign-group refusal paths execute on every pull request and master push (#760)
- `StaticFilesMiddlewareBench` now includes a high-cardinality missing-path scenario that exercises realpath-cache eviction (#729)
- `ResponseConverter` now flattens the common single-value response-header case without allocating filtered copies (#741)
- With `allowed_extensions` configured, reject unallowlisted file extensions before filesystem probing while keeping ambiguous paths on the existing validation path (#732)

### Fixed

- Document the third test port (9991) alongside 8888/9999 in `docs/workflow.md`, `docs/troubleshooting.md`, `CONTRIBUTING.md` and FAQ-009, and fix FAQ-009's stale troubleshooting reference (#776)
- Avoid PHPUnit 10 shutdown errors when test bootstrap marker files are absent (#753)
- `SfxDownloader::locateSfxEntry()` removes only a trailing `.zip` extension when deriving the extracted SFX filename, preserving earlier `.zip` segments (#765)
- `WORKERMAN_CACHE_WARMUP_TIMEOUT` (and the `cache_warmup_timeout` YAML key
  bridge) is honoured on the Runner path
  (`APP_RUNTIME=...Runtime php public/index.php`). `CacheWarmupTimeoutConfig::resolve()`
  now reads `$_SERVER` → `$_ENV` → `getenv()` lazily on every call — following
  the `ConfigCacheGuardConfig::resolve()` pattern — instead of returning
  `DEFAULT` (30) when the holder was never `set()` pre-kernel-boot; both
  `resolve()` and `WorkermanBundle::loadExtension()` share the new
  `CacheWarmupTimeoutConfig::readEnvRaw()` helper so precedence cannot drift
  ([#759](https://github.com/crazy-goat/workerman-bundle/issues/759)).

## [0.28.0] - 2026-09-22

### Changed

- `tests/BinDirectoryTest.php` pins the coverage threshold stated in prose in
  `CONTRIBUTING.md` to the single source of truth in `composer.json`
  (`coverage:check`), asserting every line that names the threshold, so the
  figure can no longer drift stale the way the PHPStan level did (#693)
  ([#710](https://github.com/crazy-goat/workerman-bundle/issues/710)).

- The deprecated `serve_files` and `root_dir` config nodes now have distinct,
  type-accurate `info()` texts that name their deprecation and point at the
  `StaticFilesMiddleware` replacement; previously both read "Should current
  worker serve files from public directory", which described `root_dir` (a
  path) as a boolean and hid the deprecation from `config:dump-reference`. A
  regression test pins the two texts as distinct and deprecation-aware
  ([#680](https://github.com/crazy-goat/workerman-bundle/issues/680)).

- `InotifyMonitorWatcherTest::waitForInotifyEvents()` no longer sleeps a fixed
  200 ms per event batch. It waits on the watcher's non-blocking inotify fd with
  `stream_select()` (1 s bounded timeout) and asserts readiness, removing
  several seconds of unconditional sleep per CI matrix leg while failing at the
  wait — with a named message — when an expected event never arrives
  ([#663](https://github.com/crazy-goat/workerman-bundle/issues/663)).

- `ProcessDocsTest::testProcessNoticesSaysItsTriggersReferToRemovedTooling`
  no longer asserts a keyword OR-regex over the header of
  `docs/process-notices.md`; it anchors on the exact bold sentence
  `**N-01 to N-13 are history.**`, so a synonym-preserving header rewrite can
  no longer fail it. The header extraction also fails loudly when the
  `## N-01` marker disappears instead of silently producing an empty header
  ([#706](https://github.com/crazy-goat/workerman-bundle/issues/706)).

- Make the detailed contributor workflow discoverable from the documentation
  index and contributing checklist, and exclude contributor-only documentation,
  development scripts, benchmarks, E2E fixtures and analysis configuration from
  Composer dist archives while preserving user-facing documentation and runtime
  files ([#596](https://github.com/crazy-goat/workerman-bundle/issues/596)).

- Commit the root `composer.lock` so contributors and CI lint/benchmark jobs
  install the same dependency versions. Symfony matrix jobs explicitly resolve
  fresh dependencies after rewriting their constraints, preserving compatibility
  coverage ([#714](https://github.com/crazy-goat/workerman-bundle/issues/714)).

- The server-configuration array shape is now declared once as a
  `@phpstan-type ServerConfig` alias on `ServerWorker` and imported into
  `WorkermanBundle` via `@phpstan-import-type`, instead of being inlined four
  times across the two files. Docblock-only change, no runtime behaviour
  difference; the alias also records that `serve_files`, `root_dir` and
  `static_files` are deprecated
  ([#594](https://github.com/crazy-goat/workerman-bundle/issues/594))

- `Runner::applyWorkermanConfig()` now throws
  `InvalidCacheDirectoryException` (extends `KernelException` →
  `WorkermanException` → `\RuntimeException`) instead of a bare
  `\RuntimeException` when `mkdir()` fails for a PID, log, or stdout
  runtime directory. The new type brings the two uncreatable-directory
  throw sites inside the bundle's exception hierarchy; callers catching
  `\RuntimeException` are unaffected. See `UPGRADE.md` ([#593](https://github.com/crazy-goat/workerman-bundle/issues/593))

- `ExcludePattern::matches()` no longer raises and restores
  `pcre.backtrack_limit` / `pcre.recursion_limit` on every call — four
  `ini_set()` calls per pattern per file, ~62% of the function's cost. The
  bounded PCRE limits are now established once per filtering pass by a new
  `PcreLimitGuard` that `PharBuilder::build()` enters before
  `buildFromIterator()` and exits in a `finally` (restoring the prior values
  even when the build throws). `matches()` is now a bare `@preg_match` plus
  the existing `false`-result safety net (the ReDoS guard from #334 that
  turns a tripped backtrack limit into "no match" instead of a hang);
  construction-time structural validation of patterns is unchanged
  ([#568](https://github.com/crazy-goat/workerman-bundle/issues/568))

- `ProcessInspector::isProcessAlive()` no longer reads the whole
  `/proc/{pid}/status` file (~1 KB) and runs a multiline regex over it
  on every liveness poll. On Linux it now reads the single state
  character from `/proc/{pid}/stat` field 3 (the "find last `)` then
  split" parsing already used in `MasterFingerprint::readStartTimeForPid()`).
  `ProcessInspector::matchesFingerprint()` now takes a single snapshot
  of `/proc/{pid}/stat` (state + start time) and `/proc/{pid}/status`
  (UID) — two bounded `/proc` reads per call — instead of calling
  `isProcessAlive()` up to 3 times (each reading `/proc`) plus
  `readUidForPid()` and `readStartTimeForPid()` separately (up to 5
  reads). Fail-closed behaviour is preserved: an unreadable snapshot,
  unreadable UID, unreadable start time, or a process that dies
  mid-verification (state `Z` or null) each cause the verification to
  refuse. Non-Linux behaviour is unchanged
  ([#567](https://github.com/crazy-goat/workerman-bundle/issues/567))

- Multipart upload processing now traverses the file structure once per
  request instead of twice. `RequestConverter::processFiles()` performs
  required-field checks inline as it builds `UploadedFile` objects, using
  `FileUploadValidator`'s shape predicates (`isSingleFileEntry`,
  `isFileList`) and error-message helpers (`assertRequiredFields`,
  `expectedArrayError`, `unrecognizedStructureError`) as the single source
  of truth. The separate `FileUploadValidator::validate()` call has been
  removed from the hot path (the method is retained for standalone use).
  The `$files !== []` fast path (skip everything when no files) is
  unchanged. Error messages, exception types, and `UploadedFile` output
  structure are identical for all well-formed and structurally malformed
  inputs ([#566](https://github.com/crazy-goat/workerman-bundle/issues/566))

- `HttpRequestHandler` middleware dispatch is now index-based: the cached
  pipeline closure instantiates a single `MiddlewareDispatcher` per request
  that walks the middleware array by index, replacing the nested-closure
  composition that allocated one closure per middleware layer per dispatch.
  Per-request allocations are now independent of the middleware count (one
  dispatcher object + one controller closure), and the class docblock has
  been corrected to match. Middleware execution order (outermost = first
  registered), short-circuit semantics, and `responseSentDirectly` are
  unchanged ([#563](https://github.com/crazy-goat/workerman-bundle/issues/563))

- Declared three Symfony packages the bundle imports directly and dropped the
  one it never used: `composer.json` now requires `symfony/http-foundation`,
  `symfony/event-dispatcher`, and `symfony/deprecation-contracts`
  (previously resolved only transitively via `symfony/http-kernel`), removes
  the unused `league/mime-type-detection`, and suggests `ext-zip` for
  `workerman:build:bin`
  ([#588](https://github.com/crazy-goat/workerman-bundle/issues/588))

  `workerman:build:bin`
  ([#588](https://github.com/crazy-goat/workerman-bundle/issues/588))

### Removed

- `ConfigurationValidationException` — the class was never thrown from any
  code path (config validation is performed by Symfony's
  `Processor`/`DefinitionConfigurator`, which throws its own
  `InvalidConfigurationException`; the bundle has no throw site to wrap).
  Removed to keep the exception hierarchy honest; the README count is
  corrected to 20 classes plus 2 marker interfaces ([#593](https://github.com/crazy-goat/workerman-bundle/issues/593))

- `RebootStrategyInterface::needsPeakMemory()` and the `memory_reset_peak_usage()` gating in `HttpRequestHandler` — no shipped strategy ever returned `true`, so the per-request reset was dead code since ([#317](https://github.com/crazy-goat/workerman-bundle/issues/317)); `MemoryRebootStrategy` stays on `memory_get_usage()` (emalloc) and the interface docblock now matches the implementations. Custom strategies must remove the method; peak-tracking strategies should call `memory_reset_peak_usage()` themselves if needed. See `UPGRADE.md` for migration ([#562](https://github.com/crazy-goat/workerman-bundle/issues/562))

### Fixed

- `php bin/kb-lint.php --fix` now ends every LF knowledge-base file with
  exactly one trailing newline, even when its tag index is already in sync
  (previously it only rewrote files whose index was missing or out of sync, so
  a stripped final newline survived `--fix`), and the created-index path
  inserts a single blank separator before `## Tag index` regardless of the
  input's trailing-newline state. CRLF files are left untouched
  ([#694](https://github.com/crazy-goat/workerman-bundle/issues/694)).

- Wait for an actual HTTP 200 after reload in `WorkermanCommandTest`, retrying
  transient transport failures with bounded request and polling timeouts instead
  of treating an open TCP port as worker readiness
  ([#810](https://github.com/crazy-goat/workerman-bundle/issues/810)).

- `SchedulerWorker` no longer discards the exception message when a task's
  trigger fails validation. The skip log line now reads
  `Task "<task>" skipped. Trigger "<schedule>" is incorrect: <message>`
  (previously the underlying cause — e.g. `Interval must be a positive
  duration` — was swallowed and the operator saw only "is incorrect")
  ([#700](https://github.com/crazy-goat/workerman-bundle/issues/700))

- `ProcessInspector::killOrphanedIntermediateFork()` can now kill the hung
  daemonize intermediate in daemon mode via ancestry verification. The old
  fingerprint branch demanded `$parentPid === $fingerprint->pid`, but the
  daemon-mode fingerprint is written by the master itself, so it names the
  master PID — never the intermediate's — and the branch never fired; the
  orphaned intermediate was only ever killed via the legacy `/proc` cmdline
  path (unreachable when a fingerprint exists, so daemon intermediates
  leaked). The new path keeps the direct identity check for the
  non-daemon/matching-PID case and adds an ancestry check:
  `getParentPid($fingerprint->pid) === $parentPid` plus a Workerman master
  process title check on the parent, so the intermediate is killed only
  when it really is the parent of the fingerprinted master and looks like a
  Workerman master — the shell in non-daemon mode is not killed
  ([#721](https://github.com/crazy-goat/workerman-bundle/issues/721))

- `ProcessInspector::killOrphanedIntermediateFork()` is no longer Linux-only
  — the early return on non-Linux and the `getParentPid()` Linux-only
  branch leaked one daemonize intermediate per `stop` on macOS/BSD + grpc
  hosts even after #721. `getParentPid()` now queries
  `ps -o ppid= -p <pid>` on non-Linux, and the Workerman master title check
  now queries `ps -ww -o args= -p <pid>` on non-Linux, so ancestry
  verification and the legacy fallback both work cross-platform and the
  intermediate is cleaned up on Darwin
  ([#722](https://github.com/crazy-goat/workerman-bundle/issues/722))

- `RequestConverter` no longer forwards a header whose name contains
  whitespace (leading, trailing or internal) under a `$_SERVER` key with a
  literal space — e.g. an obs-fold continuation (` X-Fold: b`) previously
  leaked as `HTTP_ X_FOLD`, and an internal-space name (`X-Fold Bar`) as
  `HTTP_X_FOLD BAR` (RFC 7230 §3.2.4 violation, smuggling-adjacent). Names
  carrying a space or tab are now dropped before the server-key is built;
  well-formed headers still join normally on the duplicate-reparse path
  ([#718](https://github.com/crazy-goat/workerman-bundle/issues/718))

- `ConfigLoader::loadFresh()` no longer misdiagnoses a directory-EACCES
  (cache directory not searchable) case as a missing cache file. The
  `LogicException` message was reworded from "no cached config file exists"
  to "no cached config file could be loaded", so the operator is pointed at a
  permission/searchability problem on the cache directory rather than a
  missing warmup
  ([#713](https://github.com/crazy-goat/workerman-bundle/issues/713))

- `SfxDownloader::writeStream()` no longer silently leaves a partial download
  on disk when the temporary artifact cannot be removed. The `finally` block
  used a bare `unlink()`; if it failed (read-only mount, foreign ownership,
  SELinux denial) a truncated file stayed behind and every later `fetch()`
  trusted it as a complete download — silent data corruption. The unlink is
  now hardened to match the existing checksum/zip cleanup paths: `@unlink()`
  plus a return-value check that emits an `error_log()` warning so the
  operator knows the truncated file must be removed by hand
  ([#703](https://github.com/crazy-goat/workerman-bundle/issues/703))

### Performance

- `Runner::warmUpCache()` now polls the warmup child with `Util\Wait::until()`
  (exponential backoff from 10 ms, capped at 250 ms) instead of a fixed
  100 ms `usleep` loop, so a fast-exiting child is observed in ~10 ms rather
  than up to ~100 ms and the `WORKERMAN_CACHE_WARMUP_TIMEOUT` deadline is
  honoured with sub-second accuracy via `microtime(true)`. The three loop
  outcomes — child reaped, `pcntl_waitpid()` failure (`-1`), and timeout
  (SIGKILL + blocking reap) — are preserved
  ([#564](https://github.com/crazy-goat/workerman-bundle/issues/564))

## [0.27.0] - 2026-08-23

### Docs

- Backfill `UPGRADE.md` with upgrade sections for 0.18–0.24 (between the existing 0.25 and 0.17 sections), in descending order. The three BC-relevant changes highlighted in the issue are covered with migration steps: `follow_symlinks` default `false` in 0.22.0 (#292), config-cache permission check and `umask(0077)` in 0.23.0 (#323), and `MalformedRequestException` replacing `\InvalidArgumentException` in 0.24.1 (#577); 0.18–0.21 are marked as no mandatory migration with short notable-change notes
  ([#656](https://github.com/crazy-goat/workerman-bundle/issues/656))

- `docs/security.md`: the "Use the allowlist" bullet was a verbatim subset
  of the preceding "Prefer the allowlist over the denylist" bullet, so it
  added zero information — the two are merged into one with the deduplicated
  wording kept
  ([#681](https://github.com/crazy-goat/workerman-bundle/issues/681))

### Added

- Documented deprecation-removal plan: all three carried deprecations —
  `serve_files`/`root_dir`/`static_files` (since 0.9.3), `Utils::reboot()`
  (since 0.17.0) and `Request::withHeader()` (since 0.23.0) — now state the
  concrete removal version **1.0** in their deprecation messages, are listed
  in a new "Deprecations" table in `UPGRADE.md`, and are bound by a new
  deprecation policy in `CONTRIBUTING.md` (a fixed removal version is
  mandatory; nothing may accumulate past six minors without removal or a
  written re-justification)
  ([#595](https://github.com/crazy-goat/workerman-bundle/issues/595))

- Parallel Docker test runs across git worktrees without port conflicts:
  new `bin/docker-test-worktree` helper runs `composer test` (or
  `test:coverage`/`lint`) for any worktree in its own container of the
  `workerman-bundle-test` image — each container has its own network
  namespace, so N parallel suites cannot collide on ports 8888/9999/9991.
  Container name (`wmb-<worktree-basename>`) and vendor volume
  (`wmb-vendor-<worktree-basename>`) are unique per checkout; `var/` always
  stays in the worktree's own bind mount. The new `--publish` flag starts
  only the Workerman daemon with ephemeral host mappings
  (`-p 127.0.0.1::8888|9999|9991`) for manual curl debugging from the host.
  Documented in CONTRIBUTING.md ("Parallel test runs across git worktrees")
  ([#676](https://github.com/crazy-goat/workerman-bundle/issues/676))

- `tests/App/Kernel.php`: the three Workerman listen addresses now honour a
  `WMB_LISTEN_ADDR` environment variable (default `127.0.0.1`, so existing
  local runs are byte-identical); needed only by the Docker `--publish`
  debug flow above, where forwarded host connections must reach the
  container's bridge interface ([#676](https://github.com/crazy-goat/workerman-bundle/issues/676))

- StaticFilesMiddlewareTest: rename assertion message strings from
  `follow_symlinks` to `followSymlinks` to match the actual constructor
  parameter name (`$followSymlinks`), consistent with the #591 docs fix
  ([#679](https://github.com/crazy-goat/workerman-bundle/issues/679))

- Streamed HTTP/1.1 responses now echo `Connection: close` in the head when
  the request asks for it (`Connection: close` header or an HTTP/1.0 request),
  alongside `Transfer-Encoding: chunked`. The socket was already closed by
  `HttpRequestHandler::shouldCloseConnection()`; this closes a
  protocol-politeness gap so a close-delimited client gets an explicit signal
  beyond EOF. The connection intent is threaded from `SymfonyController`
  through `ResponseConverter` into `RequestMethodAwareResponseConverterStrategyInterface::convert()`
  as a new trailing `bool $shouldClose` parameter (default `false`, backward
  compatible). Additionally, an app-set `Connection` header is now suppressed
  on streamed HTTP/1.1 heads (it was already suppressed for HTTP/1.0), so an
  app cannot emit `Connection: keep-alive` while the handler closes the
  socket ([#621](https://github.com/crazy-goat/workerman-bundle/issues/621))

- Add an explicit opt-out for the config-cache permission guard:
  `WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE=1` (read from the environment of the
  booting process) downgrades the four refusal checks — world-writable cache
  directory, group-writable directory of a foreign group, cache file owned
  by another uid, world-writable cache file — to the advisory warning path
  (PSR-3 `warning`, or `error_log()` when no PSR-3 logger is available) and
  lets loading proceed. Strict
  behaviour stays the default: without the variable the guard refuses
  exactly as before, with the same error messages. The downgrade is a
  documented security deviation for deployments that explicitly trust the
  cache directory (managed build systems, sudoless image builders, frozen
  base images); `docs/security.md` gains a "Guard downgrade" subsection
  ([#648](https://github.com/crazy-goat/workerman-bundle/issues/648))

- `docs/security.md` now lists cookie-count capping alongside the other
  known intentional deviations from `$_COOKIE`: PHP's SAPI stops registering
  cookies once `max_input_vars` (default 1000) is reached and drops the
  remaining pairs, while `RequestConverter::parseCookiesFromServerBag()`
  parses every pair in the header — so a request carrying 1001+ cookie pairs
  yields all of its cookies under Workerman but only the first 1000 under
  PHP-FPM. Documentation only, no behaviour change; a characterisation test
  pins the uncapped parsing ([#628](https://github.com/crazy-goat/workerman-bundle/issues/628))

- `ServerNotRunningException` now carries a cause-specific message instead
  of the generic "Workerman is not running." The message distinguishes
  "not running" (no pid file, or the master process is dead) from "running
  but unverifiable" (fingerprint mismatch or no fingerprint sidecar) and
  names the PID and cause. The no-arg constructor is preserved for backward
  compatibility; the fail-closed behaviour (which exception is thrown and
  when) is unchanged. `UPGRADE.md`, `docs/security.md` and `README.md`
  updated to reflect the new wording
  ([#657](https://github.com/crazy-goat/workerman-bundle/issues/657))

- The `Tests` workflow now skips the nine-leg `tests` matrix and the
  `benchmark` job for pull requests that touch only documentation
  (`docs/**`, `*.md`, `*.mdx`). A new `detect-changes` job classifies the
  diff and exposes a `docs-only` output the heavy jobs consume; `lint`
  still runs on every change (it is the only job that catches a broken
  workflow YAML under `.github/`), and the `ci` aggregator reports green
  for a docs-only PR instead of being skipped — so a required `ci` branch
  protection check never stays pending. Non-pull-request triggers (push to
  master, the weekly schedule, manual dispatch) keep running the full
  matrix ([#619](https://github.com/crazy-goat/workerman-bundle/issues/619))

### Fixed

- SchedulerWorkerTest: replace `willReturn(new DateTimeImmutable('+1 second'))`
  with `willReturnCallback(fn(\DateTimeImmutable $now): \DateTimeImmutable =>
  $now->modify('+1 second'))` in two test methods, fixing the evaluates-once
  trap documented in FAQ-022. Also replace the shared `test_service` key with
  unique per-test keys (`args_test_service`, `callable_test_service`) to
  prevent `static $tickCallbacks` cross-test deduplication
  ([#668](https://github.com/crazy-goat/workerman-bundle/issues/668))

- `SfxDownloader::extractToDirectory()` now removes entries extracted before
  a mid-extraction failure (validation, containment, or `extractTo()` error),
  and `extractZip()` removes all extracted entries when `locateSfxEntry()`
  finds no usable SFX entry — so a failed fetch leaves the destination
  directory as it was, not just the zip archive
  ([#671](https://github.com/crazy-goat/workerman-bundle/issues/671))

- `ResponseConverter`'s header-name normalisation cache is now bounded. The
  static cache behind `normalizeHeaderName()` had no cap and no eviction, so
  an application deriving response header **names** from request data could
  grow it without limit for the lifetime of the worker (a memory leak
  shaped like the ones Workerman guards against in its own header caches).
  Normalisation now lives in an `@internal` `HeaderNameNormalizer` with a
  512-entry cap enforced on every insert (`unset` + `array_key_first`
  eviction), and names longer than 128 bytes are not cached at all. The
  cache-hit path is unchanged (same static lookup); normalisation output is
  identical, including the `ETag`/`Content-MD5`/`WWW-Authenticate`/`DNT`
  corrections
  ([#574](https://github.com/crazy-goat/workerman-bundle/issues/574))

- `ProcessInspector::isProcessAlive()` no longer reports a non-child zombie
  master as alive on macOS/BSD. On non-Linux POSIX the liveness check used
  `pcntl_waitpid`, which only answers for direct children of the calling
  process; a daemonized Workerman master stopped from a separate CLI is not
  a direct child, so a zombie master (left behind when the daemonize
  intermediate hangs in `grpc_shutdown()` on macOS+grpc hosts) was treated
  as alive and `workerman:server stop` timed out with
  "Workerman stop failed (timeout)". The non-Linux path now falls back to
  `ps -o stat= -p <pid>` when `pcntl_waitpid` returns ECHILD: state `Z`
  (or empty output) means not alive, mirroring the Linux `/proc` State
  check. Inspection-tool failures (exec disabled, `ps` not found, abnormal
  exit on a still-signalable PID) fail closed — the process is treated as
  alive and a warning is logged — so a live master is never read as dead
  ([#651](https://github.com/crazy-goat/workerman-bundle/issues/651))

- `ConfigLoader` no longer emits its advisory config-cache permission
  warning via `trigger_error(..., E_USER_WARNING)` when no PSR-3 logger is
  available; the warning is now written directly via `error_log()`. The
  change keeps the documented "fail-open with a signal" behaviour from
  failing *closed*: a throwing error handler (e.g. Symfony's
  `DebugErrorHandler` in debug mode), which escalates `E_USER_WARNING` to
  `ErrorException`, can no longer turn the advisory warning into a hard boot
  failure. Unrelated warnings continue to reach the error handler as before
  ([#615](https://github.com/crazy-goat/workerman-bundle/issues/615))

### Performance

- `ResponseConverter::extractHeaders()` no longer re-lowercases the
  proper-cased header name it just asked `HeaderNameNormalizer` for.
  `HeaderNameNormalizer::normalize()` already computes `strtolower($name)`
  internally as its cache key; the caller re-applying `strtolower()` to the
  result for the `TRANSPORT_HEADERS` strip was a redundant ASCII
  `strtolower` per header per response on the hot path of every response.
  `normalize()` now exposes that key through a by-ref out-parameter
  (`?string &$lower = null`) so `extractHeaders()` reuses the exact cache key
  instead of recomputing it — one `strtolower` total per header, no
  allocation on the hit path, and the `@internal` surface stays unchanged
  ([#726](https://github.com/crazy-goat/workerman-bundle/issues/726))

- `RequestConverter::buildServerHeaders()` now checks each header value for
  control characters with a single `strcspn()` against an explicit 32-byte
  mask instead of a per-header `preg_match`. Behaviour is byte-identical for
  all 256 byte values — rejected: `{0–8, 10–31, 127}`; accepted: TAB and
  everything else, including `0x80–0xFF` (RFC 7230 obs-text) — and the
  `MalformedRequestException` message escaping is unchanged. The character-
  class check measures 10–28% faster than the JIT-compiled regex on
  non-trivial values in `RequestConverterBench` (e.g. ~760-byte accepted
  value: 0.58µs → 0.46µs; ~940-byte UTF-8 accepted: 0.24µs → 0.21µs); whole-
  request numbers are within run-to-run noise. A regex-vs-`strpbrk`-
  vs-`strcspn` micro-benchmark now ships in `RequestConverterBench`;
  `strpbrk` was rejected because it materialises the remainder substring
  ([#630](https://github.com/crazy-goat/workerman-bundle/issues/630))

- `PollingMonitorWatcher` now walks the source tree in O(N) total
  advances per sweep instead of O(N²/MAX_FILES_PER_TICK). The watcher
  previously rebuilt a fresh `RecursiveIteratorIterator` at the directory
  root on every poll tick and fast-forwarded through already-seen entries
  with `continue` — those skipped entries were not counted against the
  `MAX_FILES_PER_TICK=500` budget but still cost full directory traversal
  (readdir + stat), so total work for one complete sweep grew as roughly
  N²/budget. The iterator is now held as an instance property and advanced
  across ticks using `valid()`/`current()`/`next()` (no `foreach` rewind);
  every entry counts against the budget including the first one after a
  resume; the sweep resets (iterators discarded) when it completes or when
  a reload is triggered; tree mutations between ticks (directories added or
  removed) are caught and recovered from. `getMTime()` is also called once
  per file per tick instead of twice
  ([#559](https://github.com/crazy-goat/workerman-bundle/issues/559))

- `RequestConverter` no longer re-parses the raw header block on every
  request. The re-parse in `buildServerHeaders()` exists only to detect
  duplicate header lines (so `Cookie` can be joined with `'; '` and
  `Host`/`Content-Length`/`Authorization`/`Transfer-Encoding` reduced to
  their first value); it is now gated behind an O(1) check that compares
  the raw header-line count against the parsed-header count (adjusted for
  middleware-added headers) and falls back to the full parse whenever the
  counts differ or a header name is whitespace-padded. Duplicate-header
  handling is unchanged. A header-heavy request converts ~17% faster in
  `RequestConverterBench` (9.8µs → 8.1µs per op)
  ([#557](https://github.com/crazy-goat/workerman-bundle/issues/557))

- `StaticFilesMiddleware`'s realpath-cache eviction is O(1): the oldest entry
  is dropped with `unset(array_key_first())` instead of `array_shift()` —
  measured ~4.7x faster at `CACHE_MAX_SIZE` (0.965 → 0.205 µs/op); the
  eviction itself stays O(1) at every size where `array_shift()` grew
  linearly (at 100k entries 49.4 → 2.6 µs/op, the remaining growth being the
  hash-table insert, not the eviction); the unique-URL middleware workload
  dropped from 3.936 to 3.261 µs/op. A regression test pins the LRU
  semantics: a cache hit moves the entry to the most-recently-used end, so
  the evicted victim is the least-recently-*used* entry, not merely the
  least-recently-inserted one
  ([#558](https://github.com/crazy-goat/workerman-bundle/issues/558))

### Tests

- Replaced 43 fixed-duration `usleep()`/`sleep()` waits in the test suite
  with `Util\Wait::until()` polling on the real asynchronous condition
  (process alive/dead, file exists, port up/down, worker ready, signal
  handler installed). The `sleep 1` in the `composer test` and
  `composer test:coverage` scripts is replaced by `bin/wait-for-ports.php`,
  which polls ports 8888/9999 with exponential backoff until the test
  daemon is ready or a 15s timeout elapses — so a slow daemon start no
  longer races the first network-dependent test. Child-side `sleep(1)`
  keep-alive loops and inotify/mtime pacing delays are left intact with
  comments explaining they are not condition waits. Total suite wall time
  on an unloaded machine drops by ~6s of guaranteed sleeping per matrix leg
  ([#592](https://github.com/crazy-goat/workerman-bundle/issues/592))

- CI now verifies `master`: the tests workflow triggers on push to
  `master`, on a weekly schedule, and via manual `workflow_dispatch` —
  previously it ran on `pull_request` only, so master was never verified
  after a merge and `composer audit` never re-ran. The weekly scheduled
  run (Monday 05:23 UTC) executes lint — including `composer audit` —
  plus a single representative test leg (PHP 8.2 × Symfony 6.4) instead
  of the full nine-leg matrix, and opens a GitHub issue when it fails, so
  a new advisory or dependency-drift breakage is surfaced even in a quiet
  week. Concurrency is now per-ref: a newer push cancels an older run on
  the same pull request, but a `master` run is never cancelled
  ([#597](https://github.com/crazy-goat/workerman-bundle/issues/597))

- `connection_timeout` and `keepalive_timeout` can now be set to `0` in YAML
  to disable the timeout, matching the runtime's `0`-disables semantics (see
  the sweeper note in the Fixed section, #555). The config tree previously
  rejected `0` with `InvalidConfigurationException` (`->min(1)`), so the
  disable capability was unreachable for bundle users; setting both to `0`
  leaves the worker without any timeout sweeper
  ([#625](https://github.com/crazy-goat/workerman-bundle/issues/625))

- `composer lint` now structurally validates `CHANGELOG.md` through the new
  `bin/check-changelog.php` (also available standalone as
  `composer changelog:check`). The check enforces exactly one `[Unreleased]`
  heading placed first, released version headings matching
  `## [x.y.z] - YYYY-MM-DD` with a real calendar date, in strictly descending
  order, unique Keep a Changelog subheadings per version block (lines inside
  fenced code blocks — ``` or `~~~` — are ignored, and an unterminated fence
  is reported at its opening line), and an issue reference on every top-level
  entry outside a frozen legacy list — matched against prose only, so quoted
  shapes like `` `(#123)` `` and in-page anchor links do not count — closing
  the lint-time gap behind #641 (duplicate `### Fixed` heading), #255
  (version headings out of order) and #356 (stale `[Unreleased]` section).
  The rules live only in the script: `tests/ChangelogStructureTest.php` was
  refactored to drive it as a subprocess instead of duplicating them, so the
  PHPUnit gate and `composer lint` can never drift apart
  ([#654](https://github.com/crazy-goat/workerman-bundle/issues/654))

- `ContentLengthDesyncTest::createSymfonyRequest()` now accepts a `$method`
  parameter, so HEAD-method tests use the helper instead of manually
  constructing `Request::create('/', Request::METHOD_HEAD)`. The helper
  already supported this since #683; this change updates the two remaining
  bypass call sites to use it
  ([#684](https://github.com/crazy-goat/workerman-bundle/issues/684))

- `Dockerfile`, `docker-entrypoint.sh` and `.dockerignore` at the repo root
  provide a self-contained test image on `php:8.2-cli-bookworm` with `pcntl`,
  `posix`, `zip`, `inotify`, `pcov`, `phar.readonly=0`,
  `pcov.directory=/app/src`, `memory_limit=512M` and Composer, mirroring the
  most restrictive CI leg (PHP 8.2 + Symfony 6.4, PCOV coverage). The
  entrypoint fixes named-volume ownership then drops to a non-root `app` user.
  Contributors can run `composer test`, `test:coverage`, `coverage:check` and
  `lint` in-container without installing PHP or extensions on the host. A
  `bin/docker-test` helper wraps the bind-mount run. `CONTRIBUTING.md`
  documents the workflow, the in-container ports (8888/9999/9991, no `-p`
  needed) and the macOS/Linux UID caveat
  ([#674](https://github.com/crazy-goat/workerman-bundle/issues/674))

- `ConfigLoaderTest::setUp()` now pins the umask (`0077`) around fixture
  directory creation, restoring the previous value afterwards — the same
  save/restore pattern `ConfigLoader::warmUp()` uses. The effective modes of
  the `config/packages` and `cache` fixture dirs are no longer masked by the
  process umask, so the suite produces identical results under permissive
  umasks (e.g. a container `umask 0000`) and default ones, instead of leaving
  world-writable temp fixtures in a class whose subject is permission
  validation
  ([#613](https://github.com/crazy-goat/workerman-bundle/issues/613))

## [0.26.0] - 2026-08-15

### Added

- Every contribution cycle now leaves a **proof of work**: four kinds of
  Markdown file under `docs/proof_of_work/<NNNN>-<slug>/` — `findings-coder.md`
  and `findings-review.md`, plus `code-decision-<x>.md` and `review-<x>.md` per
  round of the inner loop. They are written by the subagents that do the work,
  committed on the branch, and read by a human during review. The
  `docs/helpers/` knowledge base gains per-entry front matter, a generated tag
  index and a single writer, linted by `bin/kb-lint.php`.
  `docs/process-changelog.md` and `docs/process-notices.md` record process
  changes and the alternatives that were rejected
  ([#686](https://github.com/crazy-goat/workerman-bundle/issues/686))

  An earlier iteration of this, never released, enforced the same idea with a
  manifest schema, an append-only ledger, a sha256 chain over PR comments and
  twelve CI-checked gate rules across roughly 4,000 lines of PHP. It worked and
  it was not worth what it cost to maintain — see entry #3 in
  `docs/process-changelog.md`

- Two convention tests derived from mining 88 past code-review artifacts for
  recurring defect classes: `tests/MarkdownLinkTest.php` resolves every
  internal markdown link and heading anchor across the tracked `.md` files and
  checks that code fences balance, and `tests/ChangelogStructureTest.php` pins
  the Keep a Changelog invariants — exactly one `[Unreleased]` section and it
  comes first, released headings well-formed and in strictly descending
  version order, no duplicate subheading within a version block, and an issue
  reference on every new entry
  ([#686](https://github.com/crazy-goat/workerman-bundle/issues/686))

- New developer helper `bin/gh-branch`: creates or switches to the
  `<type>/issue-<N>-<slug>` branch for a GitHub issue in one command — the
  type (`fix`/`feat`/`docs`/…) is inferred from the issue's `[Type]` title
  prefix or labels, the branch is created from the fresh remote default
  branch, and the branch name is printed to stdout so it can be captured
  (`branch=$(bin/gh-branch 491)`). Optional `--push`, `--dry-run` and
  `--force` flags. Wired into `docs/workflow.md` (step 2) so that neither
  humans nor LLMs have to invent branch names.

- `bin/` is now part of the lint scope of every tool that analyses source —
  `phpstan.neon.dist` `paths:`, the `.php-cs-fixer.dist.php` finder and
  `rector.php` `withPaths()` — so the seven PHPStan errors that were hiding
  in `bin/` (including a live `Undefined array key 'number'` in
  `bin/pick-issue.php`) are now fixed and type-checked on every run
  ([#635](https://github.com/crazy-goat/workerman-bundle/issues/635),
  [#688](https://github.com/crazy-goat/workerman-bundle/issues/688)). A new
  `tests/LintScopeTest.php` pins `bin/` in all three configs and enforces that
  no two tracked paths collide when compared case-insensitively — the
  motivating case, `tests/Fixtures/` coexisting with `tests/fixtures/`, was
  consolidated into the uppercase tree via `git mv`, because a collision that
  overlays cleanly on a case-insensitive macOS checkout silently becomes two
  separate trees on the case-sensitive Linux CI
  ([#688](https://github.com/crazy-goat/workerman-bundle/issues/688))

### Fixed

- `bin/check-coverage.php` now reads the **project-level** `<metrics>` aggregate
  from the PHPUnit Clover report instead of summing the class-, file- and
  project-level `<metrics>` nodes. Those three levels coincide only by accident
  of this codebase's structure (a perfect 3× multiple), so the moment `src/`
  gained a top-level function or Clover gained a `<package>` grouping layer the
  coverage gate would silently measure a distorted ratio while still passing or
  failing on the wrong number. The script selects `/coverage/project/metrics`
  and falls back to summing `/file/metrics` for Clover output without a
  project layer, so the printed statement counts are now accurate too (no more
  3× inflation). A regression test and two fixtures pin the parsing
  ([#691](https://github.com/crazy-goat/workerman-bundle/issues/691))

- `CONTRIBUTING.md` no longer claims "PHPStan level 6" — the project has run
  PHPStan at **level 8** (`phpstan.neon.dist`) all along, so a contributor
  writing to level 6 would be surprised by CI. The level is now pinned by a
  test (`tests/BinDirectoryTest.php::testContributingPhpstanLevelMatchesConfig`)
  so the figure cannot drift stale a second time. The CI Configuration section
  also gains the previously undocumented `ci` aggregator job (the one that
  actually gates merges); the `pow`/`pow-reality` jobs the issue mentioned
  were removed in [#697](https://github.com/crazy-goat/workerman-bundle/issues/697)
  and are deliberately not re-documented
  ([#693](https://github.com/crazy-goat/workerman-bundle/issues/693))

- The fail-open cache-permission warning from the config cache check now
  reaches the application logs on the `workerman:server start`/`restart`
  path. `Runner` accepts an optional `?LoggerInterface` constructor argument
  and passes it as the logger of the `ConfigLoader` it builds in
  `createConfigLoader()` (issue #586 introduced the PSR-3 logger on
  `ConfigLoader`, but `Runner` built it without one, so the warning only hit
  stderr via the `trigger_error(\E_USER_WARNING)` fallback). `ServerManager`
  forwards its injected `logger` service into the `Runner` it constructs in
  `start()`/`restart()`. The `trigger_error` fallback is preserved for
  standalone / non-DI construction paths, including the Symfony-runtime
  `index.php start` entry point, where no container is available without an
  eager kernel boot ([#612](https://github.com/crazy-goat/workerman-bundle/issues/612))

- A `HEAD` request on a `BinaryFileResponse` no longer streams the file body (RFC 9110 §9.3.2). `BinaryFileResponse::setContent(null)` — which Symfony's `prepare()` calls for `HEAD` — is a no-op (unlike `StreamedResponse`), so the file stayed attached and `withFile()` sent the bytes via `Http::encode()`, which has no request-method awareness. The request method is now threaded into the strategy layer through a new opt-in `RequestMethodAwareResponseConverterStrategyInterface` (a sub-interface of `ResponseConverterStrategyInterface`; `ResponseConverter` dispatches on `instanceof`, so the base interface — and external/custom strategies — stay backward-compatible). For `HEAD`, `BinaryFileResponseStrategy` emits a bodyless `HeadResponse` carrying the file size as `Content-Length` (the value `prepare()` set; `Range` handling is `GET`-only) instead of calling `withFile()`, and deletes a `deleteFileAfterSend` file synchronously (the `onBufferDrain` cleanup used by the `GET` path would not fire for a bodyless response). `StreamedResponseStrategy` likewise sends only the head for `HEAD` — no chunked terminator body — instead of executing the stream callback ([#683](https://github.com/crazy-goat/workerman-bundle/issues/683))

- `HEAD` responses now emit an application-provided `Content-Length` (the length the corresponding `GET` would produce, RFC 9110 §9.3.2) instead of rewriting it to `0`. `ResponseConverter` preserves the header for `HEAD` requests only (all other transport-owned headers are still stripped), and `DefaultResponseStrategy` serializes it via a dedicated `HeadResponse` workerman response that rewrites the transport-computed value — exactly once, on the wire — so the duplicate-header/response-desync hazard from [#579](https://github.com/crazy-goat/workerman-bundle/issues/579) is not reintroduced. Non-`HEAD` requests and non-digit/array values are still stripped as before
  ([#643](https://github.com/crazy-goat/workerman-bundle/issues/643))

- `SfxDownloader::fetch()` no longer leaves a failed-checksum artifact on disk: when SHA-256 verification of a downloaded artifact fails, the artifact is unlinked before the exception is rethrown, so the next `fetch()` re-downloads instead of re-verifying the same bad bytes forever. The same cleanup now applies to zip-extraction failures (corrupt archive, malicious entry, extraction error) — `extractZip()` failures unlink the archive and rethrow the original exception, and the checksum path mentions the removal when it succeeded so a retry is obviously safe ([#642](https://github.com/crazy-goat/workerman-bundle/issues/642))

- `SfxDownloader::fetch()` now reports it when the zip-extraction cleanup
  itself cannot remove a corrupt failed archive: if the `@unlink()` of a bad
  artifact fails (read-only mount, ownership change, SELinux), the failure is
  logged via `error_log()` so the operator knows the artifact is still on disk.
  Previously the rethrown exception was byte-identical either way, so the
  self-perpetuating loop from #642 could persist silently — every later
  `fetch()` failed on the same bad archive with no signal
  ([#670](https://github.com/crazy-goat/workerman-bundle/issues/670))

- `PeriodicalTrigger` tasks no longer drift: the next run is computed from the previous run's **scheduled** time (fixed-rate grid anchored at the moment the task was first scheduled) instead of from the current time after the previous fork, so per-run overhead no longer accumulates. A late reschedule (slow or lock-blocked run) skips missed ticks by whole intervals and resumes on the next grid slot instead of firing catch-up executions, and the delay is computed in fractional seconds so sub-second intervals (e.g. a `DateInterval` with a fraction, `createFromDateString('500 ms')`) are honoured instead of being truncated to whole seconds. The fixed-rate grid also applies when a `jitter` is configured: jitter decorates each grid slot with its random offset instead of accumulating drift ([#565](https://github.com/crazy-goat/workerman-bundle/issues/565))

- `PeriodicalTrigger` with a zero or negative interval (int `0`, negative
  int, `PT0S`, `0 seconds`, `-1 second`, empty/`invert`-ed `DateInterval`)
  is now rejected in the constructor with `InvalidTriggerException` instead
  of silently never scheduling the task while the startup log claimed it
  was "scheduled" — misconfiguration now fails fast at startup
  ([#667](https://github.com/crazy-goat/workerman-bundle/issues/667))

- `SfxDownloader` now implements the zip-slip **destination-containment** check that `docs/security.md` already documented: entries are extracted one at a time, and each entry's resolved target must stay inside the destination directory. The deepest already-existing ancestor of each target is resolved with `realpath()` and checked against the resolved destination, so an entry such as `sub/evil.bin` cannot escape through a pre-existing symlink (`sub` → outside directory) planted inside the destination tree — an escape the name-level rules alone cannot see. Every extracted entry now passes both the name rules and the containment check, closing the gap where `listEntryNames()` validated one entry set while `extractTo()` extracted another; the docs additionally record that `ZipArchive::extractTo()` materialises symlink entries as regular files rather than creating links ([#587](https://github.com/crazy-goat/workerman-bundle/issues/587))

- `SymfonyController` no longer calls `Request::setTrustedHosts()` on every
  request when `trusted_hosts` is configured. It now maintains a per-worker,
  bounded (64-entry) validated-host cache and re-applies the patterns only on a
  cache miss, so Symfony's internal `Request::$trustedHosts` memo benefits from
  cross-request reuse in a long-lived worker while staying bounded. Without the
  bound, a wildcard trusted-host pattern would let a remote client grow that
  static list by one entry per distinct matching host for the worker's lifetime
  (unbounded memory plus quadratic `in_array` lookup cost) — the very call this
  optimisation removes was the only thing resetting it
  ([#560](https://github.com/crazy-goat/workerman-bundle/issues/560))

- `InotifyMonitorWatcher` no longer discards `IN_IGNORED` bookkeeping (or directory-create
  events) while a reload is pending: the guard previously dropped the whole event batch
  after `inotify_read()`, so `pathByWd` / `watchedPaths` kept entries for directories the
  kernel had stopped watching, and a stale `watchedPaths` entry silently suppressed
  re-watching a recreated directory ([#575](https://github.com/crazy-goat/workerman-bundle/issues/575))
- `InotifyMonitorWatcher` now checks the `inotify_add_watch()` return value: on failure it
  writes to neither bookkeeping map and logs a warning naming the path and
  `/proc/sys/fs/inotify/max_user_watches` (once per path), instead of corrupting
  `pathByWd[0]` with a false descriptor and permanently marking the path as watched
  ([#575](https://github.com/crazy-goat/workerman-bundle/issues/575))
- `InotifyMonitorWatcher` now skips events carrying an unknown watch descriptor (no more
  `null` concatenation into a bogus watch path) and watches directories moved into the
  tree — including their pre-existing children — which previously arrived as
  `IN_MOVED_TO|IN_ISDIR` and were missed entirely ([#575](https://github.com/crazy-goat/workerman-bundle/issues/575))
- `InotifyMonitorWatcher` watch masks now include `IN_MOVED_FROM`: a watched directory moved out of the
  source tree is dropped from `pathByWd` / `watchedPaths` (the kernel watch follows the moved inode, so
  no `IN_IGNORED` ever fires — previously the stale entry lingered until the external directory was
  deleted) and is re-watched when moved back in. Watch masks no longer omit the move source, so a
  matching file moved out of the tree also schedules a reload, like a deletion
  ([#662](https://github.com/crazy-goat/workerman-bundle/issues/662))
- `BinaryFileResponseStrategy::scheduleFileCleanup()` no longer creates a closure reference
  cycle on every `deleteFileAfterSend` download: the `onBufferDrain` / `onClose` cleanup
  handlers previously captured each other **by reference**, so every download left ~2.4 KB
  that reference counting could never reclaim — garbage that only the cycle collector
  could free (a forced full collection every ~3 300 downloads under default settings, an
  unbounded leak under `gc_disable()`). The handlers now share a per-connection state
  object (`FileCleanupState`, stored in `$connection->context`), which also bounds the
  callback chain: any number of pending downloads on one keep-alive connection share a
  single handler pair and their temp files are deleted together on the first drain or
  close ([#573](https://github.com/crazy-goat/workerman-bundle/issues/573))
- The `servers[].static_files` config node is now marked deprecated alongside `serve_files`/`root_dir`: it exists solely to configure that deprecated static file serving path, so `config:dump-reference` no longer presents it as current, and actually setting the key now surfaces a deprecation notice naming `StaticFilesMiddleware`'s `$allowedExtensions` constructor argument as the replacement. A `StaticFilesMiddleware` registered as a service reads its allowlist exclusively from that constructor argument — the YAML `static_files.allowed_extensions` key has no effect there. `docs/security.md` now uses the real argument names (`$allowedExtensions`, `$followSymlinks`) throughout and states explicitly that the YAML key does not configure a service-registered middleware ([#591](https://github.com/crazy-goat/workerman-bundle/issues/591))
- Documented the precise reachability of the `ConfigLoader` fail-open permission warning: on POSIX a successful `is_file()` implies the four metadata reads succeed too (statting `dir/file` needs strictly more permission than statting `dir`), so the warn branch is a defensive guard reachable through the public API only in a TOCTOU window or on non-POSIX/ACL filesystems. When the containing directory is not searchable (no `x` permission), `is_file()` returns `false` and loading falls back to `loadFresh()` — on the normal server boot path (no config set via setters) the caller gets a `LogicException` instead of the warning, while a process that set config via setters (e.g. cache warmup) uses the in-memory config and fatals nowhere. `validateCacheFilePermissions()`'s phpdoc and the "Unreadable metadata" bullet in `docs/security.md` now describe exactly that; a test pins the not-searchable fall-through ([#614](https://github.com/crazy-goat/workerman-bundle/issues/614))

- `pow.php --round` now refuses an artifact whose `meta.json` reports a non-zero `exitCode`, pointing the caller at `--abort=<runId>:<reason>` instead — the mechanism that already exists for exactly this case. A `--force` escape records the exit code in the round entry so the gate can see it. `check-pow.php` verifies the same thing independently: for every `run_id` in `rounds[]`, it reads the artifact's `meta.json` and raises a `violation` when `exitCode` is non-zero. `--abort=<runId>:<reason>` no longer accepts the same `run_id` twice ([#696](https://github.com/crazy-goat/workerman-bundle/issues/696))

### Changed

- Verified the untested proof-of-work paths on the #662 cycle and wrote the smoke-test mandate down ([#695](https://github.com/crazy-goat/workerman-bundle/issues/695))
- Exercised POW-08 (manifest vs reality) end-to-end — it has never executed in CI before ([#690](https://github.com/crazy-goat/workerman-bundle/issues/690))
- `docs/workflow.md` no longer claims at least 1 approving review is required — the actual ruleset requires 0 ([#673](https://github.com/crazy-goat/workerman-bundle/issues/673))
- `control_byte_dos_e2e_runner.php` no longer duplicates timer-cancellation logic now centralized in `ServerWorker` ([#617](https://github.com/crazy-goat/workerman-bundle/issues/617))

## [0.25.0] - 2026-08-10

### Added

- `bin/pick-issue.php` — dev tool that ranks the open issues of the lowest open milestone and prints the top candidates with an explainable score, so the next issue can be picked without pulling full issue bodies into the session; exits with code 3 (release needed) when the current milestone has no open issues left, stopping the workflow until a release is cut ([#633](https://github.com/crazy-goat/workerman-bundle/issues/633))

### Changed

- On hosts where the `grpc` extension is loaded, supervised-process workers and forked task children are now terminated with **SIGKILL** instead of `exit()`: `grpc_shutdown()` can hang indefinitely in forked children, which silently stopped the supervisor from respawning processes and leaked live task children. SIGKILL bypasses PHP module shutdown, so destructors and shutdown functions are skipped for those children on grpc hosts; hosts without grpc keep the previous `exit()` behavior unchanged. A start-up warning is emitted when grpc is loaded (including when `GRPC_ENABLE_FORK_SUPPORT=1` is missing) — see `docs/troubleshooting.md` "gRPC Extension and Fork Safety" ([#645](https://github.com/crazy-goat/workerman-bundle/issues/645)); same mechanism as the cache-warmup child ([#141](https://github.com/crazy-goat/workerman-bundle/issues/141))

- Complete the README "Configuration reference": every top-level `workerman` key is now covered — `servers`, `reload_strategy` and `build` were missing, and `build` delegates to `docs/build-packaging.md`. New per-server and per-strategy option tables document `reuse_port`, `local_cert`, `local_pk`, `dispersion`, `allowed_exceptions`, `source_dir`, `file_pattern` and the deprecated `serve_files`/`root_dir` keys; the memory strategy section now documents all four options including `gc_cooldown` (default 60 s), which is also added to its YAML example. A working `https://` configuration example (with the `wss://` note and the symlinked-path rejection) was added to `docs/security.md`, and the `static_files.allowed_extensions` trap — silently ignored by a service-registered `StaticFilesMiddleware` — is called out in the reference and the middleware section ([#590](https://github.com/crazy-goat/workerman-bundle/issues/590))

- The `response_chunk_size` option now configures only streamed responses; it no longer affects regular buffered responses, and the (final, DI-registered) `DefaultResponseStrategy` no longer accepts a constructor chunk-size argument ([#556](https://github.com/crazy-goat/workerman-bundle/issues/556))

- **BC break for custom response strategies**: `ResponseConverterStrategyInterface::convert()` gained a fourth parameter and the `$headers` argument shape changed. The signature went from `convert(SymfonyResponse $response, array $headers, TcpConnection $connection): WorkermanResponse` to `convert(SymfonyResponse $response, array $headers, TcpConnection $connection, string $protocolVersion): WorkermanResponse`; the new parameter carries the request's HTTP protocol version (e.g. `1.1` or `1.0`) so strategies that build their own status line can derive it. The `$headers` shape also widened from `array<string, list<string|null>>` to `array<string, string|list<string|null>>` — single-valued headers arrive flattened to `string` (nulls filtered), while multi-valued headers and `Set-Cookie` keep a list. Any custom strategy registered with `workerman.response_converter.strategy` must be updated before upgrading: an unmodified strategy stops satisfying the interface and fatals at runtime ([#556](https://github.com/crazy-goat/workerman-bundle/issues/556), [#579](https://github.com/crazy-goat/workerman-bundle/issues/579))

### Fixed

- `ProcessTest` event-marker assertions no longer fail spuriously when the daemon stalls or restarts: the start- and error-marker files are reset before each test and the helper now waits for a **freshly appended** entry (15 s budget) instead of returning on the first non-empty file, so stale entries from previous runs or a >4 s daemon gap can no longer satisfy the recency check ([#645](https://github.com/crazy-goat/workerman-bundle/issues/645))

- Bound the dropped-underscore-header diagnostics in `RequestConverter` to 64 distinct names per worker process: the log-once-per-worker bookkeeping was an unbounded static map keyed by client-supplied header names, so a single unauthenticated peer could drive unbounded memory growth and sustained log-write amplification. Once the cap is reached, one suppression notice is logged and recording stops ([#638](https://github.com/crazy-goat/workerman-bundle/issues/638))

- `StaticFilesMiddleware` no longer 404s every file in a subdirectory when `static_files.allowed_extensions` is configured: the allowlist and the residue-extension checks are file-only rules and are now applied exclusively to the last path component, while every component still gets the dotfile, leak-extension and blocked-name checks ([#637](https://github.com/crazy-goat/workerman-bundle/issues/637))

- Make the CI coverage gate effective: the threshold was `0.0` (passing
  trivially at ~82% actual coverage) and the check ran twice per matrix leg.
  The threshold (80%) is now defined once in `composer.json`
  (`coverage:check`), the duplicate invocation in
  `.github/workflows/tests.yaml` is removed, and the gate runs only on the
  lowest supported matrix leg (PHP 8.2 / Symfony 6.4) — per-leg coverage
  reports are still uploaded as artifacts
  ([#589](https://github.com/crazy-goat/workerman-bundle/issues/589))

- Run the `services_resetter` on every request path — including kernel boot/handle exceptions, trusted-host rejections, and kernels that do not implement `TerminableInterface` — so request-scoped Symfony service state cannot leak between requests in a long-running Workerman process ([#572](https://github.com/crazy-goat/workerman-bundle/issues/572))

- `MemoryRebootStrategy` now bases its reload verdict on the memory reading taken **after** the `gc_collect_cycles()` it triggers, so a worker whose memory drops back under `limit` as a result of the collection is no longer reloaded unnecessarily. When the worker is already above `limit`, the collection runs synchronously instead of being scheduled on a later event-loop tick; the deferred `Timer::add(0, ...)` path is kept for the preventive "above `gc_limit`, below `limit`" case, and a collection blocked by `gc_cooldown` leaves the verdict on the current reading. Memory is measured with `memory_get_usage()` (emalloc accounting) — stated explicitly in the config docs, since the allocator arena behind `memory_get_usage(true)` would mask the effect of the collection ([#561](https://github.com/crazy-goat/workerman-bundle/issues/561))

- Stop manually splitting buffered responses into 8 KiB sends. `DefaultResponseStrategy` now returns the complete body to Workerman's transport, avoiding redundant `substr()` copies and write syscalls; preserve the request's HTTP protocol version on converted responses ([#556](https://github.com/crazy-goat/workerman-bundle/issues/556))

- Replace per-request connection timers with one worker-level sweeper and activity timestamps, preventing cancelled `Select` timer entries from retaining memory under sustained keep-alive traffic ([#555](https://github.com/crazy-goat/workerman-bundle/issues/555)). The earlier per-connection timer-cleanup approach ([#571](https://github.com/crazy-goat/workerman-bundle/issues/571)) is superseded: `onClose` no longer cancels per-connection timers — it clears the connection context so the sweeper skips closed connections — and `BinaryFileResponseStrategy` temp-file cleanup still chains with the worker-level `onClose` base callback. Note: when `ServerWorker` is constructed directly with `connectionTimeout: 0`, the timeout is now disabled (previously it armed an immediate close); the YAML configuration accepts `0` with the same disabled semantics ([#625](https://github.com/crazy-goat/workerman-bundle/issues/625)).

### Security

- Reject bare CR and LF, along with the rest of the non-TAB control-byte range, in incoming header values. `RequestConverter` now covers `\x00-\x08` and `\x0A-\x1F` (plus `\x7F`) while retaining legal TAB values, preventing malformed header data from reaching the Symfony server bag ([#581](https://github.com/crazy-goat/workerman-bundle/issues/581))

- URL-decode cookie values in `parseCookiesFromServerBag()` with `rawurldecode()` semantics, so values written by Symfony's `Cookie` (which `rawurlencode()`s in `__toString()`) round-trip exactly as they do under PHP-FPM. Decoding matches PHP's SAPI (`php_raw_url_decode`: `%XX` decoded, literal `+` preserved) and runs strictly after splitting the header on `;` and `=`, so an encoded `%3B` in a value is never reinterpreted as a cookie separator and the duplicate-`Cookie`-header smuggling fix ([#217](https://github.com/crazy-goat/workerman-bundle/issues/217)) stays intact
  ([#583](https://github.com/crazy-goat/workerman-bundle/issues/583))

- Fix the config-cache permission guard so it checks the object that
  actually governs file replacement: the **containing directory**. The
  previous check only examined the cache file's world-writable bit, but on
  POSIX replacing a file requires write permission on the directory, not on
  the file — so an attacker with a writable cache directory (e.g. under
  `umask 0000`) could `unlink` the cache file, write their own, and have it
  `require`d at boot. Loading is now refused when the cache directory is
  world-writable, when it is group-writable by a group the process does not
  belong to, or when the cache file is not owned by the process's effective
  user ID (a replaced file would be owned by the attacker). The original
  world-writable-file check is kept as a secondary signal, and metadata that
  cannot be read (ACLs, non-POSIX filesystems) now logs a warning naming the
  path instead of silently proceeding
  ([#586](https://github.com/crazy-goat/workerman-bundle/issues/586))

- **Behaviour change**: because the cache file must now be owned by the
  process that loads it (see previous entry), a config cache warmed up by
  a different user than the runtime user (e.g. deploy user vs `www-data`,
  or a Docker build that runs `cache:warmup` as `root` before switching to
  the runtime user) is **refused at boot** instead of being loaded
  silently: the launcher process aborts with a `RuntimeException` naming
  both UIDs before any worker forks. Warm up with the runtime user or
  `chown` the cache file to that user after warm-up — see [Config cache
  and runtime user](README.md#config-cache-and-runtime-user) and the
  [security docs](docs/security.md#config-cache-file-protection)
  ([#586](https://github.com/crazy-goat/workerman-bundle/issues/586))

- Widen `StaticFilesMiddleware`'s built-in denylist to cover editor
  backups, deploy residue and credential files, and make the check
  compound-extension aware. In the default configuration the middleware
  previously served any existing file whose final extension was not one of
  `.php`, `.phar`, `.phtml`, so a single editor backup or interrupted save
  left in `public/` (`index.php~`, `index.php.bak`, `config.php.save`,
  `config.inc`, `backup.sql`, …) disclosed full PHP source or credentials
  over HTTP. The denylist now also rejects names ending in `~` (vim/emacs
  backups), extends the blocked extension list with `phps`, `inc`, `sql`,
  `log`, `pem`, `key`, `crt`, `sqlite`, `sqlite3`, `db` — checked in every
  dot-separated suffix segment so they are caught wherever they appear
  (`x.phar.gz`, `x.php.txt`) — and with `bak`, `orig`, `rej`, `save`, `swp`,
  `swo`, `tmp`, `old`, `dist` — blocked as the final extension of a file
  only (`config.dist` is denied, an `assets.dist/` directory or an interior
  `app.dist.js` segment is not)
  ([#582](https://github.com/crazy-goat/workerman-bundle/issues/582))

- Harden master-process identification before sending signals. The legacy
  `/proc/$pid/cmdline` fallback accepted any process whose command line
  contained the substring `php` (and returned `true` unconditionally when
  the cmdline was unreadable or on non-Linux hosts), so a stale or
  attacker-supplied pid file could make `stop()`/`reload()`/`status` signal
  an unrelated PHP process. The fallback now matches the process title
  Workerman assigns to its master process (`WorkerMan: master process ...`)
  and fails closed — an unverifiable PID is refused with a warning instead
  of being signalled. A new `MasterWorker` records the master fingerprint
  from inside the real master process, closing the daemon-mode gap where
  `start -d` deployments never had a fingerprint
  ([#584](https://github.com/crazy-goat/workerman-bundle/issues/584))

- Document the operator impact of the hardened master identification
  (previous entry): upgrading while a server started by a pre-0.25
  version is still running can make `stop` / `reload` / `status` report
  "Workerman is not running." (no fingerprint sidecar exists yet — and on
  non-Linux hosts there is no command-line fallback at all), and the same
  report can appear in the short window after `start -d` until the master
  writes its pid file and fingerprint. `UPGRADE.md` gains an "Upgrading
  to 0.25" section and `docs/security.md` an "Operator impact" block
  with the recovery steps
  ([#640](https://github.com/crazy-goat/workerman-bundle/issues/640))

- Fix unbounded memory growth in `StaticFilesMiddleware`'s realpath cache.
  The symlink-rejection path inserted into the shared worker cache without
  enforcing `CACHE_MAX_SIZE`, and negative entries only expired on a repeat
  lookup of the same URL — unauthenticated requests to symlink-traversing
  paths (`/assets/<anything>` when `assets` is a symlink) grew the cache
  monotonically (~556 B per distinct URL; 106 MB after 200k requests),
  forcing continuous `MemoryRebootStrategy` reloads. All cache writes now go
  through a single helper that enforces the cap and evicts the oldest entry
  via `unset(array_key_first())` instead of `array_shift()`; fixed-TTL
  semantics on cache hits are preserved
  ([#570](https://github.com/crazy-goat/workerman-bundle/issues/570),
  [#558](https://github.com/crazy-goat/workerman-bundle/issues/558))

- Unify SFX download redirect policing across modes: HTTPS → HTTP downgrade redirects and
  redirects to non-HTTP(S) schemes (`file://`, `php://`, `ftp://`) are now blocked in **all**
  modes, not only with `--insecure`. Automatic redirect following is disabled in the stream
  context unconditionally, so PHP's `http` wrapper never follows a redirect on the bundle's
  behalf; every hop is followed and scheme-checked manually, `resolveRedirectUrl()` rejects
  unresolvable targets instead of passing them through, and downloads are capped at a maximum
  size (256 MiB by default) with the partial file removed on abort. The SHA-256 checksum is
  now verified immediately after download, before any zip extraction, so the extractor never
  runs over unverified bytes — for `.zip` URLs the checksum now covers the downloaded zip
  artifact rather than the extracted SFX binary. `--insecure` now differs from the default in
  exactly one respect: TLS peer verification
  ([#585](https://github.com/crazy-goat/workerman-bundle/issues/585))

- Drop HTTP header names containing underscores before converting requests to
  Symfony's `$_SERVER` bag. Without this, `X-Forwarded_For` collided with
  `X-Forwarded-For` as `HTTP_X_FORWARDED_FOR`, allowing trusted-proxy client-IP
  spoofing and bypassing proxy header stripping. Dropped names are logged once
  per worker; dash-spelled headers and the CGI `CONTENT_TYPE`, `CONTENT_LENGTH`,
  and `CONTENT_MD5` conventions are preserved
  ([#578](https://github.com/crazy-goat/workerman-bundle/issues/578))

- Fix `StaticFilesMiddleware` extension allowlists failing open for extensionless
  files: `Dockerfile`, `id_rsa`, `dump`, and names ending in a dot now return 404
  when an allowlist is configured. Blocked path components are also checked
  correctly when filesystem paths use backslashes. This is a behavior change for
  deployments that intentionally served extensionless files with an allowlist
  ([#580](https://github.com/crazy-goat/workerman-bundle/issues/580))

- Fix duplicate `Content-Length` on every file download and on responses where
  the application sets its own `Content-Length`. Workerman's
  `Response::withHeaders()` merges recursively (`array_merge_recursive`), so
  application-supplied framing headers were combined with — not replaced by —
  the values the transport layer computes, emitting the header twice. When the
  two values disagreed (app declares 5 bytes, body is 11), the conflict is a
  response-desync primitive that can poison caches and leak responses across
  keep-alive connections. `ResponseConverter::extractHeaders()` now strips
  transport-owned headers (`Content-Length`, `Accept-Ranges`,
  `Transfer-Encoding`) centrally so the transport is the sole authority on
  message framing, and single-valued headers are flattened from
  `list<string|null>` (nulls filtered) to `string` (except `Set-Cookie`, which
  legitimately needs multiple values) to prevent `array_merge_recursive` from
  ever producing arrays of conflicting values. Headers whose values are all
  null/empty are dropped so they are not emitted as empty lines on the wire.
  `Content-Range` and the `206` status on ranged responses are preserved. The
  existing `strcasecmp` guards in `DefaultResponseStrategy::buildHeaderString()`
  and `StreamedResponseStrategy::buildHeaderString()` are kept as
  belt-and-braces
  ([#579](https://github.com/crazy-goat/workerman-bundle/issues/579))

## [0.24.1] - 2026-07-28

### Security

- Prevent middleware header mutations from persisting in Workerman's request cache and being replayed to later requests with the same raw buffer. Headers are restored after each request dispatch, preventing cross-request identity, proxy, and tenant-state leakage ([#576](https://github.com/crazy-goat/workerman-bundle/issues/576))

- Fix remote unauthenticated denial-of-service: a single control byte in
  any request header value killed the worker process. The request
  lifecycle in `HttpRequestHandler::__invoke()` is now wrapped in a
  try/catch that converts throwables into 400/500 responses, and
  `ServerWorker::onConnect` installs a `TcpConnection::$errorHandler`
  backstop that closes the connection instead of letting Workerman call
  `Worker::stopAll(250)`. Client errors (`MalformedRequestException`,
  `FileUploadValidationException`) are logged at debug level to prevent
  log flooding; server faults are logged at error level. A nested
  try/catch around the error-response send ensures `doTerminate()` and
  the reboot check still run when even the send fails
  ([#577](https://github.com/crazy-goat/workerman-bundle/issues/577))

### Changed

- `RequestConverter` now throws `MalformedRequestException` (extends
  `\InvalidArgumentException`, implements `ClientInputExceptionInterface`)
  instead of bare `\InvalidArgumentException` for malformed client input
  (control bytes in headers, invalid URI/method). This lets
  `HttpRequestHandler` distinguish client errors (400) from server faults
  (500) — a middleware throwing `\InvalidArgumentException` is now
  correctly a 500, not a 400
  ([#577](https://github.com/crazy-goat/workerman-bundle/issues/577))

### Added

- `CrazyGoat\WorkermanBundle\Exception\ClientInputExceptionInterface` —
  marker interface for exceptions caused by malformed client input,
  implemented by `MalformedRequestException` and
  `FileUploadValidationException`
  ([#577](https://github.com/crazy-goat/workerman-bundle/issues/577))

- `CrazyGoat\WorkermanBundle\Exception\MalformedRequestException` —
  thrown by `RequestConverter` for malformed client input (control
  bytes, invalid URI/method)
  ([#577](https://github.com/crazy-goat/workerman-bundle/issues/577))

## [0.24.0] - 2026-07-26

### Performance

- Optimize `InotifyMonitorWatcher` startup by deferring the recursive directory
  walk to after the event loop starts. At boot only the top-level source
  directories are watched; remaining subdirectories are watched lazily via a
  single deferred pass. This eliminates a synchronous full-directory walk that
  could delay worker readiness on very large source trees
  ([#324](https://github.com/crazy-goat/workerman-bundle/issues/324))

- Optimize `FileMonitorWatcher::checkPattern()` by compiling glob patterns to a single PCRE regex at construction time, reducing per-tick matching from O(files × patterns) to O(files) ([#339](https://github.com/crazy-goat/workerman-bundle/issues/339))

### Tests

- Harden PHAR-build tests against silent `phar.readonly` skips: add
  `phar.readonly=0` to `composer test` / `composer test:coverage` scripts and
  CI workflow ini-values, introduce `PharReadOnlyGuardTest` that fails under CI
  when `phar.readonly` is set without explicit opt-out
  (`WORKERMAN_ALLOW_PHAR_READONLY_SKIP=1`), and refactor
  `testCommandFailsWhenPharReadonlyIsSet` to use injected `PharCapabilities`
  instead of depending on the runtime INI setting
  ([#340](https://github.com/crazy-goat/workerman-bundle/issues/340))

- Harden `UtilsTest` signal-logic tests: add `pcntl` and `posix` extensions to
  CI runner, introduce guard test that fails when extensions are missing without
  explicit opt-out (`WORKERMAN_ALLOW_PCNTL_SKIP=1`). macOS contributors can skip
  these tests locally by setting the env var
  ([#346](https://github.com/crazy-goat/workerman-bundle/issues/346))

- Populate `<coverage/>` in `phpunit.xml` with Clover and text report output,
  add `composer test:coverage` and `composer coverage:check` scripts, and
  enforce a line-coverage threshold in CI using `bin/check-coverage.php`. CI
  enables PCOV, generates `var/coverage.xml`, and uploads it as an artifact per
  matrix job. A regression test asserts the coverage gate remains present in
  `.github/workflows/tests.yaml` ([#357](https://github.com/crazy-goat/workerman-bundle/issues/357))

- Expand `ProcessTest` from a single PID-file recency check to full process lifecycle coverage: `ProcessStartEvent` dispatch regression check, `ProcessErrorEvent` dispatch on throwable (via new `TestErrorProcess`), no-error-event assertion during normal operation, and SIGTERM-to-worker restart verification (locates the worker PID via `/proc` on Linux or `ps` on macOS). Introduces `ProcessEventRecorder` test listener and `ProcessMarkerPaths` constants class as the shared source of truth for marker file paths ([#348](https://github.com/crazy-goat/workerman-bundle/issues/348))

### Added

- Add PHPBench benchmark suite covering the five documented hot paths: `RequestConverter::toSymfonyRequest`, `ResponseConverter::convert`, `MemoryRebootStrategy::shouldReboot`, `PeriodicalTrigger::getNextRunDate`, and `HttpRequestHandler::__invoke` (composed middleware chain). Run via `composer bench`. CI executes the suite on every PR in advisory mode (results are logged but do not block merge). Documented measurement protocol in `CONTRIBUTING.md` ([#328](https://github.com/crazy-goat/workerman-bundle/issues/328))

- Add a cross-platform middleware dispatch contract test (`MiddlewareDispatchContractTest`). A dedicated test server on port 9991 runs a counting middleware that increments a shared counter file under `flock()` and tags every response with `X-Dispatch-Count`. The contract asserts that exactly one dispatch is observed per incoming HTTP request (single + sequential request cases), so any regression of the issue #533 dispatch-count class — including the macOS-specific triple-dispatch — fails CI immediately and on every supported OS ([#542](https://github.com/crazy-goat/workerman-bundle/issues/542))

### Changed

- Extract the side-effectful `phar.readonly` INI probe and `\Phar` extension presence check out of `PharBuilder::build()` into a new `PharCapabilities` collaborator. `PharBuilder` now accepts the capability checker via constructor (defaults to a live `PharCapabilities::probe()`), making the runtime checks individually testable and stubbable. The DI container registers `PharCapabilities` and injects it into the `workerman.phar_builder` service. No behavioural change observable for the `build:phar` flow ([#372](https://github.com/crazy-goat/workerman-bundle/issues/372))

### Fixed

- Reset the test middleware execution-order accumulator on the first middleware invocation so `MiddlewareTest::testHeaders` no longer sees a stale `X-Test-Middleware-request-order` value on subsequent keep-alive requests under macOS / Workerman. Added a regression test that performs two consecutive requests through the same HTTP client and asserts identical middleware order on both responses ([#533](https://github.com/crazy-goat/workerman-bundle/issues/533))

- Make `ProcessInspector::isProcessAlive()` portable across POSIX systems — on macOS and other non-Linux platforms where `/proc` is unavailable, the function now uses `posix_kill($pid, 0)` for the primary liveness check and falls back to a non-blocking `pcntl_waitpid()` to distinguish running processes from zombies. The Linux `/proc/{pid}/status` zombie check is preserved as a Linux-only refinement. `getParentPid()`, `isMasterRunning()`, and `killOrphanedIntermediateFork()` are likewise gated on `PHP_OS_FAMILY === 'Linux'` so they no longer crash on macOS. Fixes `ServerManager::stop()` returning `false` on macOS because `waitForProcessToStop()` never observed the process dying ([#530](https://github.com/crazy-goat/workerman-bundle/issues/530))

- `ProcessTest::testProcessIsLive` failed on macOS because `TestProcess` wrote the status timestamp only once per `__invoke()` invocation, then exited. Once Workerman's boot + shutdown + supervisor respawn cycle exceeded 4 seconds (common on macOS), the persisted timestamp always looked stale. `TestProcess` now refreshes the status file on a 1-second heartbeat inside a loop so the timestamp always stays within the test's recency window; the test's secondary budget is widened from 4 to 10 seconds as a safety net ([#534](https://github.com/crazy-goat/workerman-bundle/issues/534))

- Fix race condition in `ServerManager::getStatus()` / `getConnections()` where PHP's stat cache and stale status files from interrupted runs could cause `waitForFile()` to read an empty or incomplete file written by Workerman's SIGIOT/SIGIO handler. `StatusFileReader::waitForFile()` now calls `clearstatcache()` before each poll and rejects 0-byte files. `ServerManager` deletes the stale status/connections file before signaling, ensuring `waitForFile()` always waits for fresh output from the current signal. Fixes `WorkermanCommandTest` failures on macOS where slower filesystem operations widened the race window ([#535](https://github.com/crazy-goat/workerman-bundle/issues/535))

### Security

- Harden `PharBuilder`'s user-supplied `exclude_patterns` against accidental ReDoS at build time. `ExcludePattern` now performs defense-in-depth: (1) a structural lint at construction time that rejects patterns containing nested unbounded quantifiers (`(a+)+`, `(.+)*`, `(a+){2,}`, ...) before the build ever traverses the source tree, (2) a PCRE compile-check against a probe string that surfaces patterns PHP itself rejects with a clear error message, (3) a per-call `pcre.backtrack_limit`/`pcre.recursion_limit` guard inside `matches()` that returns `false` rather than hanging if the limit trips. The temporary ini values are restored on every exit path. Negative regression test (`testBuildRefusesNestedUnboundedQuantifierPattern`) and a behavioural test for the per-call guard prevent future regressions. Documentation in `docs/build-packaging.md` recommends atomic groups (`(?>...)`) as the PCRE-native alternative for matching power that would otherwise require nested quantifiers ([#334](https://github.com/crazy-goat/workerman-bundle/issues/334))
- Add explicit PHPDoc security warnings on `Request::setHeader()` and `Request::withHeader()` flagging that re-injecting `X-Forwarded-*` or `Forwarded` headers from untrusted input re-creates the trusted-proxy bypass class of bugs ([#344](https://github.com/crazy-goat/workerman-bundle/issues/344))
- Document the middleware header re-injection trust model in a new `docs/security.md` section — covers the risk, recommended ordering (run trusted-proxy filtering after middleware that mutates headers), scope-limiting forwarding-header writes, and the canonical Symfony `setTrustedProxies()` / `setTrustedHosts()` alternative ([#344](https://github.com/crazy-goat/workerman-bundle/issues/344))
- Replace the loose `str_contains('/proc/$pid/cmdline', 'WorkerMan')` check in `ProcessInspector` with a fingerprint-based verification. `ServerManager` now writes a sidecar fingerprint file (`<pid_file>.fingerprint`) at start time, recording the master PID, start time (clock ticks since boot, Linux only), and UID. `ProcessInspector` verifies all three fields before signaling, preventing misidentification of unrelated co-located processes whose command line happens to contain "WorkerMan". The legacy cmdline-based check is retained as a fallback when no fingerprint file is present (backward compatibility and daemon mode). The fingerprint file is created with `0600` permissions and removed on `stop()` ([#327](https://github.com/crazy-goat/workerman-bundle/issues/327))
- Document the Composer audit advisory suppression policy in `docs/security.md`. The `audit.ignore` list is kept empty — no Composer security advisory is suppressed globally. Dev-only advisories are handled via `composer audit --no-dev` (the CI/production audit mode), so production dependencies are never shielded by a global suppression. Add `testAuditIgnoreListIsEmpty` and `testComposerAuditNoDevIsClean` tests to enforce the policy and prevent accidental re-introduction of suppressed advisories ([#337](https://github.com/crazy-goat/workerman-bundle/issues/337))

### Code Quality

- Replace `$_SERVER['WORKERMAN_CACHE_WARMUP_TIMEOUT']` superglobal mutation with a typed `CacheWarmupTimeoutConfig` static holder that bridges the bundle extension loader (runs during kernel boot) and `Runner` construction (runs later, outside the DI container via `Runtime::getRunner()` or `ServerManager::start()`/`restart()`). The env-var override path is preserved — `WorkermanBundle::loadExtension()` still reads `WORKERMAN_CACHE_WARMUP_TIMEOUT` from `$_SERVER`/`$_ENV` and applies it before storing the resolved value in the holder. `Runner` now accepts the timeout as a constructor argument with a default of 30 seconds, and the validation rule (`>= 1`) lives in one place on the holder ([#368](https://github.com/crazy-goat/workerman-bundle/issues/368), [#367](https://github.com/crazy-goat/workerman-bundle/issues/367))

### Docs

- Update `docs/security.md` Static Files Protection examples to use the `StaticFilesMiddleware` service approach instead of the deprecated `serve_files` and `root_dir` server options. All YAML examples now show the recommended service registration pattern ([#345](https://github.com/crazy-goat/workerman-bundle/issues/345))

- Add explicit `@api` annotation to `Utils::reload()` to clarify that it is the canonical public API for programmatic worker reload, resolving the remaining ambiguity from the `@internal` removal in 0.21.0 ([#352](https://github.com/crazy-goat/workerman-bundle/issues/352))

- Delegate issue triage and code review steps in `docs/workflow.md` to subagents with their own context, protecting the main session's token budget for implementation and fixes ([#531](https://github.com/crazy-goat/workerman-bundle/pull/531))

## [0.23.0] - 2026-06-25

### Tests

- Replace `testRunnerUsesCorrectForkErrorHandling` (which read `Runner.php` as a string) with `testForkFailureThrowsRuntimeException` — a behavioral test that stubs the `fork()` method via a readonly subclass and asserts `RuntimeException` is thrown when `pcntl_fork()` returns `-1`. Removes the dead `fork_failure` case from the isolated test fixture ([#313](https://github.com/crazy-goat/workerman-bundle/issues/313))
- Replace `testBootstrapClosesProcOpenPipes` and `testWorkermanCommandClosesProcOpenPipes` (which read source-code files as strings and asserted on substrings) with behavioral tests that exercise the `proc_open` pipe cleanup pattern on actual subprocesses and assert all pipe resources are closed after `fclose()` ([#319](https://github.com/crazy-goat/workerman-bundle/issues/319), [#326](https://github.com/crazy-goat/workerman-bundle/issues/326))
- Replace `testSourceFileNoLongerContainsGetFileInfo` (which read `PollingMonitorWatcher.php` as a string and asserted on a substring) with `testPollUsesSingleStatPerFile` — a behavioral test that instruments the iterator with `CountingSplFileInfo` and asserts exactly one `stat()` call per file. The new test catches any redundant stat-touching call (`getFileInfo()`, `getSize()`, `isFile()`, duplicate `getMTime()`, etc.) under any name, not just `getFileInfo()` ([#330](https://github.com/crazy-goat/workerman-bundle/issues/330))
- Expand `StreamedBinaryFileResponseTest` with comprehensive test coverage: content type detection, Content-Length verification, Content-Disposition, offset/maxlen behavior, `deleteFileAfterSend` cleanup, output correctness for small and large files, chunk size validation, auto ETag/Last-Modified headers, and edge cases (empty file, non-readable file, private responses) ([#353](https://github.com/crazy-goat/workerman-bundle/issues/353))
- Replace `testSchedulerWorkerLogsExceptionsInChildProcess` (which read `SchedulerWorker.php` as a string and asserted on substrings) with a behavioral test that forks a child, invokes `SchedulerWorker::handleChild` via reflection with a `TaskHandler` that throws, and asserts the child exits with code 1 and the exception is logged via `Worker::log()` ([#306](https://github.com/crazy-goat/workerman-bundle/issues/306))

### Security

- Add world-writable permission check to `ConfigLoader::loadFromCache()` before requiring the generated PHP cache file. Cache files with world-writable permissions are now rejected with a clear error message, preventing arbitrary code execution if the cache directory is misconfigured ([#323](https://github.com/crazy-goat/workerman-bundle/issues/323))
- Force `umask(0077)` while writing the config cache file in `ConfigLoader::warmUp()` so the generated PHP file is always created with restrictive `0600` permissions, regardless of the surrounding umask ([#323](https://github.com/crazy-goat/workerman-bundle/issues/323))
- Document the trust requirement for the config cache directory in `docs/security.md` — the cache directory must not be writable by untrusted users ([#323](https://github.com/crazy-goat/workerman-bundle/issues/323))
- Remove `@unlink` error suppression in `BinaryFileResponseStrategy` cleanup callback; unlink failures are now checked and logged through the injected PSR-3 logger ([#314](https://github.com/crazy-goat/workerman-bundle/issues/314))
- Use `onBufferDrain` as the primary cleanup hook in `BinaryFileResponseStrategy` instead of `onClose`, so file deletion runs at the correct lifecycle point (after the send buffer is flushed) and does not persist across keep-alive requests; `onClose` is retained as a fallback for early disconnects; both callbacks self-remove after firing and chain to any previously-set handlers ([#308](https://github.com/crazy-goat/workerman-bundle/issues/308))
- Use atomic rename-before-read (TOCTOU fix) in `ServerManager::consumeFile()` for status and connections files to prevent symlink-swap redirection of the unlink. A failure to unlink the renamed temp file is now logged through the PSR-3 logger instead of being silently suppressed ([#304](https://github.com/crazy-goat/workerman-bundle/issues/304))

### Performance

- Make `Connection: close` header check case-insensitive in `HttpRequestHandler` — RFC 7230 treats the token case-insensitively, so `Close`, `CLOSE`, etc. now correctly trigger connection close, preventing wasted file descriptors and unexpected request reuse in long-running workers ([#336](https://github.com/crazy-goat/workerman-bundle/issues/336))
- Gate `memory_reset_peak_usage()` behind a boot-time flag so the per-request syscall is skipped when no reboot strategy needs `memory_get_peak_usage()` — currently no bundled strategy uses peak memory, so the call is eliminated entirely on the hot path ([#317](https://github.com/crazy-goat/workerman-bundle/issues/317))
- Replace `ExceptionRebootStrategy`'s full `Throwable` storage with a boolean flag to eliminate a memory leak in long-running workers — the previous implementation retained the exception's entire stack trace (including referenced `Request`, controller, and service object graphs) until `shouldReboot()` was consumed ([#307](https://github.com/crazy-goat/workerman-bundle/issues/307))
- Cache `method_exists()` results per (class, method) pair in `ServiceHandlerTrait` to avoid redundant reflection lookups on every tick/invocation in `TaskHandler` and `ProcessHandler` ([#315](https://github.com/crazy-goat/workerman-bundle/issues/315))

### Code Quality

- Extract `Util\Wait::until()` to unify the polling strategy in `StatusFileReader::waitForFile()` (previously a fixed 50ms cadence) and `ProcessInspector::waitForProcessToStop()` (previously an inline exponential-backoff loop with `time()`-based deadlines). The shared helper polls a condition with exponential backoff from 10ms up to 250ms and uses `microtime(true)` deadlines, so the total wall time stays at or below the configured upper bound (the old `time()`-based path could overshoot by up to one second) ([#362](https://github.com/crazy-goat/workerman-bundle/issues/362))
- `PollingMonitorWatcher`: relax `final` on the class and on `FileMonitorWatcher::createRecursiveIterator()` so a test-only subclass can inject a counting `RecursiveDirectoryIterator`. The behavioral test in `PollingMonitorWatcherTest` requires this extension point to verify the watcher makes exactly one `stat()` call per file; without it, the test would be limited to flaky wall-time heuristics ([#330](https://github.com/crazy-goat/workerman-bundle/issues/330))
- `CronExpressionTrigger`: remove redundant `class_exists(Cron\CronExpression::class)` gate from the constructor — the check is already performed by `TriggerFactory::create()` before instantiation, making the duplicate guard unreachable and misleading ([#355](https://github.com/crazy-goat/workerman-bundle/issues/355))
- `TriggerFactory`: replace falsy object check (`if ($dateTime)`) with explicit `instanceof \DateTimeImmutable` check to clarify that the branch is taken only when ISO-8601 datetime parsing succeeds, and to avoid relying on object truthiness ([#361](https://github.com/crazy-goat/workerman-bundle/issues/361))
- `WorkermanCommand`: rename `$allowedActions` local variable to `$invalidActionMessage` so the name accurately reflects that it holds an error message, not a list of allowed actions ([#373](https://github.com/crazy-goat/workerman-bundle/issues/373))
- `StaticFilesMiddleware`: replace repeated `DIRECTORY_SEPARATOR . ltrim($path, '/')` with a named `joinPaths()` helper that normalises both root and request path separators explicitly, eliminating implicit coupling that would silently produce wrong paths if a future change stripped the leading slash ([#365](https://github.com/crazy-goat/workerman-bundle/issues/365))
- `WorkermanCompilerPass`: standardise tag set ordering — `$responseConverterStrategies` remain sorted by priority (descending) for correct dispatch order in `ResponseConverter::convert()`, while `$tasks`, `$processes`, and `$rebootStrategies` are now sorted by service ID via `ksort` for deterministic ServiceLocator registration and reproducible container builds ([#371](https://github.com/crazy-goat/workerman-bundle/issues/371))
- `BinaryComposer`: reduce `MAGIC_BYTES` visibility from `public` to `private` — the constant is only used internally and was accidentally exposed as part of the public API ([#363](https://github.com/crazy-goat/workerman-bundle/issues/363))
- `PeriodicalTrigger`: remove fragile `(array)` cast on `\DateInterval` to read the private `from_string` property; replace with a flat `'DateInterval'` description for directly-passed `DateInterval` objects ([#360](https://github.com/crazy-goat/workerman-bundle/issues/360))
- `ServicesConfigurator`: use `=== true` consistently for all boolean `active` config flags in `configureRebootStrategies()` — previously only `memory.active` used strict comparison, while `always`, `max_requests`, and `exception` used a truthy check ([#370](https://github.com/crazy-goat/workerman-bundle/issues/370))
- `DateTimeTrigger`: move assignment out of `if` condition to eliminate assignment-in-condition smell and avoid potential `=`/`==` confusion ([#359](https://github.com/crazy-goat/workerman-bundle/issues/359))
- `Http\Request`: add runtime deprecation notice to `withHeader()` warning that the PSR-7-named alias is misleading — it mutates the request in place rather than returning a new instance; users should migrate to `setHeader()` ([#364](https://github.com/crazy-goat/workerman-bundle/issues/364))
- `Resolver`: rename inner closure variadic parameter to `...$kernelArgs` so it no longer shadows the outer `$args` variable destructured from `resolver->resolve()` ([#366](https://github.com/crazy-goat/workerman-bundle/issues/366))

### Docs

- Add comprehensive interface-level and per-method PHPDoc to `MiddlewareInterface`, `RebootStrategyInterface`, and `TriggerInterface` — every interface now documents its purpose, lifecycle, consumption site, and parameter/return semantics so third-party implementers have a complete contract reference ([#322](https://github.com/crazy-goat/workerman-bundle/issues/322))
- Update "What's new in this fork" section in `README.md` with a comprehensive comparison against upstream `luzrain/workerman-bundle`, covering 20+ feature additions, dependency differences, and architectural changes ([#491](https://github.com/crazy-goat/workerman-bundle/issues/491))
- Document `composer test` port binding, troubleshooting steps, and workarounds in `CONTRIBUTING.md` to help contributors avoid "Address already in use" errors ([#358](https://github.com/crazy-goat/workerman-bundle/issues/358))

- Update README main configuration example to demonstrate `StaticFilesMiddleware` instead of relying on the deprecated `serve_files` option; the replacement was previously only shown in a dedicated subsection ([#342](https://github.com/crazy-goat/workerman-bundle/issues/342))
- Document `--include-tests` and `--kernel-class` CLI options in `docs/build-packaging.md` — these options were already supported by `workerman:build:phar` but omitted from the documentation ([#331](https://github.com/crazy-goat/workerman-bundle/issues/331))
- Resolve contradiction between CONTRIBUTING.md and CHANGELOG.md on approval policy: CONTRIBUTING.md now accurately reflects the current "no approval count required (solo dev project)" policy, matching the historical CHANGELOG 0.15.0 entry ([#333](https://github.com/crazy-goat/workerman-bundle/issues/333))
- Document `runtime_dir` in the `README.md` configuration reference, with full semantics (writable, must live outside the PHAR in PHAR/BIN mode, restrictive 0700 permissions on subdirectories) and a cross-link to `docs/build-packaging.md`; align the `ConfigurationTreeBuilder` info string with the README so `config:dump-reference` matches ([#343](https://github.com/crazy-goat/workerman-bundle/issues/343))
- Replace `@param mixed[]` with typed `array{...}` shapes on `ServerWorker::__construct()`/`configureHandler()`/`createSslContext()`, `PharBuilder::build()`/`buildExcludePatterns()`/`buildExcludeFiles()`/`generateStub()`, `BuildPathResolver::resolveBuildDir()`/`resolvePharPath()`/`resolveBinPath()`/`resolveFilename()`, and `WorkermanBundle::loadExtension()` — the shapes mirror the `ConfigurationTreeBuilder` definitions so PHPStan can verify config access and IDEs can autocomplete keys ([#332](https://github.com/crazy-goat/workerman-bundle/issues/332))

## [0.22.0] - 2026-05-30

### Security

- Route exception logging in `HttpRequestHandler` through the injected PSR-3 logger instead of `error_log()` to prevent sensitive data leaking to stderr; `error_log()` retained as fallback when no logger is available ([#296](https://github.com/crazy-goat/workerman-bundle/issues/296))
- StaticFilesMiddleware: add `follow_symlinks` option (default: `false`) to prevent symlink following under static root ([#292](https://github.com/crazy-goat/workerman-bundle/issues/292))
- ServerWorker: validate SSL cert/key paths are regular files and not symlinks ([#286](https://github.com/crazy-goat/workerman-bundle/issues/286))
- Add `connection_timeout`, `keepalive_timeout` and per-server `body_size_cap` for slowloris protection ([#279](https://github.com/crazy-goat/workerman-bundle/issues/279))

### Performance

- Cache PID file handles in `SchedulerWorker` to avoid `fopen`/`fclose` blocking syscalls in the event loop on every scheduled task fire — handles are opened once per PID file and reused across the worker's lifetime ([#297](https://github.com/crazy-goat/workerman-bundle/issues/297))
- Replace per-tick closure allocation in `SchedulerWorker` with first-class callable (`$this->onTickTimer(...)`) and pass task parameters via the timer args array ([#293](https://github.com/crazy-goat/workerman-bundle/issues/293))
- Cache `normalizeHeaderName` results and fix irregular header acronyms (ETag, Content-MD5) ([#287](https://github.com/crazy-goat/workerman-bundle/issues/287))
- Add early return in `FileUploadValidator::validate` when no uploaded files are present ([#281](https://github.com/crazy-goat/workerman-bundle/issues/281))

### Code Quality

- `ConfigLoader::getConfig`: split into named methods, replace silent empty-fallback with exception ([#325](https://github.com/crazy-goat/workerman-bundle/issues/325))
- `ConfigLoader`: move `setBuildConfig` into setters block ([#329](https://github.com/crazy-goat/workerman-bundle/issues/329))
- Make `TaskErrorEvent` immutable by removing unused `setError` mutator ([#338](https://github.com/crazy-goat/workerman-bundle/issues/338))
- Remove redundant `function_exists` checks in `InotifyMonitorWatcher` ([#341](https://github.com/crazy-goat/workerman-bundle/issues/341))
- Fix `InotifyMonitorWatcher::$pathByWd` PHPDoc type from `string[]` to `array<int, string>` ([#347](https://github.com/crazy-goat/workerman-bundle/issues/347))

### Deprecated

- `Utils::reboot()` is deprecated since 0.17.0 and remains deprecated; `Utils::reload()` is the replacement. `reboot()` is scheduled for removal in the next major release. No internal call sites remain in the bundle ([#318](https://github.com/crazy-goat/workerman-bundle/issues/318))

### Tests

- Add event ordering and `__invoke` fallback tests to `TaskHandlerTest` and `ProcessHandlerTest` ([#276](https://github.com/crazy-goat/workerman-bundle/issues/276))
- Add `onWorkerStart` invocation tests to `ServerWorkerTest` ([#284](https://github.com/crazy-goat/workerman-bundle/issues/284))
- Add in-process pipeline coverage and gate live-server test in `MiddlewareTest` ([#288](https://github.com/crazy-goat/workerman-bundle/issues/288))
- Add coverage for `processFiles` non-array drop branch in `RequestConverterTest` ([#294](https://github.com/crazy-goat/workerman-bundle/issues/294))
- Replace source-grep test in `SchedulerWorkerSigchldTest` with behavioral test using reflection ([#302](https://github.com/crazy-goat/workerman-bundle/issues/302))

### Docs

- Add class-level and constructor PHPDoc to `AsTask` and `AsProcess` attributes ([#309](https://github.com/crazy-goat/workerman-bundle/issues/309))
- Add class-level PHPDoc to `HttpRequestHandler` explaining the request lifecycle ([#320](https://github.com/crazy-goat/workerman-bundle/issues/320))
- Add class-level and method PHPDoc to `Request` class ([#321](https://github.com/crazy-goat/workerman-bundle/issues/321))
- Add class-level PHPDoc to Start/Error events marking them as extension points ([#335](https://github.com/crazy-goat/workerman-bundle/issues/335))
- Fix orphaned footnote notation for php-event extension note in README ([#311](https://github.com/crazy-goat/workerman-bundle/issues/311))
- Add License section and MIT badge to README so users can see the project's license at a glance ([#300](https://github.com/crazy-goat/workerman-bundle/issues/300))
- Normalise `**` list/emphasis markers to `*` / blockquote format across the README for consistent rendering ([#310](https://github.com/crazy-goat/workerman-bundle/issues/310))

## [0.21.0] - 2026-05-29

### Security

- Validate `kernel_class` in PHAR stub generation — reject invalid PHP class names to prevent code injection ([#263](https://github.com/crazy-goat/workerman-bundle/issues/263))
- Validate PHAR alias before stub generation — reject filenames with dangerous characters that could alter generated stub code ([#259](https://github.com/crazy-goat/workerman-bundle/issues/259))
- Restrict runtime directory creation to explicit `0700` mode — prevents other users on multi-user systems from reading PID/status files ([#270](https://github.com/crazy-goat/workerman-bundle/issues/270), [#274](https://github.com/crazy-goat/workerman-bundle/issues/274), [#453](https://github.com/crazy-goat/workerman-bundle/issues/453))

### Performance

- Pre-compose middleware pipeline once at startup instead of rebuilding on every request ([#266](https://github.com/crazy-goat/workerman-bundle/issues/266))
- Remove per-request `Timer::add(0, ...)` for terminate scheduling — reduces event-loop timer churn ([#273](https://github.com/crazy-goat/workerman-bundle/issues/273))
- Skip file processing in `RequestConverter` when no files are present in the request ([#277](https://github.com/crazy-goat/workerman-bundle/issues/277))

### Changed

- Remove `PharHelper::getProjectDir` — thin wrapper that duplicates `rtrim()` with no added value ([#316](https://github.com/crazy-goat/workerman-bundle/issues/316))
- Make `WorkermanCompilerPass` final — leaf class with no subclasses ([#312](https://github.com/crazy-goat/workerman-bundle/issues/312))
- Extract `buildServerBag()` and `detectFormData()` from `RequestConverter::toSymfonyRequest()` — reduces a 180-line method to coordinated delegates ([#301](https://github.com/crazy-goat/workerman-bundle/issues/301))
- Extract helper methods from `HttpRequestHandler::__invoke()` — eliminates duplicate terminate try/catch ([#291](https://github.com/crazy-goat/workerman-bundle/issues/291))
- Extract magic timeout numbers into named constants in `ServerManager` — replaces opaque formula comment ([#295](https://github.com/crazy-goat/workerman-bundle/issues/295))
- Extract shared `RecursiveDirectoryIterator` setup into a single method — removes duplicated boilerplate in Polling/Inotify watchers ([#285](https://github.com/crazy-goat/workerman-bundle/issues/285))
- Extract shared `AbstractErrorListener` and `AbstractHandler` base classes — eliminates near-identical code in Task/Process error listeners and handlers ([#278](https://github.com/crazy-goat/workerman-bundle/issues/278), [#275](https://github.com/crazy-goat/workerman-bundle/issues/275))
- Extract `configureHandler()` from `ServerWorker::onWorkerStart()` — reduces closure complexity

### Fixed

- Fix `StaticFilesMiddleware` to work with `phar://` stream wrappers — `realpath()` returns `false` for `phar://` paths, making the middleware unusable when running as PHAR/standalone binary ([#447](https://github.com/crazy-goat/workerman-bundle/issues/447))
- Fix `README.md` RebootStrategyInterface example — wrong FQCN caused copy-paste to fail ([#289](https://github.com/crazy-goat/workerman-bundle/issues/289))
- Add `ext-zip` and `ext-inotify` to CI, fix test assertions for missing extensions
- Fix PHPStan type annotations in test helpers

### Tests

- Add end-to-end tests for `Runner::run()` covering all decomposed entry points and process lifecycle ([#260](https://github.com/crazy-goat/workerman-bundle/issues/260))
- Cover full `ServerManager` public surface with integration tests ([#264](https://github.com/crazy-goat/workerman-bundle/issues/264))
- Invoke `HttpRequestHandler` in test instead of only testing construction and inheritance ([#253](https://github.com/crazy-goat/workerman-bundle/issues/253))
- Add tests for `AsProcess` and `AsTask` attributes covering all configuration options ([#247](https://github.com/crazy-goat/workerman-bundle/issues/247))
- Verify `gc_collect_cycles()` is actually invoked in `MemoryRebootStrategy` ([#271](https://github.com/crazy-goat/workerman-bundle/issues/271))

### Docs

- Add troubleshooting guide for long-running worker semantics — covers common pitfalls with stateful services, memory leaks, connection reuse ([#283](https://github.com/crazy-goat/workerman-bundle/issues/283))
- Resolve `@internal` vs public-API contradiction in `Utils` class — `Utils::reload()` is now explicitly documented as a public API for programmatic graceful worker reload. Removed `@internal` annotation, added PHPDoc, and documented usage in README ([#290](https://github.com/crazy-goat/workerman-bundle/issues/290))
- Disambiguate `bin/console` in README — clarify it refers to the application's console, not the bundle's `bin/` directory; add `bin/README.md` documenting the bundle's development scripts ([#282](https://github.com/crazy-goat/workerman-bundle/issues/282))
- Exclude `docs/superpowers/` planning artifacts from Composer package export ([#298](https://github.com/crazy-goat/workerman-bundle/issues/298))
- Expand `composer.json` keywords and description for Packagist discoverability ([#299](https://github.com/crazy-goat/workerman-bundle/issues/299))

## [0.20.0] - 2026-05-26

### Security

- Add extension denylist + allowlist filtering for static file serving in `StaticFilesMiddleware` ([#235](https://github.com/crazy-goat/workerman-bundle/issues/235))
- Fix TOCTOU race in `SchedulerWorker` PID file handling — uses exclusive flock with strict permissions ([#240](https://github.com/crazy-goat/workerman-bundle/issues/240))
- Add zip-slip protection to `SfxDownloader::extractZip` — validates entry paths against destination ([#252](https://github.com/crazy-goat/workerman-bundle/issues/252))
- Block cross-scheme redirects and require SHA-256 checksum for SFX downloads ([#433](https://github.com/crazy-goat/workerman-bundle/issues/433))

### Performance

- Add LRU cache and conditional `If-Modified-Since` / `If-None-Match` support to `StaticFilesMiddleware` — reduces redundant file reads and 304 responses ([#254](https://github.com/crazy-goat/workerman-bundle/issues/254))
- Shard `PollingMonitorWatcher` directory scan across ticks with `MAX_FILES_PER_TICK` — prevents event-loop starvation on large source trees ([#246](https://github.com/crazy-goat/workerman-bundle/issues/246))
- Defer `gc_collect_cycles` and call `memory_get_usage()` once instead of twice in `MemoryRebootStrategy` ([#250](https://github.com/crazy-goat/workerman-bundle/issues/250), [#272](https://github.com/crazy-goat/workerman-bundle/issues/272))
- Replace 10-year `DatePeriod` construction with O(1) `DateTime::add()` in `PeriodicalTrigger::getNextRunDate` ([#239](https://github.com/crazy-goat/workerman-bundle/issues/239))

### Added

- New `ListenScheme` enum for type-safe listen scheme configuration, replacing stringly-typed switch ([#305](https://github.com/crazy-goat/workerman-bundle/issues/305))
- New `BuildPathResolver` class consolidating duplicated `resolveXxxPath` helpers across build commands ([#242](https://github.com/crazy-goat/workerman-bundle/issues/242))
- New `ServiceMethod` value object replacing stringly-typed `"service::method"` concatenation ([#258](https://github.com/crazy-goat/workerman-bundle/issues/258))
- New `SfxSourceResolver` class extracted from `BuildBinCommand::resolveSfx` ([#238](https://github.com/crazy-goat/workerman-bundle/issues/238))
- New `e2e/README.md` explaining e2e directory purpose and contributor guidance

### Changed

- Moved PHAR stub from inline HEREDOC to `resources/phar-stub.tpl` template file ([#234](https://github.com/crazy-goat/workerman-bundle/issues/234))
- Split `ServicesConfigurator::configure()` into per-domain private methods ([#249](https://github.com/crazy-goat/workerman-bundle/issues/249))
- Split `SfxDownloader::extractZip` into staged methods with typed exception ([#251](https://github.com/crazy-goat/workerman-bundle/issues/251))
- Replaced stringly-typed listen-scheme switch with `ListenScheme` enum ([#305](https://github.com/crazy-goat/workerman-bundle/issues/305))
- `SchedulerWorker::$handler` is now readonly on a final class — prevents latent read-before-init bug ([#262](https://github.com/crazy-goat/workerman-bundle/issues/262))
- `SupervisorWorker` is now `final` (consistent with other workers) ([#265](https://github.com/crazy-goat/workerman-bundle/issues/265))

### Fixed

- Symfony version matrix badge in README now includes `^8.0` to match `composer.json` constraint ([#257](https://github.com/crazy-goat/workerman-bundle/issues/257))

### Tests

- Add `KernelFactoryTest` covering factory creation, boot, and shutdown ([#224](https://github.com/crazy-goat/workerman-bundle/issues/224))
- Add `RuntimeTest` covering runtime path resolution and environment handling ([#228](https://github.com/crazy-goat/workerman-bundle/issues/228))
- Add `ResolverTest` covering `resolve()` tuple shape, closure invocation, and error propagation ([#230](https://github.com/crazy-goat/workerman-bundle/issues/230))
- Add `ByteFormatterTest` covering all unit boundaries and fractional values ([#241](https://github.com/crazy-goat/workerman-bundle/issues/241))
- Add `TaskErrorListenerTest` and `ProcessErrorListenerTest` covering error dispatch and logging ([#237](https://github.com/crazy-goat/workerman-bundle/issues/237))

### Docs

- Add `UPGRADE.md` covering breaking changes from 0.12 through 0.17 ([#256](https://github.com/crazy-goat/workerman-bundle/issues/256))
- Document `build.sfx.sha256` and `build.sfx.allow_insecure` configuration options ([#267](https://github.com/crazy-goat/workerman-bundle/issues/267))
- Document `workerman:server` connections output columns ([#269](https://github.com/crazy-goat/workerman-bundle/issues/269))
- Clean up stale "What's new in this fork" section in README — no longer advertises deprecated `serve_files` ([#268](https://github.com/crazy-goat/workerman-bundle/issues/268))
- Add `e2e/README.md` explaining e2e directory purpose and contributor guidance

## [0.19.0] - 2026-05-25

### Security

- Validate URI and HTTP method in `RequestConverter` before propagation to Symfony — prevents header injection via crafted requests ([#220](https://github.com/crazy-goat/workerman-bundle/issues/220))
- Cookie header merged with comma allows cookie smuggling — added strict cookie parsing ([#217](https://github.com/crazy-goat/workerman-bundle/issues/217))
- `StaticFilesMiddleware` path traversal — replaced naive concatenation with explicit path-join helper ([#226](https://github.com/crazy-goat/workerman-bundle/issues/226))
- Add `trusted_hosts` configuration option for Host header enforcement — non-matching hosts return 400 before kernel boot ([#213](https://github.com/crazy-goat/workerman-bundle/issues/213))
- Nullify request/response references in `SymfonyController` on exception path — prevents request-scope memory leak across requests ([#303](https://github.com/crazy-goat/workerman-bundle/issues/303))

### Performance

- `DefaultResponseStrategy` sends large responses in chunks with configurable chunk size, eliminating full-body buffering ([#236](https://github.com/crazy-goat/workerman-bundle/issues/236))
- `StreamedResponseStrategy` streams body in chunks via `ob_start` callback instead of buffering entire body — reduces peak RSS from response size to `chunk_size * 2` ([#229](https://github.com/crazy-goat/workerman-bundle/issues/229))
- `BinaryFileResponseStrategy` chains `onClose` callbacks instead of overwriting, enabling multiple cleanup handlers ([#225](https://github.com/crazy-goat/workerman-bundle/issues/225))
- Batch-load all `ReflectionProperty` instances in a single `ReflectionClass` call on the hot path ([#222](https://github.com/crazy-goat/workerman-bundle/issues/222))
- Extract `BinaryFileResponseReflector` — consolidates reflection helpers and caches them by file class ([#223](https://github.com/crazy-goat/workerman-bundle/issues/223))

### Added

- New `ProcessInspector` and `StatusFileReader` classes extracted from `ServerManager` god class ([#211](https://github.com/crazy-goat/workerman-bundle/issues/211))
- New `PharFileFilter` and `ExcludePattern` named classes extracted from `PharBuilder` inline filter ([#227](https://github.com/crazy-goat/workerman-bundle/issues/227))
- New `BinaryFileResponseReflector` helper class for cached reflection access ([#223](https://github.com/crazy-goat/workerman-bundle/issues/223))
- New `FileUploadValidator` focused validation methods replacing monolithic `validateFileEntry` ([#208](https://github.com/crazy-goat/workerman-bundle/issues/208))
- `PharHelper::resolveRuntimePath()` as the single shared method for PHAR path resolution ([#211](https://github.com/crazy-goat/workerman-bundle/issues/211))

### Changed

- `ConfigLoader` is now injected directly into `ServerManager` instead of probing the DI container via service locator ([#214](https://github.com/crazy-goat/workerman-bundle/issues/214))
- `Runner::run()` refactored into focused helper methods with clear single responsibilities ([#210](https://github.com/crazy-goat/workerman-bundle/issues/210))
- `SchedulerWorker::runCallback()` refactored into extracted parent/child/error branches with shared cleanup ([#219](https://github.com/crazy-goat/workerman-bundle/issues/219))
- `ConfigurationTreeBuilder::configure()` split into per-section builders reducing a 260-line method to coordinated delegates ([#216](https://github.com/crazy-goat/workerman-bundle/issues/216))
- `RequestConverter::processFiles()` refactored to handle non-array file entries with proper logging ([#207](https://github.com/crazy-goat/workerman-bundle/issues/207))

### Tests

- Add `SchedulerWorker` behavioral tests covering fork, flock, and PID lifecycle ([#209](https://github.com/crazy-goat/workerman-bundle/issues/209))
- Add `InotifyMonitorWatcherTest` covering `isFlagSet`, `start`, `watchDir`, `onNotify` ([#212](https://github.com/crazy-goat/workerman-bundle/issues/212))
- Add `FileMonitorWorkerTest` covering file monitor worker lifecycle ([#218](https://github.com/crazy-goat/workerman-bundle/issues/218))
- Add `SupervisorWorkerTest` covering process lifecycle, signal handling, and error dispatch ([#215](https://github.com/crazy-goat/workerman-bundle/issues/215))
- Add `FileMonitorWatcherTest` for `create()` factory and `checkPattern()` ([#221](https://github.com/crazy-goat/workerman-bundle/issues/221))
- Add `PharHelper` unit tests for `resolveRuntimePath()` ([#211](https://github.com/crazy-goat/workerman-bundle/issues/211))

### Docs

- Add Configuration reference section covering all top-level config options ([#243](https://github.com/crazy-goat/workerman-bundle/issues/243))
- Add `docs/README.md` index page for user-facing documentation ([#244](https://github.com/crazy-goat/workerman-bundle/issues/244))
- Document `reload_strategy.memory` in README ([#233](https://github.com/crazy-goat/workerman-bundle/issues/233))
- Add Middlewares section to README with `StaticFilesMiddleware` example ([#231](https://github.com/crazy-goat/workerman-bundle/issues/231))
- Document that `servers.listen` is effectively required ([#232](https://github.com/crazy-goat/workerman-bundle/issues/232))
- Use unprivileged port (8080) in README quick-start example ([#245](https://github.com/crazy-goat/workerman-bundle/issues/245))

### Fixed

- Reorder `CHANGELOG.md` 0.16.0 to correct reverse-chronological position ([#255](https://github.com/crazy-goat/workerman-bundle/issues/255))

## [0.18.0] - 2026-05-20

### Added

- PHAR and standalone binary packaging support ([#191](https://github.com/crazy-goat/workerman-bundle/issues/191))
  - New `workerman:build:phar` command to build PHAR archives with dynamic stub
  - New `workerman:build:bin` command to create standalone binaries (SFX + custom php.ini + PHAR)
  - New `PharHelper` utility for detecting PHAR mode and resolving runtime paths outside the archive
  - New `build` configuration section for PHAR exclusions, custom php.ini, and SFX sources
  - `--kernel-class` CLI option for overriding kernel class in PHAR stub
  - File monitor automatically disabled in PHAR mode
  - `ConfigLoader` fallback when cache is missing for PHAR scenarios
  - See [docs/build-packaging.md](docs/build-packaging.md) for full documentation and examples

### Changed

- `Runner` source path is now configurable instead of hardcoded to `tests/App` ([#130](https://github.com/crazy-goat/workerman-bundle/issues/130))

### Fixed

- Improved cache warmup error messages to include exit codes, signal numbers, and status details ([#129](https://github.com/crazy-goat/workerman-bundle/issues/129))
- Closed `proc_open` pipes in test bootstrap to prevent file descriptor leaks ([#170](https://github.com/crazy-goat/workerman-bundle/issues/170))
- Replaced `boolval()` with `(bool)` cast for consistent style across the codebase ([#159](https://github.com/crazy-goat/workerman-bundle/issues/159))
- Added missing `final` keyword to `MiddlewareTest` and `StaticFilesMiddlewareTest` ([#168](https://github.com/crazy-goat/workerman-bundle/issues/168))
- Removed redundant `getFileInfo()` call on `SplFileInfo` object in `PollingMonitorWatcher` ([#166](https://github.com/crazy-goat/workerman-bundle/issues/166))
- Replaced deprecated `LevelSetList::UP_TO_PHP_82` with `withPhpSets()` in `rector.php` ([#164](https://github.com/crazy-goat/workerman-bundle/issues/164))
- Enabled `composer audit block-insecure` to report insecure packages instead of silently ignoring them ([#43](https://github.com/crazy-goat/workerman-bundle/issues/43))
- Aligned test namespace with PSR-4 `autoload-dev` mapping ([#167](https://github.com/crazy-goat/workerman-bundle/issues/167))
- Updated `phpunit.xml` schema version to match installed PHPUnit 10.5 ([#162](https://github.com/crazy-goat/workerman-bundle/issues/162))
- Pinned PHP version to 8.2 in CI lint job for deterministic behavior ([#169](https://github.com/crazy-goat/workerman-bundle/issues/169))
- Replaced flaky composer audit shell-based test with resilient JSON-based E2E tests ([#188](https://github.com/crazy-goat/workerman-bundle/issues/188))

## [0.17.0] - 2026-05-19

### Added

- Added `Utils::reload()` method as the canonical name for graceful worker restart ([#32](https://github.com/crazy-goat/workerman-bundle/issues/32))
  - `Utils::reboot()` is preserved as a deprecated alias with deprecation notice
  - Updated all internal callers and watcher classes
  - See [UPGRADE.md](UPGRADE.md#upgrading-to-017) for details

- Added `SymfonyController` injection via DI into `HttpRequestHandler` ([#158](https://github.com/crazy-goat/workerman-bundle/issues/158))
  - `HttpRequestHandler` now accepts `SymfonyController $controller` via constructor injection
  - `WorkermanCompilerPass` registers `workerman.symfony_controller` service with autowiring alias
  - Removed unused `KernelInterface` and `ResponseConverter` dependencies
  - See [UPGRADE.md](UPGRADE.md#upgrading-to-017) for details

### Changed

- Replaced `require` pattern in `WorkermanBundle` with proper injectable classes ([#145](https://github.com/crazy-goat/workerman-bundle/issues/145))
  - Extracted configuration tree building into `ConfigurationTreeBuilder`
  - Extracted service registration into `ServicesConfigurator`
  - Removed `src/config/configuration.php` and `src/config/services.php`

- Removed unnecessary `array_map` calls and simplified data flow in `WorkermanCompilerPass` ([#24](https://github.com/crazy-goat/workerman-bundle/issues/24))

- composer.json `audit.abandoned` config from `"ignore"` to `"report"` so abandoned package warnings are no longer silently suppressed ([#163](https://github.com/crazy-goat/workerman-bundle/issues/163))

### Fixed

- Removed FPM-specific no-op calls (`ignore_user_abort()`, `connection_aborted()`) from `StreamedBinaryFileResponse` — these have no effect in Workerman's event-driven architecture ([#160](https://github.com/crazy-goat/workerman-bundle/issues/160))
  - Added 14 unit tests and 1 E2E test for streamed binary file response

- Extracted magic string `'+10 year'` to class constant `MAX_SCHEDULE_HORIZON` in `PeriodicalTrigger` ([#156](https://github.com/crazy-goat/workerman-bundle/issues/156))

### Removed

- Removed dead `StreamResponseInterface` and `streamContent()` method from `StreamedBinaryFileResponse` — the generator-based streaming was never called by the response pipeline; `BinaryFileResponseStrategy` handles it via `withFile()` ([#165](https://github.com/crazy-goat/workerman-bundle/issues/165))
  - See [UPGRADE.md](UPGRADE.md#upgrading-to-017) for details

- Removed 8 permanently skipped tests from `HttpRequestHandlerTest` that were never executed ([#154](https://github.com/crazy-goat/workerman-bundle/issues/154))

## [0.16.0] - 2026-05-18

### Added

- Added configurable cache warmup timeout ([#142](https://github.com/crazy-goat/workerman-bundle/issues/142), [#180](https://github.com/crazy-goat/workerman-bundle/pull/180))
  - New `cache_warmup_timeout` configuration node with `min(1)` validation
  - New `WORKERMAN_CACHE_WARMUP_TIMEOUT` environment variable support
  - Removed hardcoded `CACHE_WARMUP_TIMEOUT` from Runner

### Security

- RequestConverter no longer trusts `X-Forwarded-Proto` header
  unconditionally. HTTPS is now detected only from the actual SSL transport
  layer. Users behind reverse proxies must configure Symfony's trusted
  proxies. ([#152](https://github.com/crazy-goat/workerman-bundle/issues/152))
  - See [UPGRADE.md](UPGRADE.md#upgrading-to-016) for details

### Fixed

- Fixed `Runner::run()` — `mkdir()` return value now checked to prevent silent failures ([#151](https://github.com/crazy-goat/workerman-bundle/issues/151))
  - Throws `\RuntimeException` with clear message when directory creation fails
  - Double `is_dir()` check handles race condition between check and `mkdir()` call

- Fixed `Runner::run()` — added timeout for cache warmup, use `posix_kill` instead of `exit` ([#141](https://github.com/crazy-goat/workerman-bundle/issues/141))
  - Added `CACHE_WARMUP_TIMEOUT` constant (30 seconds)
  - Use `posix_kill()` to avoid deadlock with extensions that register shutdown handlers
  - Handle SIGKILL as success, SIGTERM as error

- Fixed `ProcessHandler` and `TaskHandler` — validate dynamic method calls to prevent worker crashes ([#153](https://github.com/crazy-goat/workerman-bundle/issues/153), [#174](https://github.com/crazy-goat/workerman-bundle/pull/174))
  - Extracted shared validation into `ServiceMethodHelper`
  - Moved method existence check inside try-catch for graceful error handling

- Fixed `Utils::cpuCount()` — handle null from `shell_exec('nproc')` ([#150](https://github.com/crazy-goat/workerman-bundle/issues/150))
  - Added `is_string()` check for nproc output
  - Return 1 as safe fallback when nproc is unavailable (e.g., minimal containers)

- Fixed `PeriodicalTrigger` — removed useless `assert()` ([#178](https://github.com/crazy-goat/workerman-bundle/issues/178))

- Fixed `SchedulerWorker` — log exceptions in child process instead of swallowing ([#178](https://github.com/crazy-goat/workerman-bundle/issues/178))
  - When a scheduled task throws an exception in a forked child process,
    the exception is now logged with diagnostic information

- Fixed `ServerManager` — replaced hardcoded `sleep(1)` with polling loop ([#155](https://github.com/crazy-goat/workerman-bundle/issues/155), [#179](https://github.com/crazy-goat/workerman-bundle/pull/179))
  - Applied polling pattern to `getServerStatus()` and `getConnections()`

- Fixed `WorkermanCompilerPass::referenceMap()` — improved PHPDoc ([#171](https://github.com/crazy-goat/workerman-bundle/issues/171))
  - Described what the method does
  - Tightened `@param` type to match `findTaggedServiceIds()` return shape

- Fixed CI: upgraded `actions/checkout` from v2 to v6.0.2 with SHA pinning ([#172](https://github.com/crazy-goat/workerman-bundle/pull/172))
- Fixed CI: pinned `shivammathur/setup-php` to commit SHA in tests workflow ([#149](https://github.com/crazy-goat/workerman-bundle/issues/149), [#175](https://github.com/crazy-goat/workerman-bundle/pull/175))

## [0.15.0] - 2026-04-15

### Security

- Enabled branch protection on `master` branch ([#132](https://github.com/crazy-goat/workerman-bundle/issues/132))
  - Required status checks: `Tests/lint` and `Tests/tests`
  - Require branches to be up to date before merging
  - Require conversation resolution before merging
  - No approval count required (solo dev project)

### Added

- Added `ServerAction` enum for type-safe command actions ([#135](https://github.com/crazy-goat/workerman-bundle/issues/135))
  - Replaces string-based action constants with strongly-typed enum
  - Cases: START, STOP, RESTART, RELOAD, STATUS
  - Used by `WorkermanCommand` and `ServerManager` for improved type safety

- Added validation in `ConfigLoader::warmUp()` to ensure all config sections are set before caching ([#35](https://github.com/crazy-goat/workerman-bundle/issues/35))
  - New `ConfigSection` enum with cases: WORKERMAN, PROCESS, SCHEDULER
  - Throws `LogicException` with descriptive message when any section is missing
  - Prevents incomplete configuration from being cached

- Added pre-push git hook to run `composer lint` before pushing ([#137](https://github.com/crazy-goat/workerman-bundle/issues/137))
  - Hook runs static analysis and code style checks before push
  - Prevents pushing code that doesn't pass linting

### Fixed

- Fixed `TriggerFactory` fragile cron expression detection heuristic ([#34](https://github.com/crazy-goat/workerman-bundle/issues/34), [#138](https://github.com/crazy-goat/workerman-bundle/issues/138))
  - Uses `CronExpression::isValidExpression()` for robust detection instead of exception-based heuristic
  - Added `class_exists` check for graceful handling when package is not installed

- Fixed `SupervisorWorker` — removed `sleep(1)` hack and added proper logging ([#36](https://github.com/crazy-goat/workerman-bundle/issues/36), [#143](https://github.com/crazy-goat/workerman-bundle/issues/143))
  - Removed arbitrary 1-second sleep that was causing race conditions
  - Added proper logging for state transitions and errors
  - Improved reliability of worker supervision

- Fixed `WorkermanCompilerPass` — replaced anonymous class with proper named class ([#37](https://github.com/crazy-goat/workerman-bundle/issues/37), [#144](https://github.com/crazy-goat/workerman-bundle/issues/144))
  - Extracted anonymous class from `config/compilerpass.php` to `src/DependencyInjection/WorkermanCompilerPass.php`
  - Added comprehensive unit tests for compiler pass functionality

### Changed

- **Breaking**: Config cache format changed from numeric indices to string keys ([#35](https://github.com/crazy-goat/workerman-bundle/issues/35))
  - **Old format:** `[0 => ..., 1 => ..., 2 => ...]`
  - **New format:** `['workerman' => ..., 'process' => ..., 'scheduler' => ...]`
  - Uses `ConfigSection` enum values as keys for clarity and type safety
  - **Migration**: Clear cache after upgrade: `rm -rf var/cache/*`
  - See [UPGRADE.md](UPGRADE.md#upgrading-to-015) for details

## [0.14.0] - 2026-04-14

### Deprecated

- `Request::withHeader()` is deprecated ([#38](https://github.com/crazy-goat/workerman-bundle/issues/38))
  - Use `setHeader()` instead
  - `withHeader()` is kept as alias for backward compatibility

### Added

- Added `ServerWorker` SSL certificate validation for HTTPS/WSS servers ([#18](https://github.com/crazy-goat/workerman-bundle/issues/18))
  - Validates that `local_cert` and `local_pk` are provided for SSL transport
  - Checks that certificate and key files are readable
  - Throws clear `\InvalidArgumentException` messages instead of cryptic SSL errors

### Fixed

- **Critical**: Fixed `Middleware Pipeline` — closure capturing wrong request in middleware chain ([#21](https://github.com/crazy-goat/workerman-bundle/issues/21))
  - Changed closure to use `$input` parameter instead of outer scope `$request`
  - Request-modifying middleware now correctly affects subsequent middleware in the chain

- Fixed `KernelFactory` — singleton kernel state reset between requests ([#22](https://github.com/crazy-goat/workerman-bundle/issues/22))
  - Kernel now properly resets services between requests to prevent memory leaks
  - Uses Symfony's `services_resetter` to reset services tagged with `kernel.reset`

- Fixed `RequestConverter` — missing nested file handling ([#26](https://github.com/crazy-goat/workerman-bundle/issues/26))
  - Forms with `files[0]`, `files[avatar]`, or `<input name="documents[]" multiple>` now work correctly
  - Added recursive file processing for nested file arrays

- Fixed `ResponseConverter` — generic HTTP header normalization ([#25](https://github.com/crazy-goat/workerman-bundle/issues/25))
  - All headers are now properly normalized from lowercase to PascalCase
  - Previously only 6 headers were normalized; now uses generic transformation

- Fixed `Runner` — proper error handling for fork and cache warmup ([#23](https://github.com/crazy-goat/workerman-bundle/issues/23))
  - `pcntl_fork()` error (`-1`) now throws exception instead of falling into indefinite wait
  - Child process exit code properly reflects boot success/failure
  - Parent process now detects cache warmup failures in forked child

### Changed

- **Breaking**: `ResponseConverterStrategyInterface::convert()` now requires a `TcpConnection` parameter
  - All strategy implementations must be updated to accept the new parameter
  - Enables connection-aware features like immediate temp file cleanup on connection close
  - **Migration**: Add `TcpConnection $connection` parameter to your custom strategy's `convert()` method
  - See [UPGRADE.md](UPGRADE.md#upgrading-to-014) for details

- `BinaryFileResponseStrategy` now deletes temp files immediately after connection closes
  - Uses Workerman's `onClose` callback instead of loading file into memory
  - Works correctly for both small and large files (no timing issues with `Timer::add`)
  - Cleaner lifecycle management — cleanup tied to actual connection state
  - More memory efficient: files are streamed directly from disk instead of being loaded into memory

- `RequestConverter::toSymfonyRequest()` now returns empty content for multipart/form-data requests
  - Matches PHP-FPM behavior where `php://input` is not available for multipart
  - Previously `getContent()` returned full raw body including file contents
  - Files remain accessible via `$request->files` as before
  - **Migration**: If your code relies on reading raw multipart body via `getContent()`, you'll need to adapt it
  - See [UPGRADE.md](UPGRADE.md#upgrading-to-014) for details

- `StreamedBinaryFileResponse::streamContent()` simplified chunking logic
  - Removed redundant inner while loop that was effectively a no-op
  - Fixed length calculation to use actual data length (`strlen($data)`) instead of requested bytes (`$read`)
  - Fixes incorrect chunk count for files where fread() returns fewer bytes than requested
  - Fixes (#27)

## [0.13.0] - 2026-04-05

### Added

- Added test helper methods in `RequestConverterTest` for temp file cleanup and request creation ([#88](https://github.com/crazy-goat/workerman-bundle/issues/88))
  - Added `tearDown()` for automatic temp file cleanup
  - Added `createTempFile()` helper method
  - Added `createRequestWithFiles()` helper method
  - Reduces test boilerplate and improves readability

- Added `QUERY_STRING` to server bag in `RequestConverter` ([#66](https://github.com/crazy-goat/workerman-bundle/issues/66))
  - Enables `$request->server->get('QUERY_STRING')` to return query string
  - Enables Symfony's `getQueryString()` to work correctly

- Added `REQUEST_TIME` and `REQUEST_TIME_FLOAT` to server bag in `RequestConverter` ([#67](https://github.com/crazy-goat/workerman-bundle/issues/67))
  - Enables Symfony profiler and debug toolbar to show request duration
  - Sets values using `time()` and `microtime(true)` at request conversion time

- Added `SERVER_PORT` and `SERVER_NAME` to server bag in `RequestConverter` ([#65](https://github.com/crazy-goat/workerman-bundle/issues/65))
  - Enables `$request->getPort()` for non-standard ports (8080, 8443, etc.)
  - Required for Symfony's `getPort()` to return correct value when Host header has no port
  - Falls back to port 80 and localhost when connection is not available
  - Detects HTTPS from port 443 or `X-Forwarded-Proto: https` header
  - Sets `HTTPS=on` for HTTPS requests, enabling proper `getScheme()` behavior

- Added E2E tests for `StreamedResponse` in `SymfonyControllerTest` ([#69](https://github.com/crazy-goat/workerman-bundle/issues/69))

- Added E2E tests for HTTPS detection in `SymfonyControllerTest` ([#64](https://github.com/crazy-goat/workerman-bundle/issues/64))
  - Tests verify HTTPS detection from port 443 and X-Forwarded-Proto header
  - Tests validate `isSecure()`, `getScheme()` behavior

### Fixed

- Added E2E test verifying `SERVER_PROTOCOL` includes HTTP/ prefix ([#60](https://github.com/crazy-goat/workerman-bundle/issues/60))
  - Test validates fix from PR #101: `'HTTP/' . $rawRequest->protocolVersion()`

### Changed

- **Critical**: Priority-based strategy ordering is now enforced in compiler pass
  - Strategies are sorted by priority tag value (descending) before registration
  - Makes strategy ordering resilient to service registration order changes
  - See [UPGRADE.md](UPGRADE.md#upgrading-to-013) for details

## [0.12.0] - 2026-04-04

### Added

- Extracted `ResponseConverter` from `SymfonyController` using Strategy Pattern ([#72](https://github.com/crazy-goat/workerman-bundle/issues/72))
  - New `ResponseConverterStrategyInterface` for pluggable response conversion strategies
  - New `ResponseConverter` orchestrator that selects and executes appropriate strategy based on response type
  - New `DefaultResponseStrategy` for handling standard Symfony responses
  - New `NoResponseStrategyException` for when no matching strategy is found
  - Priority-based strategy registration via DI container tags (`workerman.response_converter.strategy`)
  - Foundation for implementing BinaryFileResponse, StreamedResponse, and EventStreamResponse support (#69, #70, #71)

- Added `BinaryFileResponseStrategy` for proper file download support ([#70](https://github.com/crazy-goat/workerman-bundle/issues/70))
  - Handles `BinaryFileResponse` using Workerman's native `withFile()` for efficient streaming
  - Supports `SplTempFileObject` (in-memory temp files) by reading content directly to body
  - Supports `deleteFileAfterSend` by reading file into memory and deleting immediately
  - Supports range requests (offset/maxlen) for partial content delivery
  - Uses reflection with graceful fallback for accessing Symfony's private properties

- Added `StreamedResponseStrategy` for `StreamedResponse` and `EventStreamResponse` (SSE) support ([#71](https://github.com/crazy-goat/workerman-bundle/issues/71))
  - Uses output buffering to capture streamed content and convert to Workerman Response
  - Registered with priority 50 (between BinaryFileResponse=100 and Default=0)
  - Phase 1 implementation: finite streams only; infinite SSE streams (generators with yield) will block until completion

- Typed exception hierarchy for better error handling and monitoring ([#93](https://github.com/crazy-goat/workerman-bundle/issues/93))
  - New `WorkermanExceptionInterface` marker interface to catch all bundle exceptions
  - New `WorkermanException` abstract base class extending `\RuntimeException`
  - Domain-specific exception hierarchies:
    - `ServerException` with `ServerAlreadyRunningException`, `ServerNotRunningException`, `ServerStopFailedException`
    - `ValidationException` (extends `\InvalidArgumentException`) with `FileUploadValidationException`, `ConfigurationValidationException`
    - `SchedulerException` (extends `\InvalidArgumentException`) with `InvalidTriggerException`, `InvalidCronExpressionException`
    - `MiddlewareException` (extends `\InvalidArgumentException`) with `InvalidMiddlewareException`, `StaticFileMiddlewareException`
    - `KernelException` with `KernelCreationException`, `InvalidCacheDirectoryException`
  - All new exception classes are `final` with single-responsibility names

### Changed

- **Breaking**: Replaced generic PHP exceptions with typed exceptions throughout the codebase
  - 9 `\InvalidArgumentException` throw sites replaced with domain-specific validation/scheduler/middleware exceptions
  - 2 `\RuntimeException` throw sites replaced with `KernelCreationException` and `InvalidCacheDirectoryException`
  - 1 `\LogicException` throw site replaced with `InvalidCronExpressionException`
  - See [UPGRADE.md](UPGRADE.md#upgrading-to-012) for details

### Removed

- **Breaking**: Removed root-level exception classes (moved to `Exception` namespace)
  - `CrazyGoat\WorkermanBundle\ServerAlreadyRunningException` → `CrazyGoat\WorkermanBundle\Exception\ServerAlreadyRunningException`
  - `CrazyGoat\WorkermanBundle\ServerNotRunningException` → `CrazyGoat\WorkermanBundle\Exception\ServerNotRunningException`
  - `CrazyGoat\WorkermanBundle\ServerStopFailedException` → `CrazyGoat\WorkermanBundle\Exception\ServerStopFailedException`
  - See [UPGRADE.md](UPGRADE.md#upgrading-to-012) for details

### Fixed

- **Critical**: Fixed `RequestConverter` missing `REMOTE_ADDR`, breaking `getClientIp()` and trusted proxies ([#61](https://github.com/crazy-goat/workerman-bundle/issues/61))
  - Reads client IP and port from Workerman's `TcpConnection` object
  - `$request->getClientIp()` now returns actual client IP instead of null
  - Trusted proxy mechanism (`isFromTrustedProxy()`, `X-Forwarded-*` headers) now works correctly
  - Fallback values (`127.0.0.1:0`) provided for unit test scenarios

- **Critical**: Fixed `BinaryFileResponse` returning empty body for file downloads ([#70](https://github.com/crazy-goat/workerman-bundle/issues/70))
  - `BinaryFileResponse::getContent()` returns `false`, causing empty responses
  - New `BinaryFileResponseStrategy` uses Workerman's `withFile()` for proper streaming
  - File downloads via `$this->file()` or `BinaryFileResponse` now work correctly

- **Critical**: Fixed RequestConverter bypassing ServerBag, breaking HTTP authentication and server bag reads ([#59](https://github.com/crazy-goat/workerman-bundle/issues/59))
  - HTTP headers are now converted to `HTTP_*` format in server bag (CGI convention)
  - `Authorization` header is correctly parsed into `PHP_AUTH_USER`/`PHP_AUTH_PW` for Basic/Digest auth
  - `Content-Type`, `Content-Length`, `Content-MD5` use CGI convention (no `HTTP_` prefix)
  - `SERVER_PROTOCOL` now has correct `HTTP/1.1` format instead of `1.1`
  - `$request->getUser()` and `$request->getPassword()` now work correctly
  - `$request->server->get('HTTP_HOST')` and other server bag reads now return expected values

### Migration Guide

For detailed migration instructions for all breaking changes, see [UPGRADE.md](UPGRADE.md#upgrading-to-012).

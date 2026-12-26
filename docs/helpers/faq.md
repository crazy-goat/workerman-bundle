# FAQ — Recurring Pitfalls and Solutions

**How to read this file:** load the tag index below, pick the tags that match
your diff, read only those `###` entries — never the whole file.

**Who writes here:** only the person who merges; subagents propose, never append
(see [README.md](README.md)).

## Tag index

<!-- kb-index:start -->
- `bc` — FAQ-002
- `benchmarks` — FAQ-028
- `bin` — FAQ-031
- `binary-file` — FAQ-002
- `by-ref` — FAQ-029
- `checksum` — FAQ-003
- `ci` — FAQ-011, FAQ-032, FAQ-033, FAQ-034, FAQ-037
- `closures` — FAQ-023
- `config` — FAQ-024, FAQ-035
- `config-cache` — FAQ-005, FAQ-036
- `content-length` — FAQ-001
- `control-plane` — FAQ-016
- `coverage` — FAQ-010, FAQ-011
- `daemon` — FAQ-007, FAQ-008, FAQ-009, FAQ-039, FAQ-040
- `date-time` — FAQ-021, FAQ-022
- `deprecation` — FAQ-024, FAQ-029
- `docker` — FAQ-005
- `docs` — FAQ-019
- `download` — FAQ-003
- `env` — FAQ-036
- `flock` — FAQ-043
- `gc` — FAQ-023
- `gh` — FAQ-017
- `git-hooks` — FAQ-015
- `github-actions` — FAQ-033
- `grpc` — FAQ-007
- `head` — FAQ-001, FAQ-002
- `headers` — FAQ-012, FAQ-025, FAQ-027
- `http` — FAQ-001, FAQ-002, FAQ-012, FAQ-025, FAQ-027, FAQ-041
- `inotify` — FAQ-006
- `jitter` — FAQ-020
- `lint` — FAQ-015, FAQ-031, FAQ-037
- `listen-scheme` — FAQ-019
- `logging` — FAQ-008
- `long-running` — FAQ-018, FAQ-042
- `macos` — FAQ-007
- `master` — FAQ-016
- `memory` — FAQ-023
- `middleware` — FAQ-004
- `mocks` — FAQ-022
- `permissions` — FAQ-005, FAQ-036, FAQ-040
- `php-strings` — FAQ-027
- `php82` — FAQ-037, FAQ-043
- `php84` — FAQ-029
- `phpbench` — FAQ-028
- `phpstan` — FAQ-014, FAQ-029
- `ports` — FAQ-009
- `process` — FAQ-007, FAQ-030, FAQ-032, FAQ-038, FAQ-039, FAQ-042, FAQ-043
- `reflection` — FAQ-038
- `response-strategy` — FAQ-001, FAQ-002
- `runner` — FAQ-036
- `scheduler` — FAQ-020, FAQ-021
- `security` — FAQ-027, FAQ-041
- `sfx` — FAQ-003
- `signals` — FAQ-042
- `state` — FAQ-018
- `static-files` — FAQ-004
- `streamed-response` — FAQ-002
- `symfony-config` — FAQ-035
- `tests` — FAQ-006, FAQ-007, FAQ-008, FAQ-009, FAQ-010, FAQ-011, FAQ-012, FAQ-013, FAQ-014, FAQ-022, FAQ-025, FAQ-028, FAQ-030, FAQ-031, FAQ-032, FAQ-034, FAQ-035, FAQ-037, FAQ-038, FAQ-039, FAQ-040
- `timers` — FAQ-013
- `triage` — FAQ-017
- `upgrade` — FAQ-016
- `vendor` — FAQ-025, FAQ-041
- `yaml` — FAQ-034
<!-- kb-index:end -->

## HTTP responses

### HEAD + app-set Content-Length: re-adding the header duplicates it; rewrite the serialized tail instead
<!-- kb: id=FAQ-001 date=2026-08-10 tags=http,head,content-length,response-strategy trigger="changing HEAD handling or Content-Length in src/Http" hits=0 status=active -->

Workerman's `Response::__toString()` **unconditionally appends** its computed `Content-Length` (only `Transfer-Encoding` suppresses it), so for HEAD (empty body) merely un-stripping the application's Content-Length in `ResponseConverter` emits *two* conflicting headers — the #579 desync hazard. The fix (#643) strips for non-HEAD, preserves the app value for HEAD, and `HeadResponse` rewrites the trailing computed value at serialization time. Also: `BinaryFileResponseStrategy` must re-strip the preserved header or `Http::encode()`'s `array_merge_recursive` duplicates it; `prepare()` already removes Content-Length for 1xx/204/304, so no extra guards were needed there.

### BinaryFileResponse HEAD: setContent(null) is a no-op, so withFile() streams the body — thread the method into the strategy
<!-- kb: id=FAQ-002 date=2026-08-10 tags=http,head,binary-file,streamed-response,response-strategy,bc trigger="touching a response strategy, BinaryFileResponse or StreamedResponse" hits=0 status=active -->

`BinaryFileResponse::setContent(null)` (Symfony's `prepare()` for HEAD) is a no-op — it does not detach the file, unlike `StreamedResponse`. So the #643 fix did not help the file path: the strategy still called `withFile()`, and `Http::encode()` (which receives only the `Response`, not the `Request`) read and sent the whole file (`$length = 0` = "whole file", not "zero bytes"). The fix (#683) adds an opt-in `RequestMethodAwareResponseConverterStrategyInterface` (redeclares `convert()` with `$requestMethod`); `ResponseConverter` dispatches on `instanceof` so external strategies stay BC-safe (a param on the base interface is a hard BC break even with a default). For HEAD the file strategy emits a bodyless `HeadResponse` (Content-Length = the size `prepare()` set; `Range` is `GET`-only) and never calls `withFile()`; a `deleteFileAfterSend` file is unlinked synchronously (`onBufferDrain` does not fire for a bodyless response). `StreamedResponseStrategy` sends only the head for HEAD (no chunked terminator) and never runs the stream callback.

## SFX downloads

### A failed-checksum or unusable artifact must be unlinked, or every later build fails the same way
<!-- kb: id=FAQ-003 date=2026-08-10 tags=sfx,download,checksum trigger="editing SfxDownloader or any download/verify path" hits=0 status=active -->

`SfxDownloader::fetch()` short-circuits on `is_file($destination)` and re-verifies existing bytes, so a downloaded artifact that fails SHA-256 verification (or a zip with no usable SFX entry) poisons every subsequent fetch until removed by hand — the download is never retried. `fetch()` now unlinks the failed artifact on both paths (#642). Only the checksum path appends an explicit 'the failed artifact was removed' note to the exception message — and only when the unlink actually succeeded; zip-extraction failures rethrow the original exception (type and message preserved) after unlinking. Same class of behavior as `writeStream()`, which unlinks the partial artifact on transfer abort (e6fa1b2, #585): never leave bytes behind that a later run will trust. As of #671, the same principle extends to partially extracted zip entries: `extractToDirectory()` tracks each entry as it is extracted and removes all of them (plus auto-created parent directories, sorted by path depth descending) on mid-extraction failure; `extractZip()` removes all extracted entries when `locateSfxEntry()` throws `SfxExtractionException`. Removal failures are `error_log()`d, consistent with the archive-unlink pattern.

## Static files

### File-only rules must be gated on the last path component
<!-- kb: id=FAQ-004 date=2026-08-09 tags=static-files,middleware trigger="changing StaticFilesMiddleware path or extension rules" hits=0 status=promoted gate="tests/StaticFilesMiddlewareTest.php (residue-suffix directory + allowlist cases)" -->

Promoted — `isFilePathBlocked()` applies the `allowed_extensions` allowlist and residue-extension blocking only to the final component (`array_key_last`, `$isFile`); `tests/StaticFilesMiddlewareTest.php` pins dotted-directory (`assets.dist/`, `backup.bak/`), extensionless and dotfile cases (issue #637).

## Config cache

### Warm-as-root cache trips the ownership guard at boot
<!-- kb: id=FAQ-005 date=2026-08-09 tags=config-cache,permissions,docker trigger="config cache ownership, Docker/container deployment" hits=0 status=active -->

Since 0.25.0 the config cache file (`{cacheDir}/workerman/config.cache.php`) must be owned by the process that loads it. Warming it as `root` in a Docker build and starting as another user is a hard boot `RuntimeException` (launcher process, before any fork), not a warning. Worked examples: README § "Config cache and runtime user" and security.md § "Containerised deployments (Docker)" — link, don't restate.

The one escape hatch (#648) is `WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE=1`, which downgrades refusals to warnings for deployments that explicitly trust the directory. It is a **documented security downgrade** (the cache file is executed PHP): only unambiguous truthy values enable it (fail-closed), strict mode stays default. See security.md § "Guard downgrade (explicit opt-out)"; never recommend it as a first-line fix for warm-as-root.

### An env-var bridge set only in `loadExtension()` never reaches consumers constructed before kernel boot — resolve lazily instead
<!-- kb: id=FAQ-036 date=2026-08-21 tags=config-cache,permissions,env,runner trigger="adding an env-var bridge for a class constructed outside DI, or touching CacheWarmupTimeoutConfig / ConfigCacheGuardConfig" hits=0 status=active -->

`CacheWarmupTimeoutConfig` is set from `WorkermanBundle::loadExtension()`, but `Runner` builds its `ConfigLoader` and validates the config cache in the launcher main process **before** kernel boot, so a loadExtension-only bridge is invisible there (the warm-up fork's `set()` does not propagate to the parent; `Runtime::getRunner()` also runs pre-boot). The #648 opt-out (`ConfigCacheGuardConfig`) therefore resolves `$_SERVER`/`$_ENV`/`getenv()` lazily per call with `set()` as override; any bridge that must work on every construction path should do the same. This is why `WORKERMAN_CACHE_WARMUP_TIMEOUT` was inert on the Runner path (#759, regression from #528).

## Test suite

### Even filtered PHPUnit runs stop the shared daemon on shutdown
<!-- kb: id=FAQ-039 date=2026-09-17 tags=tests,daemon,process trigger="running filtered PHPUnit checks alongside a full suite in the same checkout" hits=0 status=active -->

The global [test bootstrap](../../tests/App/bootstrap.php) starts the daemon and unconditionally registers its stop callback, even for workflow-only filters. A short run can therefore stop a concurrent suite's daemon and delete shared markers. Serialize PHPUnit runs, or follow the [isolated-container setup](../../CONTRIBUTING.md#running-tests-in-docker-no-local-php-needed) with separate filesystem/PID state and network ports; separate worktrees alone do not isolate host ports. Observed during #714 review (PR #822); the unchanged suite passed when rerun serially.

### Testing an `inotify_add_watch()` failure without exhausting watch limits
<!-- kb: id=FAQ-006 date=2026-08-10 tags=tests,inotify trigger="writing tests for InotifyMonitorWatcher" hits=0 status=active -->

To exercise `InotifyMonitorWatcher::watchDir()`'s failure branch, queue a
`IN_CREATE|IN_ISDIR` event and delete the directory before the event is
processed: `inotify_add_watch()` then fails deterministically with ENOENT.
Do not try to exhaust `/proc/sys/fs/inotify/max_user_watches` — it is
host-specific and slow. (Inotify events are queued synchronously at syscall
time, so `mkdir` → `rmdir` → `invokeOnNotify` is race-free.)

### grpc extension on macOS: stop timeouts, zombie masters, no worker restarts
<!-- kb: id=FAQ-007 date=2026-08-09 tags=tests,grpc,macos,daemon,process trigger="daemon hangs, zombie master or no worker restart on macOS" hits=0 status=active -->

If `grpc` is loaded (Homebrew PHP), `grpc_shutdown()` **can hang indefinitely in forked children** on affected macOS setups ([#651](https://github.com/crazy-goat/workerman-bundle/issues/651)):

- `start -d`'s intermediate can hang. Since #720 a zombie master is detected via `ps -o stat= -p <pid>` (`Z`/empty = dead), so `stop()` no longer times out, but the **hung intermediate still leaks** on non-Linux (`killOrphanedIntermediateFork()` is Linux-only, #722). Clean up repo-scoped (never a bare `pkill -f WorkerMan`):
  ```bash
  pkill -9 -f 'tests/App/index.php'; rm -f var/run/workerman.pid*
  ```
- A self-called `exit()` in a process service hangs the worker (no restarts). The bundle SIGKILLs worker children when grpc is loaded (`Util\ProcessTerminator`, #650); task children use a `php -n -r 'exit(<code>);'` hand-off instead. Do not `exit()` — return. Same for **forked test children**: kill with `posix_kill(getmypid(), SIGKILL)`, never `exit()`.
- Expect **exactly one** start-up warning in `var/log/workerman.log`: `GRPC_ENABLE_FORK_SUPPORT` unset means "set it"; set means SIGKILL termination — mutually exclusive.

CI (Linux, no grpc) exercises none of this. `pcntl_waitpid` answers only for **direct children**; on non-Linux the state comes from `ps`, and any inspection failure (exec disabled, `ps` 126/127) fails closed as alive with a warning.

### Don't write start-up warnings to stderr before daemonize()
<!-- kb: id=FAQ-008 date=2026-08-09 tags=tests,daemon,logging trigger="adding start-up output in Runner or anything before daemonize()" hits=0 status=active -->

`Runner`'s grpc warning must go to the Workerman log file only. Writing to
`STDERR` before `daemonize()` killed launchers spawned with a closed stderr
pipe under `proc_open` (SIGPIPE) — the daemon never started and
stop/reload commands failed. `Worker::log()` is equally unusable there: its
`safeEcho()` path reads `Worker::$outputStream`, which is only initialized
inside `runAll()` (feof() on null).

### Symfony Runtime and `Worker::daemonize()` reset the umask to 0
<!-- kb: id=FAQ-040 date=2026-09-24 tags=tests,daemon,permissions trigger="trying to control file modes in the test daemon by setting umask in index.php or the bootstrap" hits=0 status=active -->

`Symfony\Runtime\GenericRuntime::__construct()` calls `umask(0o000)` in debug, and `Workerman\Worker::daemonize()` calls `umask(0)` before forking workers, so setting `umask(0077)` at the top of `tests/App/index.php` (or before starting the daemon) is overwritten before the kernel writes `var/cache`/`var/log`. `tests/App/bootstrap.php` pins the umask for the PHPUnit process and calls `harden_test_var_tree()` **after** `workerman_start()` to chmod the daemon's tree (drop group/other bits on dirs, group/other write on files). See #778.

### "Address already in use" when running `composer test`
<!-- kb: id=FAQ-009 date=2026-11-07 tags=tests,ports,daemon trigger="composer test fails with connection errors or 'Address already in use' on the test ports" hits=0 status=promoted gate="AGENTS.md + CONTRIBUTING.md document WMB_PORT_HTTP/SECOND/THIRD and php tests/App/index.php stop; tests/TestPortsTest.php covers the resolution" -->

Promoted — ports default to 8888/9999/9991 and are overridden with `WMB_PORT_HTTP`/`WMB_PORT_SECOND`/`WMB_PORT_THIRD` (resolved by `tests/App/TestPorts.php`); `php tests/App/index.php stop` clears a stale daemon.

### How the test suite works
<!-- kb: id=FAQ-010 date=2026-08-08 tags=tests,coverage trigger="running or debugging the test suite" hits=0 status=promoted gate="composer.json test scripts + AGENTS.md" -->

Promoted — the three scripts live in `composer.json`; ports 8888/9999/9991 and the daemon stop command in `AGENTS.md`. Gotcha that survives here: on slow hosts (grpc/macOS) Composer's 300 s process timeout can kill `phpunit` mid-run — raise it with `COMPOSER_PROCESS_TIMEOUT=1800 composer test`.

### CI enforces an 80% line-coverage floor
<!-- kb: id=FAQ-011 date=2026-08-08 tags=tests,coverage,ci trigger="adding logic that needs coverage" hits=0 status=promoted gate="composer.json coverage:check + tests/CoverageCiGateTest.php" -->

Promoted — the floor is defined once in `composer.json` (`coverage:check`) and asserted by `tests/CoverageCiGateTest.php`; rationale in [decisions.md](decisions.md) (DEC-007).

### Fork-helper readiness markers must kill the child when the wait fails
<!-- kb: id=FAQ-030 date=2026-08-17 tags=tests,process trigger="moving a readiness wait into a fork helper, or adding a marker-file wait inside a helper that returns \$pid" hits=0 status=active -->

A fork helper that waits for a child-side readiness marker **inside the helper** (before `return $pid`) orphans the child when the wait fails: the exception propagates before the test's `try/finally { killChildBlocking($pid); }` is entered, and the child runs forever. Wrap the wait in a try/catch (`AssertionFailedError`) that kills the child (`killChildBlocking` guards with `posix_kill($pid, 0)` against double-kill) and rethrows. Helpers using `waitForFile` need no wrapper — it never asserts and always returns `$pid`. Introduced in #592.

### `bin/` is inside linter scope in this repo
<!-- kb: id=FAQ-031 date=2026-08-17 tags=lint,bin,tests trigger="reviewing or editing a file under bin/, or relying on 'bin/ is outside linter scope'" hits=0 status=promoted gate="phpstan.neon.dist paths + .php-cs-fixer.dist.php Finder both include bin/" -->

Promoted — `phpstan.neon.dist` and `.php-cs-fixer.dist.php` both include `bin/`, so `bin/lint.sh` covers it; coverage excludes it (`phpunit.xml` `<source>` is `src/` only) (verified #592).

### Underscore header test fixtures need a literal `_` character
<!-- kb: id=FAQ-012 date=2026-08-09 tags=tests,http,headers trigger="writing a fixture for the underscore-header drop path" hits=0 status=active -->

When building a raw HTTP header fixture to exercise the underscore-header
drop path, put a real `_` in the name (e.g. `X-Dropped_1`). Writing the
word `X-Underscore-1` produces hyphens only (`x-underscore-1`), which
parses as a normal header and sails past the drop filter — the test then
exercises nothing. See [decisions.md](decisions.md) for the bounded-logging
decision behind #638.

### Initialize `Workerman\Timer` with the test event loop before calling `onWorkerStart`
<!-- kb: id=FAQ-013 date=2026-08-08 tags=tests,timers trigger="unit-testing ServerWorker timers or the timeout sweeper" hits=0 status=active -->

When invoking `ServerWorker::onWorkerStart` directly in a unit test, initialize `Workerman\Timer` with the test event loop first — otherwise it registers process-level alarm timers instead of timers on the test loop. Timer-count assertions see an empty loop after `runEventLoopFor` (`Select::stop()` calls `deleteAllTimer()`), and because sweeper bookkeeping is second-granular (`time()`), "closed within X" tests must run the loop for more than two sweep intervals (e.g. 2.2 s for a 1 s interval) to avoid phase flakes.

### Byte-oriented test helpers must prove the `chr()` range to PHPStan
<!-- kb: id=FAQ-014 date=2026-08-08 tags=tests,phpstan trigger="writing a test helper that turns an int into a byte" hits=0 status=active -->

PHPStan requires `chr()` arguments to be provably within `0..255`. When a test
helper accepts an integer byte, guard that range before calling `chr()` rather
than suppressing the diagnostic.

## Git hooks

### Pre-push hook runs `composer lint` before every push
<!-- kb: id=FAQ-015 date=2026-08-08 tags=git-hooks,lint trigger="a push is rejected by the hook, or the hook needs changing" hits=0 status=promoted gate="bin/install-git-hook.php + tests/BinDirectoryTest.php" -->

Promoted — installed by `php bin/install-git-hook.php` and asserted by `tests/BinDirectoryTest.php`; usage and the `--no-verify` escape hatch are in [bin/README.md](../../bin/README.md).

## Control plane / master identification

### `stop`/`reload`/`status` refuse to signal after a 0.25.0 upgrade
<!-- kb: id=FAQ-016 date=2026-08-10 tags=control-plane,master,upgrade trigger="control commands refuse to signal a running master" hits=1 status=active -->

Master identification fails closed since 0.25.0 (#584): without the `.fingerprint` sidecar next to the pid file, control commands refuse to signal. Since #657 the message distinguishes "Workerman is not running …" / "(master process \<pid\> is not alive)" from "Cannot verify master process \<pid\>: …" (fingerprint mismatch or missing sidecar); the fail-closed behaviour is unchanged. Bites when (1) upgrading without stopping the old server first (stop *before* upgrading), (2) on macOS/BSD the cmdline fallback is absent so the fingerprint is the only identity check (one restart restores it), or (3) immediately after `start -d` returns, before pid file + fingerprint exist — wait for both. To recover an unverifiable master: read the PID from the pid file, verify with `ps -p <pid> -o pid,comm,args`, kill by hand (never a bare `pkill -f WorkerMan`), remove the stale pid file, start once. Full guidance: UPGRADE.md "Upgrading to 0.25" (#640).

## GitHub CLI

### `gh issue list` returns at most 30 issues by default
<!-- kb: id=FAQ-017 date=2026-08-08 tags=gh,triage trigger="listing or searching GitHub issues" hits=0 status=promoted gate="bin/pick-issue.sh paginates; docs/workflow.md step 7 mandates --limit 200" -->

Promoted — `bin/pick-issue.sh` paginates and `docs/workflow.md` step 7 mandates `--limit 200` in every triage command.

## Long-running worker gotchas

### Symfony container / service state survives requests
<!-- kb: id=FAQ-018 date=2026-08-08 tags=long-running,state trigger="stateful services, kernel.reset, request-to-request leakage" hits=0 status=active -->

Workerman keeps the kernel and DI container alive across requests, so stateful services (Doctrine `EntityManager`, buffering Monolog handlers, caching repositories, statics/globals) leak data between requests. See [docs/troubleshooting.md](../troubleshooting.md) for detection and mitigation (`kernel.reset`, `EntityManager::clear()`, reload strategies). The `services_resetter` must also run on kernel/response exceptions, independently of `TerminableInterface`: `terminateIfNeeded()` clears request references even without kernel termination, and failure paths reset before rethrowing so the error response still sends (#572).

## Documentation claims vs. runtime support

### README used to list `tcp://` as a supported scheme, but `ListenScheme` rejects it
<!-- kb: id=FAQ-019 date=2026-08-09 tags=docs,listen-scheme trigger="documenting or changing the supported listen schemes" hits=0 status=active -->

Older README and the `listen` node's `info()` text listed `tcp://`, but `ListenScheme::fromListen()` throws `UnsupportedListenSchemeException` for it — `tests/Worker/ListenSchemeTest.php` asserts `tcp://0.0.0.0:9090` is *invalid*. Only `http://` and `https://` work; `ws://`/`wss://` are rejected with a dedicated message until WebSocket support lands (#908, #909). README and `info()` now match the enum (#590). Keep them in sync unless real `tcp://` or WebSocket support is added.

## Scheduler / date-time

### JitterTrigger wraps the real trigger — unwrap it before type-checking the schedule
<!-- kb: id=FAQ-020 date=2026-08-10 tags=scheduler,jitter trigger="branching on a trigger type in the scheduler" hits=0 status=active -->

`TriggerFactory::create()` returns a `JitterTrigger($trigger, $jitter)` whenever `jitter > 0`, so
checks like `$trigger instanceof PeriodicalTrigger` silently miss jittered periodical schedules.
`schedulerCallback()` in `SchedulerWorker` unwraps via the `JitterTrigger::innerTrigger()`
accessor before applying the fixed-rate rebasing (issue #565), and `JitterTrigger` exposes
`innerTrigger()` for exactly this. Any future code branching on the trigger type must unwrap
`JitterTrigger` first — or jittered tasks silently take the wrong path.

### DateInterval has no fractional-second parser — set `f` yourself or use `'500 ms'`
<!-- kb: id=FAQ-021 date=2026-08-10 tags=scheduler,date-time trigger="sub-second intervals or periodical triggers" hits=0 status=active -->

`new \DateInterval('PT0.5S')` and `DateInterval::createFromDateString('0.5 seconds')` both throw
(`Unknown or bad format`). Fractional intervals only work via a unit name string
(`createFromDateString('500 ms')` → `s=0, f=0.5`) or by setting the property
manually (`$i = new \DateInterval('PT0S'); $i->f = 0.5;`). `DateTimeImmutable::add()`
honours `f` and preserves microseconds, so `format('U.u')` round-trips sub-second
precision. Used for the sub-second `PeriodicalTrigger` support (issue #565).

### `new \DateTimeImmutable('+1 second')` in a mock `willReturn` is evaluated once
<!-- kb: id=FAQ-022 date=2026-08-10 tags=tests,mocks,date-time trigger="stubbing a date-returning collaborator called more than once" hits=0 status=active -->

A stub configured as `->willReturn(new \DateTimeImmutable('+1 second'))` returns the
same fixed absolute date on every call — the relative string is parsed once at
stub-configuration time. If the code under test calls `getNextRunDate()` repeatedly
(loop or rebound scheduling), stub relative to an injected argument instead, e.g.
`willReturnCallback(fn(\DateTimeImmutable $now) => $now->modify('+1 second'))`.

## Closures / garbage collection

### Mutual by-reference capture (`&$a` / `&$b`) between two closures is a reference cycle
<!-- kb: id=FAQ-023 date=2026-08-10 tags=closures,gc,memory trigger="closures that reference each other in a long-lived worker" hits=0 status=active -->

Two closures capturing each other **by reference** cannot be freed by refcounting — only the cycle collector reclaims them (in a long-lived worker: ~2.4 KB uncollectable per download, a full collection every ~3 300 events, unbounded under `gc_disable()`). Fix: both closures capture one small shared state object **by value** (same handle is not a cycle) and self-removal uses a flag on the state, not closure identity. Corollary: never store a closure *inside* an object that closure captures (store data, not handlers). See `scheduleFileCleanup()` + `FileCleanupState` (#573). A **single self-capturing re-entrant closure** (`$next = function () use (&$next, …)`) is the same cycle; the class-based fix is a re-entrant `__invoke()` object that receives itself (`$next = $this`) without storing it back — `MiddlewareDispatcher` (#563).

## Symfony config tree

### Changing a `->min()`/`->max()` bound needs an accept AND a reject test — and one field per `process()` call
<!-- kb: id=FAQ-035 date=2026-08-20 tags=config,tests,symfony-config trigger="loosening or tightening a Symfony Config ->min()/->max() bound on a node, or writing a config validation test" hits=0 status=active -->

When a bound changes (e.g. #625 loosened `connection_timeout`/`keepalive_timeout` from `min(1)` to `min(0)`), pin BOTH sides: one test asserting the new boundary value is accepted (and passed through unchanged), one asserting the just-out-of-range value still raises `InvalidConfigurationException`. Without the reject test, a later edit that drops `->min(0)` lets negative values pass silently into a runtime that treats them as "disabled" — the config-level guard erodes with no test failure. Second gotcha: Symfony's `Processor` throws on the FIRST invalid child node, so a single `process()` call feeding two out-of-range fields only exercises the first-declared node's bound. Feed one field per call — a `#[DataProvider]` yielding one override at a time, the other fields taking their tree defaults — so every constrained node is pinned independently (review rounds 2–3 of #625). The config tree being stricter than the runtime (negatives rejected while the runtime tolerates them) is fine and intentional; the tests just pin it.

### `setDeprecated()` fires only when the key is actually present in config
<!-- kb: id=FAQ-024 date=2026-08-10 tags=config,deprecation trigger="deprecating a node in the Symfony config tree" hits=0 status=active -->

Symfony's `ArrayNode::finalizeValue()` (vendor/symfony/config/Definition/ArrayNode.php) triggers a child node's deprecation only in the `array_key_exists($name, $value)` branch — an absent key takes the node's default and `continue`s silently. So marking a node deprecated while it keeps `addDefaultsIfNotSet()` / a default value is safe: users who never set the key see no deprecation, users who do set it get the notice. This is how `servers[].static_files` was deprecated alongside `serve_files`/`root_dir` (issue #591) without spamming every config load. The `static_files` deprecation also doubles as the "visible signal" for the allowlist trap: setting `static_files.allowed_extensions` with a service-registered `StaticFilesMiddleware` is still a no-op for the middleware, but no longer silent.

## Control-character filters (RequestConverter)

### `strcspn()`/`strpbrk()` masks are literal byte sets — `..` ranges only exist in `addcslashes()`/`trim()`
<!-- kb: id=FAQ-027 date=2026-08-16 tags=http,headers,security,php-strings trigger="writing or reviewing a byte-mask argument to strcspn()/strpbrk(), or replacing an explicit byte list with a range" hits=0 status=promoted gate="tests/RequestConverterTest.php::testBenchmarkControlCharMaskMatchesProduction + testHeaderControlCharacterBoundaryIsRejectedExceptTab" -->

Promoted — list every mask byte explicitly (`RequestConverter::HEADER_VALUE_CONTROL_CHARS`); the mask-equality and exhaustive 0–255 boundary tests gate it. `addcslashes()` *does* honour `..` ranges — do not unify the two forms (PR #735).

## HTTP header parsing / Workerman internals

### Workerman `header()` joins duplicates with `,`, never trims names, and `rawHead()` excludes the trailing CRLF — count-based gates need three corrections
<!-- kb: id=FAQ-025 date=2026-08-15 tags=http,headers,tests,vendor trigger="gating or testing header parsing on a raw-head line count, or relying on Workerman header semantics" hits=0 status=promoted gate="tests/RequestConverterTest.php::testRawHeadMayHaveDuplicates*" -->

Promoted — the four corrections are pinned by `testRawHeadMayHaveDuplicates*` in `tests/RequestConverterTest.php`: `rawHead()` drops the trailing CRLF (no `- 1`), `parseHeaders()` does not trim names, duplicates join with a bare `,`, and middleware-added headers need `Http\Request::addedHeaderCount()` (issue #557).

### The Workerman request cache skips `protocol::input()`
<!-- kb: id=FAQ-041 date=2026-12-26 tags=http,security,vendor trigger="adding code that must see the first bytes of a connection, or every request" hits=0 status=active -->

`TcpConnection::baseRead()` answers a request that it has seen before from a static cache. All connections of a worker share this cache, and Workerman reads it before it calls the protocol class. So a check for each connection or each request in a protocol class can be skipped. Do the check before Workerman reads from the socket, for example in `onConnect`, as `ProxyProtocol` does. Found in #1013 (PR #1287).

### phpbench 1.x: only the `aggregate` report exists — and `#[ParamProviders]` sets arrive as one `array` argument
<!-- kb: id=FAQ-028 date=2026-08-16 tags=benchmarks,tests,phpbench trigger="running a phpbench benchmark in this repo, or adding a parameterized benchmark method (#[ParamProviders])" hits=0 status=active -->

This repo defines only the `aggregate` report (`--report=average` errors with "Not found in known reports"; omit `--report` and `phpbench.json` picks the default). In phpbench 1.x a `#[ParamProviders]` set is injected as a single `array` argument: the bench method must declare `array $params` and read `$params['key']`. Typed named parameters (e.g. `string $value`) fail with a fatal "must not be accessed before initialization" or a TypeError, and the error messages give no hint about the correct shape. The expression generator only populates `variant_name` when the report sets an `aggregate` (partition) including `variant_index`; without it `params`/`variant` render null. `phpbench.json`'s `aggregate` now partitions by `variant_index` and shows a `set` column, so parameterised rows are self-identifying (#736) — `tests/RequestConverterTest` pins it. Discovered in #630 (PR #735).

## PHP / PHPStan pitfalls

### By-ref out-params: PHPStan wants `@param-out`, and "fixing" `?string &$x` by dropping the `?` is a PHP 8.4 deprecation trap
<!-- kb: id=FAQ-029 date=2026-08-16 tags=phpstan,php84,deprecation,by-ref trigger="adding a by-ref out-parameter, or hitting PHPStan error parameterByRef.unusedType" hits=0 status=active -->

PHPStan level 8 rejects a by-ref out-param that is always written before return (`?string &$lower = null`) with `parameterByRef.unusedType`: the method never assigns null, so the nullable part of the type looks unused. The canonical fix is `@param-out string $lower`, which narrows the caller-visible post-call type. Do NOT "fix" it by dropping the `?` — `string &$lower = null` is an *implicitly-nullable* type, deprecated at function-declaration time on PHP >= 8.4. Minimum supported versions (`^8.2` here) are irrelevant: CI runs 8.4/8.5 legs and users install the bundle on them, so the deprecation fires there (verified on 8.5.9: `E_DEPRECATED` for `string &$x = null`, silent for `?string &$x = null`). Also: an uninitialized variable passed by-ref is fine — the callee creates it. Discovered in #726, where the trick shared the callee's internal `strtolower()` cache key with the caller; the invariant that makes that safe (`strtolower(normalize($name)) === strtolower($name)`) is gate-covered by `testNormalizedHeaderNameLowercasesBackToInput`, not by this entry.

## CI / GitHub Actions

### Multiple test files can pin the same workflow YAML — a filter-matched review run catches only one
<!-- kb: id=FAQ-032 date=2026-08-17 tags=ci,tests,process trigger="reviewing or locally validating a .github/workflows/* diff; scoping a review's test run" hits=0 status=active -->

The workflow file is pinned by more than one test class: `tests/GithubWorkflowsTest.php` (the obvious one) and `tests/CoverageCiGateTest.php` (`substr_count('run: composer coverage:check') === 1`, plus the presence checks). In #597 (PR #749) review rounds 1–3 each ran `phpunit --filter GithubWorkflowsTest` only — all green, "no open findings" — while the coder had duplicated the coverage gate into the new `tests-scheduled` job. The full local `composer test` at step 7 caught it (F-7). For a workflow diff, scope the review's test run either to the full suite or to a sweep: `grep -rl 'tests.yaml' tests/` (or `grep -rl '<changed file>' tests/`) — never to the single most obvious test.

### Concurrency group must be per-`github.ref`, with `cancel-in-progress` scoped to the trigger type that wants cancellation
<!-- kb: id=FAQ-033 date=2026-08-17 tags=ci,github-actions trigger="adding a second trigger type to a GitHub Actions workflow that has a concurrency block" hits=0 status=active -->

`group: ${{ github.workflow }}-${{ github.event.pull_request.number }}` is safe only while the workflow triggers exclusively on `pull_request`. Any second trigger (push, schedule, workflow_dispatch) makes non-PR events evaluate the group to `<workflow>-` — one shared group — so `cancel-in-progress: true` starts cancelling unrelated master pushes. The group must be per-run: `github.ref` (or another non-empty per-run value), with `cancel-in-progress: ${{ github.event_name == 'pull_request' }}` so a master run is never cancelled by a later one (post-merge failures stay visible). Discovered in #597: the old group was a latent trap that only became live the moment a push trigger was added.

### Local YAML 1.1 validators read the workflow's top-level `on:` as the boolean `true`
<!-- kb: id=FAQ-034 date=2026-08-17 tags=ci,yaml,tests trigger="locally validating a GitHub Actions workflow with a YAML deserializer" hits=0 status=active -->

PyYAML `safe_load` and Ruby `YAML.load` (YAML 1.1) parse the workflow's top-level `on:` key as the boolean `true` (a YAML 1.1 bool word), so `yaml.safe_load(...)['on']` silently inspects the wrong key. A parse-error check stays sound, but structural assertions on the trigger block need either a custom loader that keeps raw scalar keys (`construct_mapping`), or — the repo's own convention — regexes on the raw text (the workflow-pinning tests use `assertMatchesRegularExpression` on the file contents, which also survives the `on:` gotcha). First hit in #597 (PR #749) while validating the trigger set locally.

### New PHP syntax must be checked against the minimum supported version — local PHP 8.5 hides 8.3-only constructs
<!-- kb: id=FAQ-037 date=2026-09-08 tags=php82,ci,lint,tests trigger="using a recently-added PHP syntax feature while composer.json allows an older minor" hits=0 status=active -->

Mirror image of FAQ-029: `new readonly class` (anonymous readonly class) is PHP 8.3+ and a hard parse error on 8.2, yet shipped green in the #563 cycle because every tool ran on PHP 8.5.10 while `composer.json` allows `^8.2` and CI runs 8.2 legs — caught only in review round 2, with the pre-push lint blind to it. When a diff adds recently-added syntax (anonymous readonly classes, typed class constants, property hooks, asymmetric visibility, `#[\Override]`), sweep the touched files against the *minimum* version. A lint leg pinned to the lowest matrix version is the gate this wants; until then the review + the 8.2 CI leg are the only nets.

## Testing process-inspection code

### Testing unreadable-field fail-closed branches in `final readonly` classes that read real `/proc`
<!-- kb: id=FAQ-038 date=2026-09-09 tags=tests,process,reflection trigger="needing to test an unreadable/edge branch of a final readonly class that reads real /proc for a live process" hits=0 status=active -->

A fail-closed branch (e.g. unreadable UID / start time in `ProcessInspector::matchesFingerprint()`) cannot be reached through a real `/proc` read on a live process: a live process always yields readable values, and making `/proc` genuinely unreadable needs a `hidepid` mount. `final readonly` classes cannot be mocked, and public static readers (`MasterFingerprint::readUidForPid()`) cannot be monkey-patched. The seam that works: extract the branch decision into a private method taking a value DTO (`ProcessSnapshot`) and invoke it via reflection with a crafted snapshot — see the crafted-snapshot tests in `tests/ProcessInspectorTest.php`. Plan for Rector's `RemoveAlwaysElseRector` if the extraction makes the surrounding `if/else` always-return: flatten to early returns. Keep mismatch tests (real `/proc`, wrong values) alongside the crafted-snapshot unreadable tests — they are complementary, not redundant. Discovered in #567 (PR #801).

### Check the inode of a lock file after `flock()`, and clear the stat cache first
<!-- kb: id=FAQ-043 date=2026-12-26 tags=process,flock,php82 trigger="code that locks a file which another process can delete or replace" hits=0 status=active -->

A lock on a deleted file protects nothing, so compare `fstat()` of the handle with `lstat()` of the path after the lock. On PHP 8.2 the path result can come from the stat cache: call `clearstatcache(true, $path)` before it. Never share the descriptor across a fork, because a lock belongs to the open file. See `SchedulerWorker::isPidFileInodeMismatch()` (#1230); the bug showed only in the PHP 8.2 leg of CI.

### Workers run with async signals off
<!-- kb: id=FAQ-042 date=2026-12-26 tags=process,signals,long-running trigger="pcntl_async_signals, pcntl_alarm or a signal handler in an HTTP worker" hits=0 status=active -->

With async signals on, a reload or stop handler of Workerman can run in the middle of a request. `ExecutionTimeLimit` defers these signals and raises them again after the request. PHP also drops a pending signal when the interrupted internal call throws. A test that changes a handler must restore the previous one (`pcntl_signal_get_handler()`), because `tests/App/bootstrap.php` ignores `SIGUSR1`.

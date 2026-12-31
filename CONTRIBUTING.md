# Contributing to Workerman Bundle

Thank you for your interest in contributing to this project!

## What Gates a Merge

`master` is protected by a ruleset: every change goes through a pull request, and the
required status check is **`ci-ok`**. It aggregates the CI jobs:

- **lint** - `bin/lint.sh`: PHP-CS-Fixer, PHPStan, Rector, the knowledge-base,
  CHANGELOG, exception-usage and upgrade-exceptions checks, `shellcheck`, `hadolint`, `composer validate`
  and `composer audit`
- **tests** - PHPUnit across PHP (8.2-8.5) and Symfony (6.4-8.1) versions, plus the
  root-only permission tests
- **phar-e2e** and **docker** - the PHAR build and the Docker test image
- **docs** - CHANGELOG shape, English-only Markdown, relative links

Pull requests that touch only licence or template files skip the heavy jobs. Merge is by squash. The whole
process (issue, worktree, review, pull request, merge) is in
[docs/workflow.md](docs/workflow.md); the project commands are in
[AGENTS.md](AGENTS.md).

## Development Workflow

This section is the short setup and pre-PR checklist. For the issue-to-merge process
see [docs/workflow.md](docs/workflow.md).

### Pre-Push Hook

A pre-push git hook is automatically installed via Composer's post-install scripts. It runs `composer lint` (which calls `bin/lint.sh`) before each push to catch issues early. The hook sets `LINT_SKIP_AUDIT=1`, so `composer audit` runs only in CI.

See [`bin/README.md`](bin/README.md) for details on the hook script.

**To skip the hook** (for emergency pushes):
```bash
git push --no-verify
```

**To manually reinstall the hook**:
```bash
php bin/install-git-hook.php
```

**To remove the hook**:
```bash
rm "$(git rev-parse --git-path hooks)/pre-push"
```

The installer asks git where the hooks folder is (`git rev-parse --git-path hooks`). So it also works in a linked worktree, and it follows `core.hooksPath` if you set it.

### Before Submitting a PR

1. Run linting locally (needs `shellcheck` and `hadolint` on the host):
   ```bash
   composer lint            # same as bin/lint.sh, check only
   composer lint-fix        # same as bin/lint.sh --fix, then checks again
   ```

2. Run tests locally:
   ```bash
   composer test
   ```

   `composer test` runs the tests in parallel in 8 copies of the checkout (`var/parallel/`). Each
   copy has its own ports and its own test daemon. See `test-parallel.php` in
   [bin/README.md](bin/README.md). `composer test:serial` runs all tests one after the other.

   Note: `composer test:serial` and a direct `vendor/bin/phpunit` run boot a real Workerman daemon
   binding ports **8888**, **9999** and **9991** by default for end-to-end HTTP tests. Override them with
   `WMB_PORT_HTTP`, `WMB_PORT_SECOND` and `WMB_PORT_THIRD` (1..65535); the defaults
   and the resolution live in `tests/App/TestPorts.php`, which the kernel,
   bootstrap and every test client share. The listen **address** can be overridden
   with `WMB_LISTEN_ADDR` (default `127.0.0.1`) — see ["Parallel test runs across
   git worktrees"](#parallel-test-runs-across-git-worktrees).

   Some end-to-end tests (the worker time tests and the zero-downtime restart test)
   create working directories under the system temporary directory. Set `WMB_TEST_TMP`
   to an existing directory to use that directory. Use a short path, because these
   tests create Unix sockets in it.

   To run the suite with code coverage locally, you need a coverage driver such
   as PCOV or Xdebug installed and enabled:
   ```bash
   composer test:coverage
   composer coverage:check
   ```

   The `test:coverage` script writes a Clover report to `var/coverage.xml` and
   `coverage:check` parses it to enforce the line-coverage threshold (**80%**),
   defined once in `composer.json`. CI runs the same check with PCOV on the
   PHP 8.2 / Symfony 6.4 matrix leg, so the gate is reproducible locally.
   Fixture runners and the test daemon are separate processes: when a coverage
   run is active they write serialized coverage to `var/coverage-subprocess/`,
   and `bin/test-parallel.php` merges it into the same Clover report before the
   threshold check.

   > **Troubleshooting "Address already in use"**
   > - Find the process occupying the port: `lsof -i :8888` or `ss -tlnp | grep 8888`
   >   (replace the port with your `WMB_PORT_*` override when you use one)
   > - Stop the conflicting service or kill the process (e.g. `kill <PID>`)
   > - If a previous test run was interrupted, a Workerman daemon may still be
   >   running in the background. Stop it manually:
   >   ```bash
   >   php tests/App/index.php stop
   >   ```
   > - To run tests without starting the daemon (you are responsible for starting
   >   it yourself beforehand), run only phpunit:
   >   ```bash
   >   vendor/bin/phpunit
   >   ```
   > - On macOS, ports below 1024 require root. Ports 8888, 9999 and 9991 are
   >   above that threshold and should work without special privileges.

   > **Signal-logic tests and pcntl/posix extensions**
   > Three tests in `UtilsTest` (`testReloadSendsSigusr1`,
   > `testDeprecatedRebootTriggersDeprecation`, `testDeprecatedRebootDelegatesToReload`)
   > require the `pcntl` and `posix` PHP extensions. On macOS these extensions are
   > often disabled by default. To skip them locally, set:
   > ```bash
   > export WORKERMAN_ALLOW_PCNTL_SKIP=1
   > ```
   > CI always loads `pcntl` and `posix` and these tests are executed there.
   > A guard test (`testSignalExtensionsAvailable`) will fail if the extensions
   > are missing and the env var is not set.

3. Run benchmarks locally (optional but recommended for performance-related changes):
   ```bash
   composer bench
   ```

   The benchmark suite uses PHPBench and covers the documented hot paths:
   - `RequestConverter::toSymfonyRequest`
   - `ResponseConverter::convert`
   - `MemoryRebootStrategy::shouldReboot`
   - `PeriodicalTrigger::getNextRunDate`
   - `HttpRequestHandler::__invoke` (composed middleware chain)

   Benchmarks run with 1000 revolutions × 5 iterations after a 1-iteration warmup.
   Results are printed as an aggregate report showing memory peak, mode, and
   relative standard deviation per subject.

   The bench script runs PHPBench with `XDEBUG_MODE=off`, so an installed
   Xdebug does not add per-call overhead or inflate variance. Coverage
   workflows are unaffected — they use PCOV via `composer test:coverage`.

   > **Interpreting results**
   > - `mode` — the most common execution time (lower is better)
   > - `mem_peak` — peak memory allocated during the benchmark
   > - `rstdev` — relative standard deviation (lower means more stable results)
   >
   > When making performance changes, compare the before/after mode values for
   > the relevant benchmark subjects. A regression is suspected when mode
   > increases by more than 5 % on the same hardware.

4. Ensure all checks pass before pushing

5. Update CHANGELOG.md:
   - Add entry under `[Unreleased]` section
   - Follow [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) format
   - Include issue number (e.g., `(#65)`)
   - Use appropriate section: `Added`, `Changed`, `Deprecated`, `Removed`, `Fixed`, `Security`, or `Internal`
   - Use `Internal` for changes that users do not notice (tests, CI, lint, refactoring). Put it last in the version

### Running tests in Docker (no local PHP needed)

If installing PHP 8.2 with `pcntl`, `posix`, `inotify` and a coverage driver
locally is impractical (notably on macOS, where `pcntl`/`posix` are disabled
by default), run the full suite in the bundled Docker image instead. The
image is built on `php:8.2-cli-bookworm` and mirrors the most restrictive CI
leg (PHP 8.2 + Symfony 6.4, PCOV coverage), so a green local Docker run
reproduces the CI gate that blocks a merge.

**Build the image:**

```bash
docker build -t workerman-bundle-test .
```

On **Linux**, pass your UID/GID so bind-mounted `var/` and `.git` stay
writable by your host user:

```bash
docker build --build-arg APP_UID=$(id -u) --build-arg APP_GID=$(id -g) \
  -t workerman-bundle-test .
```

macOS and Windows Docker Desktop users can keep the default `1000/1000` —
Docker Desktop's bind mounts do not honour UIDs, so the caveat does not apply.

**Run the suite** (bind-mount the working tree; persist deps and artifacts in
named volumes so they survive between runs). The full suite needs the working
tree at `/app`. A run without this mount uses the old copy in the image, and
that copy has no `.git/`. Keep `--init`: without it, a stopped test daemon
stays as a zombie process and some tests fail or hang.

```bash
docker run --rm --init -v "$PWD":/app -v wmb-vendor:/app/vendor -v wmb-var:/app/var \
  workerman-bundle-test composer test
```

Coverage check runs the same way (lint needs `shellcheck` and `hadolint`, which are not in
the image; run `bin/lint.sh` on the host):

```bash
docker run --rm --init -v "$PWD":/app -v wmb-vendor:/app/vendor -v wmb-var:/app/var \
  workerman-bundle-test composer test:coverage
docker run --rm --init -v "$PWD":/app -v wmb-vendor:/app/vendor -v wmb-var:/app/var \
  workerman-bundle-test composer coverage:check
```

A `bin/docker-test` helper wraps the bind-mount run, building the image on
first use:

```bash
bin/docker-test                    # composer test
bin/docker-test test:coverage      # composer test:coverage
bin/docker-test coverage:check     # composer coverage:check
```

The test daemon binds ports **8888**, **9999** and **9991** by default inside
the container on `127.0.0.1` — no `-p` port forwarding is needed. This helper
does not forward host `WMB_PORT_*` overrides, so it always uses the defaults
inside; host runs and `bin/docker-test-worktree` accept and forward them. The
`#[RequiresPhpExtension('inotify')]` tests use the container's own `/tmp`, not the
bind mount, so they work as on CI.

#### Live-server skips

A test that needs the running test daemon skips when the daemon is down, so a
targeted local run still works. CI sets `WORKERMAN_REQUIRE_LIVE_SERVER=1`, which
turns the same condition into a failure: a daemon that dies mid-run can no
longer leave the suite green. Other skips are platform- or privilege-gated
(Darwin/Windows-only tests, root-only cache tests, inotify/`shell_exec`
negatives, `phar.readonly` when the run does not pass `-d phar.readonly=0`);
`phpunit --display-skipped` lists them.

#### Parallel test runs across git worktrees

There are two supported ways to run worktrees in parallel.

**On the host**, `composer test` needs no settings: its ports depend on the path of the checkout.
For `composer test:serial`, give every worktree its own port set. The defaults stay
8888/9999/9991, so the first worktree needs no changes; start the second with
all three overrides:

```bash
WMB_PORT_HTTP=18888 WMB_PORT_SECOND=19999 WMB_PORT_THIRD=19991 composer test:serial
```

Each worktree has its own `var/` (daemon PID file, config cache), so only the
ports are shared. The helper resolves the same variables for the daemon, the
wait script and every test client.

Other ports, or a set `WMB_LISTEN_ADDR`, use their own cache directory,
`var/cache/ports-<ports>-<address-hash>`. So a change of the ports or of
`WMB_LISTEN_ADDR` gives a fresh container. Without these variables, the tests
use `var/cache/<env>`. Stop the daemon before you change the address.

**In containers**, each run gets its own network namespace — its own loopback.
`127.0.0.1:8888` in container A is a different stack from `127.0.0.1:8888` in
container B, so N parallel worktree containers are collision-free by
construction: no `-p` publishing, no code change. Build the image once (it is
source-agnostic; source is bind-mounted) and run one container per worktree:

```bash
bin/docker-test-worktree ../wmb-feature
bin/docker-test-worktree ../wmb-bugfix      # run these concurrently,
bin/docker-test-worktree ../wmb-refactor    # no port clashes possible
```

A linked worktree's `.git` is a file pointing at the main checkout's
`.git/worktrees/<name>`, outside the bind mount. The helper mounts that common
git directory read-only at its host path inside the container, so tests that
shell out to `git ls-files` (`MarkdownLinkTest`, `LintScopeTest`) work. It also
removes every `var/cache/<env>` (whole env, including the kernel container
cache) before and after a run, so a container-written cache cannot poison the
next host run. `var` and `var/cache` must be real directories: the helper
refuses a symlinked one and deletes nothing through it. A symlinked
`var/cache/<env>` is removed as a link and its target survives. The path of the
worktree and of the git directory must not contain `:`.

Two rules keep parallel runs safe:

- **Never share `var/` across containers** — including the `wmb-var` named
  volume from the single-checkout workflow above. `var/run/workerman.pid`,
  `var/dispatch_count` and the process markers would collide or corrupt.
  Each worktree's `var/` lives inside its own bind mount; do not add a shared
  var volume to a parallel run.
- **One `vendor/` volume per worktree.** The helper derives
  `wmb-vendor-<worktree-basename>-<path-checksum>` per checkout, so a branch
  that bumps Symfony cannot corrupt another worktree's dependencies. Find stale
  ones with `docker volume ls` and remove them with `docker volume rm <name>`.

Container names (`wmb-<worktree-basename>-<path-checksum>`) are likewise unique
per worktree, also when two worktrees have the same basename. Characters that
Docker does not accept in a basename become `-`.

To `curl` a worktree's test server from the host for manual debugging, use
the ephemeral publish flow: `bin/docker-test-worktree <path> --publish`
starts **only the daemon** in a detached container with ephemeral host mappings
for the three test ports (defaults `8888`/`9999`/`9991`, or the `WMB_PORT_*`
values exported on the host), so Docker assigns each container a random free
host port — guaranteed unique even with several published containers running
at once — prints the `docker port` mappings and blocks until you press Ctrl-C
(which stops the daemon). Point curl at the printed host ports while it runs;
the test suite is not executed in this mode. This requires the daemon to
accept connections on the bridge interface, so the helper also sets
`WMB_LISTEN_ADDR=0.0.0.0`; `tests/App/TestPorts.php` reads it and falls back to
`127.0.0.1` when unset, which keeps plain local runs and non-publish Docker
runs byte-identical to before. Inside a container, network isolation removes
any need to change the port numbers.

Running many containers at once multiplies CPU/memory use; on constrained
hosts cap it per container with e.g. `--cpus`/`--memory` via a plain
`docker run` invocation of your own.

### CI Configuration

The CI workflow (`.github/workflows/tests.yaml`) runs on every pull request, on every push
to `master`, on a weekly schedule (Monday 05:23 UTC), and on demand via `workflow_dispatch`:

- **changes** / **docs**: classify the diff and run the fast documentation checks. A change
  that touches only files no test or linter reads (`LICENSE`, issue and PR templates) skips
  the jobs below. The docs regex is narrow on purpose: PHPUnit checks every tracked
  Markdown file (links, anchors, fences) and `bin/lint.sh` checks `CHANGELOG.md`
- **lint**: runs only `bin/lint.sh`. The scheduled run catches advisories published after a
  merge (`composer audit`) and dependency drift in the unpinned Symfony ranges
- **tests**: PHPUnit across the supported PHP (8.2-8.5) and Symfony (6.4-8.1) matrix; the
  **coverage** job merges the coverage of the PHP 8.2 / Symfony 6.4 legs and enforces the
  line-coverage threshold (80%, defined in `composer.json` -> `coverage:check`). One more leg installs the lowest Workerman version that
  `composer.json` allows. Only four legs run the end-to-end tests (PHPUnit group `e2e`): PHP 8.2 /
  Symfony 6.4, the lowest Workerman leg, PHP 8.4 / Symfony 7.4 and PHP 8.5 / Symfony 8.1. Each of these
  legs is split over two runners (`--shard`), and the first one, which measures the coverage, over three. The other legs run `composer test:no-e2e`. The scheduled run and a manual run use all tests in
  every leg. Give each new `*E2ETest` class the attribute `#[Group('e2e')]`. A test that fails when
  the CPU is busy gets `#[Group('alone')]` on its method: it runs after all other tests, without parallel tests
- **tests-root-permissions**: the root-only `ConfigLoader` and `SslContext` permission tests under `sudo`
- **phar-e2e**: builds a PHAR of the application in `e2e/` and boots it
- **docker**: builds the Docker test image with an existing GID and runs
  `bin/docker-test-worktree` for a linked worktree
- **benchmark**: PHPBench, advisory (does not block merge)
- **ci-ok**: the aggregator and the only required check; on a failing scheduled run it opens
  a "Scheduled CI run failed" issue (or comments on the existing one)

Superseded pull-request runs are cancelled, but a `master` run is never cancelled by a later one.

## Code Standards

- PHP 8.2+ syntax
- Follow PSR-12 coding standards (enforced by PHP-CS-Fixer)
- Static analysis with PHPStan level 8
- Cognitive complexity is capped by PHPStan (`tomasvotruba/cognitive-complexity`, included explicitly in
  `phpstan.neon.dist` because `phpstan/extension-installer` is not installed):
  - the limits are `cognitive_complexity.function` and `cognitive_complexity.class` in `phpstan.neon.dist`
    (currently 20 per function or method and 140 per class); a score equal to the limit passes
  - the same limits apply to every analysed path (`src/`, `tests/`, `benchmarks/`, `bin/`, `tools/`)
  - closures and arrow functions count into the enclosing function or method, so moving a branch into a
    closure does not lower the score; extract a named function or method instead
  - the limits only go down (#1198): a function over the limit is refactored, never excluded.
    `tests/CognitiveComplexityGateTest.php` fails when:
    - a limit is raised, or `phpstan.neon.dist` has a baseline, a `complexity.` ignore, or an include
      other than the extension
    - `phpstan.neon` or `phpstan.dist.neon` is tracked, because either one takes precedence over
      `phpstan.neon.dist`
    - a comment in an analysed PHP file can silence the rule: an `@phpstan-ignore` that names a
      `complexity.` identifier, or an `@phpstan-ignore-next-line` / `@phpstan-ignore-line` whose line
      holds a function, class or attribute (PHPStan treats text after these two as a comment, so they
      silence every error on that line)
    - other `@phpstan-ignore-next-line` uses (on a statement) are allowed; prefer
      `@phpstan-ignore <identifier>`
- Automated refactoring with Rector
- No narrative comments (enforced by the custom PHP-CS-Fixer rule `CrazyGoat/no_narrative_comments` in
  `tools/php-cs-fixer/`; `composer lint` reports a violation, `composer lint-fix` removes it):
  - a docblock holds only tags, with no summary or description: `@param <type> $name`, `@param-out <type> $name`,
    `@return <type>`, `@throws <Class>`, `@var <type> [$name]`, bare `@deprecated` and `@internal`, and
    `@see <target>`; descriptions after a tag are removed, and a docblock left empty is removed
  - `@phpstan-*`, `@psalm-*` and `@template*` tags are kept verbatim; write generics as `@phpstan-extends`,
    `@phpstan-implements`, `@phpstan-method` or `@phpstan-property`, because the plain tags are removed
  - `//`, `#` and `/* */` comments are removed unless they contain a tool directive: `@phpstan-ignore*`,
    `@codeCoverageIgnore*`, `phpcs:` or `@psalm-suppress`
  - explain intent with names, types and tests; put rationale in the issue, the pull request, `docs/` or
    `docs/helpers/` instead of a comment
  - PHPUnit and PHPBench metadata use attributes (`#[DataProvider]`, `#[RequiresPhpExtension]`,
    `#[CoversClass]`, `#[Revs]`, `#[BeforeMethods]`, …), never doc annotations
    (Rector's `PHPUnitSetList::ANNOTATIONS_TO_ATTRIBUTES` converts PHPUnit annotations in `composer lint-fix`;
    the rule leaves a docblock with a PHPUnit or PHPBench annotation untouched, and
    `tests/Tools/NoTestDocAnnotationsTest.php` fails until it is converted by hand)
  - a typed tag whose type cannot be parsed makes `composer lint` fail; fix the type or use the
    `@phpstan-` form of the tag
  - a comment counts as a directive only when the directive starts it (`// @phpstan-ignore …`)

## Deprecation Policy

- Every new deprecation must state a concrete removal version — never an
  open-ended "next major release", which is ambiguous while the bundle is at
  0.x (SemVer gives no compatibility guarantee there). The project's removal
  target for the deprecations currently carried is **1.0** (see
  [UPGRADE.md#deprecations](UPGRADE.md#deprecations)).
- A deprecation older than **six minors** must either be removed or be
  re-justified in writing (records the `since` version and why it still
  stands) before the list grows further. This keeps the deprecation table
  from accumulating indefinitely.

## Reporting Issues

Please use GitHub Issues to report bugs or request features. Include:

- Clear description of the problem
- Steps to reproduce
- Expected vs actual behavior
- PHP and Symfony versions

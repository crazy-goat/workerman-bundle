<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use Composer\InstalledVersions;
use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1283
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1286
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1317
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1244
 */
#[Group('e2e')]
final class ServerCommandsE2ETest extends TestCase
{
    private const CONSOLE = __DIR__ . '/Fixtures/start_failure_console.php';

    private const APP = __DIR__ . '/Fixtures/start_failure_app.php';

    private string $dir = '';

    private int $port = 0;

    /** @var array<string, string> */
    private array $env = [];

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->dir = \sys_get_temp_dir() . '/wmb1355-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
        $this->port = $this->freePort();
        $this->env = ['WMB_START_LISTEN' => 'http://127.0.0.1:' . $this->port];
    }

    protected function tearDown(): void
    {
        if ($this->dir === '') {
            return;
        }

        if (\is_file($this->dir . '/workerman.pid')) {
            unset($this->env['WMB_START_ROOT']);
            $this->env['WMB_START_BACKLOG'] = '100';
            $this->runScript(self::APP, ['stop']);
        }

        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    public function testARefusedForegroundStartLeavesNoFingerprint(): void
    {
        $blocker = \stream_socket_server('tcp://127.0.0.1:' . $this->port);
        self::assertIsResource($blocker);

        foreach (['start', 'restart'] as $action) {
            [$code, , $errors] = $this->runScript(self::CONSOLE, ['workerman:server', $action]);

            self::assertSame(1, $code, $errors);
            self::assertFileDoesNotExist($this->dir . '/workerman.pid.fingerprint');
        }

        \fclose($blocker);
    }

    public function testAStopThroughTheFrontControllerLeavesNoFingerprint(): void
    {
        $this->startDaemon();
        self::assertFileExists($this->dir . '/workerman.pid.fingerprint');

        self::assertSame(0, $this->runScript(self::APP, ['stop'])[0]);

        self::assertTrue(Wait::until(fn(): bool => !\file_exists($this->dir . '/workerman.pid.fingerprint'), 10));
    }

    public function testARefusedRestartKeepsTheFingerprintOfTheRunningServer(): void
    {
        $this->startDaemon();
        $fingerprint = \file_get_contents($this->dir . '/workerman.pid.fingerprint');
        \touch($this->dir . '/broken');

        [$code] = $this->runScript(self::CONSOLE, ['workerman:server', 'restart']);

        self::assertNotSame(0, $code);
        self::assertSame($fingerprint, \file_get_contents($this->dir . '/workerman.pid.fingerprint'));
    }

    public function testAStalePidFileWithTheProcessOfAnotherUserDoesNotBlockAStart(): void
    {
        if (\posix_geteuid() === 0) {
            self::markTestSkipped('root can signal the process 1.');
        }

        foreach (['start', 'restart'] as $action) {
            \file_put_contents($this->dir . '/workerman.pid', '1');

            [$code, $output, $errors] = $this->runScript(self::APP, [$action, '-d']);

            self::assertSame(0, $code, $output . $errors);
            self::assertTrue(Wait::until(fn(): bool => $this->request() !== null, 10), $this->log());
            self::assertSame(0, $this->runScript(self::APP, ['stop'])[0]);
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function stopCommands(): iterable
    {
        yield 'console' => [self::CONSOLE, ['workerman:server', 'stop']];
        yield 'front controller' => [self::APP, ['stop']];
    }

    /**
     * @see https://github.com/crazy-goat/workerman-bundle/issues/1368
     * @param list<string> $arguments
     */
    #[DataProvider('stopCommands')]
    public function testAMissingLogDirectoryDoesNotEndTheMaster(string $script, array $arguments): void
    {
        \mkdir($this->dir . '/logs');
        $this->env['WMB_START_LOG'] = $this->dir . '/logs/workerman.log';
        $this->startDaemonThroughTheFrontController();
        $master = (int) \file_get_contents($this->dir . '/workerman.pid');
        \rename($this->dir . '/logs', $this->dir . '/logs.old');
        \symlink($this->dir . '/nowhere/logs', $this->dir . '/logs');

        $this->reloadAndWait($master);

        [$code, $output, $errors] = $this->runScript($script, $arguments);
        self::assertSame(0, $code, $output . $errors);
        $this->assertNoServerProcess();
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function unwritableReports(): iterable
    {
        yield 'status' => [\SIGIOT, 'workerman.status'];
        yield 'connections' => [\SIGIO, 'workerman.status.connection'];
    }

    /**
     * @see https://github.com/crazy-goat/workerman-bundle/issues/1368
     */
    #[DataProvider('unwritableReports')]
    public function testAReportFileThatCannotBeWrittenDoesNotEndTheMaster(int $signal, string $report): void
    {
        $this->startDaemonThroughTheFrontController();
        $master = (int) \file_get_contents($this->dir . '/workerman.pid');
        \mkdir($this->dir . '/' . $report);

        \posix_kill($master, $signal);
        self::assertTrue(
            Wait::until(fn(): bool => \str_contains((string) \file_get_contents($this->dir . '/stdout.log'), $report), 10),
            'The master must report the failed write',
        );
        $this->reloadAndWait($master);
        [$code, $output, $errors] = $this->runScript(self::APP, ['stop']);
        self::assertSame(0, $code, $output . $errors);
        $this->assertNoServerProcess();
    }

    /**
     * @see https://github.com/crazy-goat/workerman-bundle/issues/1368
     */
    public function testAMissingLogDirectoryGivesOneWarningUntilAWriteWorksAgain(): void
    {
        \mkdir($this->dir . '/logs');
        $this->env['WMB_START_LOG'] = $this->dir . '/logs/workerman.log';
        $this->startDaemonThroughTheFrontController();
        $master = (int) \file_get_contents($this->dir . '/workerman.pid');
        $warnings = fn(): int => \substr_count((string) \file_get_contents($this->dir . '/stdout.log'), 'Cannot write to the log file');

        foreach ([1, 2] as $loss) {
            \rename($this->dir . '/logs', $this->dir . '/logs.old');
            $this->reloadAndWait($master);
            $this->reloadAndWait($master);

            self::assertSame($loss, $warnings());

            \rename($this->dir . '/logs.old', $this->dir . '/logs');
            $this->reloadAndWait($master);
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function commandsWithoutServer(): iterable
    {
        foreach (['stop', 'reload', 'status', 'connections'] as $action) {
            yield $action . ' through the console' => [self::CONSOLE, ['workerman:server', $action]];
            yield $action . ' through the front controller' => [self::APP, [$action]];
        }
    }

    /**
     * @see https://github.com/crazy-goat/workerman-bundle/issues/1369
     * @param list<string> $arguments
     */
    #[DataProvider('commandsWithoutServer')]
    public function testACommandWithoutAServerExitsWithCodeOne(string $script, array $arguments): void
    {
        foreach ([null, '999999999'] as $stalePid) {
            if ($stalePid !== null) {
                \file_put_contents($this->dir . '/workerman.pid', $stalePid);
            }

            [$code, $output, $errors] = $this->runScript($script, $arguments);

            self::assertSame(1, $code, $output . $errors);
            self::assertMatchesRegularExpression('/not run/i', $output . $errors);
        }
        \unlink($this->dir . '/workerman.pid');
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function refusedCommands(): iterable
    {
        yield 'zero downtime through the front controller' => [self::APP, ['restart', '-d', '--zero-downtime']];
        yield 'second start through the front controller' => [self::APP, ['start', '-d']];
        yield 'second start through the console' => [self::CONSOLE, ['workerman:server', 'start', '-d']];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('refusedCommands')]
    public function testARefusedCommandKeepsTheStateOfTheRunningServer(string $script, array $arguments): void
    {
        $this->startDaemon();
        $states = $this->writeStateOfTheRunningServer();

        [$code, $output, $errors] = $this->runScript($script, $arguments);

        self::assertSame(1, $code, $output . $errors);
        foreach ($states as $state) {
            self::assertFileExists($state);
        }
    }

    public function testARestartForgetsTheStateOfTheOldServer(): void
    {
        $this->startDaemon();
        $states = $this->writeStateOfTheRunningServer();

        self::assertSame(0, $this->runScript(self::APP, ['restart', '-d'])[0]);

        foreach ($states as $state) {
            self::assertFileDoesNotExist($state);
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function refusedChecks(): iterable
    {
        yield 'server option' => [['WMB_START_BACKLOG' => '0'], 'socket.backlog'];
        yield 'static root' => [['WMB_START_ROOT' => '/does/not/exist'], 'static files'];
    }

    /**
     * @param array<string, string> $env
     */
    #[DataProvider('refusedChecks')]
    public function testARefusedCheckGivesOneLineAndExitCodeOne(array $env, string $reason): void
    {
        $this->env += $env;

        foreach (['start', 'restart'] as $action) {
            [$code, $output, $errors] = $this->runScript(self::APP, [$action, '-d']);

            self::assertSame(1, $code, $output . $errors);
            self::assertStringContainsString($reason, $errors);
            self::assertCount(1, \explode("\n", \trim($errors)), $errors);
            self::assertStringNotContainsString('trace', $output);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function wrongEnvValues(): iterable
    {
        yield 'out of range, console' => ['0', self::CONSOLE];
        yield 'out of range, front controller' => ['0', self::APP];
        yield 'not a number, console' => ['abc', self::CONSOLE];
        yield 'not a number, front controller' => ['abc', self::APP];
    }

    #[DataProvider('wrongEnvValues')]
    public function testAWrongEnvValueDoesNotBlockTheCommandsOfARunningServer(string $value, string $script): void
    {
        $this->env['WMB_START_BACKLOG'] = '100';
        $this->startDaemon();
        $first = $this->request();
        $this->env['WMB_START_BACKLOG'] = $value;
        $prefix = $script === self::CONSOLE ? ['workerman:server'] : [];

        foreach (['status', 'connections', 'reload'] as $action) {
            [$code, $output, $errors] = $this->runScript($script, [...$prefix, $action]);

            self::assertSame(0, $code, $action . $output . $errors);
        }

        foreach ([['restart', '-d'], ['start', '-d']] as $arguments) {
            [$code, $output, $errors] = $this->runScript($script, [...$prefix, ...$arguments]);

            self::assertNotSame(0, $code, $output . $errors);
            self::assertMatchesRegularExpression($value === '0' && $arguments[0] === 'start' ? '/already running|backlog/i' : '/backlog/i', $output . $errors);
        }
        self::assertTrue(Wait::until(fn(): bool => !\in_array($this->request(), [null, $first], true), 10), $this->log());

        [$code, $output, $errors] = $this->runScript($script, [...$prefix, 'stop']);

        self::assertSame(0, $code, $output . $errors);
        $this->assertNoServerProcess();
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function restartCommands(): iterable
    {
        yield 'console' => [self::CONSOLE, ['workerman:server', 'restart', '-d']];
        yield 'front controller' => [self::APP, ['restart', '-d']];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('restartCommands')]
    public function testARestartWithAMissingStaticRootKeepsTheRunningServer(string $script, array $arguments): void
    {
        \mkdir($this->dir . '/public');
        $this->env['WMB_START_ROOT'] = $this->dir . '/public';
        $this->startDaemon();
        $master = \file_get_contents($this->dir . '/workerman.pid');
        \rmdir($this->dir . '/public');

        [$code, $output, $errors] = $this->runScript($script, $arguments);

        self::assertNotSame(0, $code, $output . $errors);
        self::assertStringContainsString('static files', (string) \preg_replace('/\s+/', ' ', $output . $errors));
        self::assertSame($master, \file_get_contents($this->dir . '/workerman.pid'));
        self::assertNotNull($this->request());

        [$code, $output] = $this->runScript(self::CONSOLE, ['workerman:server', 'reload']);

        self::assertSame(0, $code);
        self::assertStringContainsString('serve no static file', (string) \preg_replace('/\s+/', ' ', $output));

        \mkdir($this->dir . '/public');
        [, $output] = $this->runScript(self::CONSOLE, ['workerman:server', 'reload']);

        self::assertStringNotContainsString('serve no static file', (string) \preg_replace('/\s+/', ' ', $output));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function rootLosses(): iterable
    {
        yield 'the directory is deleted' => [false];
        yield 'the release of a symlink is deleted' => [true];
    }

    /**
     * @see https://github.com/crazy-goat/workerman-bundle/issues/1243
     */
    #[DataProvider('rootLosses')]
    public function testAWorkerStartsAndReloadsWithoutItsStaticRoot(bool $symlink): void
    {
        $root = $this->dir . '/public';
        $release = $symlink ? $this->dir . '/release1' : $root;
        \mkdir($release);
        \file_put_contents($release . '/file.txt', 'one');
        if ($symlink) {
            \symlink($release, $root);
        }
        $this->env['WMB_START_STATIC'] = $root;
        $this->env['WMB_START_LITERAL'] = '1';
        $this->writeRelease('v1');
        $this->startDaemon();
        $master = (int) \file_get_contents($this->dir . '/workerman.pid');
        self::assertSame([200, 'one'], $this->get('/file.txt'));

        \unlink($release . '/file.txt');
        \rmdir($release);
        self::assertSame([404, 404], [$this->get('/file.txt')[0], $this->get('/file.txt')[0]]);

        $worker = (int) $this->request();
        \posix_kill($worker, \SIGKILL);
        self::assertTrue(Wait::until(fn(): bool => !\in_array($this->request(), [null, (string) $worker], true), 10), $this->log());
        self::assertSame([404, 'application v1'], $this->get('/file.txt'));

        $this->writeRelease('v2');
        $this->reloadAndWait($master);
        self::assertSame([404, 'application v2'], $this->get('/file.txt'));

        $next = $symlink ? $this->dir . '/release2' : $root;
        \mkdir($next);
        \file_put_contents($next . '/file.txt', 'two');
        if ($symlink) {
            \unlink($root);
            \symlink($next, $root);
        }

        self::assertSame([200, 'two'], $this->get('/file.txt'));
        $log = $this->log() . \file_get_contents($this->dir . '/stdout.log');
        self::assertStringNotContainsString('exited with status', $log);
        self::assertSame(3, \substr_count($this->log(), 'of the static files middleware does not exist'), $this->log());
        self::assertSame(1, \substr_count($this->log(), 'of the static files middleware exists again'), $this->log());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lazyVariants(): iterable
    {
        yield 'not lazy' => [''];
        yield 'lazy interface proxy' => ['interface'];
        yield 'lazy: true' => ['native'];
    }

    /**
     * @see https://github.com/crazy-goat/workerman-bundle/issues/1243
     */
    #[DataProvider('lazyVariants')]
    public function testAWrongStaticRootFromAnEnvVarStopsTheStartAndKeepsTheRunningServer(string $lazy): void
    {
        if ($lazy === 'native' && (\PHP_VERSION_ID < 80400 || \version_compare((string) InstalledVersions::getVersion('symfony/dependency-injection'), '7.3', '<'))) {
            self::markTestSkipped('A lazy final class needs PHP 8.4 and Symfony 7.3.');
        }
        $this->env['WMB_START_LAZY'] = $lazy;
        \mkdir($this->dir . '/public');
        $this->env['WMB_START_REUSE_PORT'] = '1';
        $this->env['WMB_START_STATIC'] = '/does/not/exist';

        [$code, $output, $errors] = $this->runScript(self::CONSOLE, ['workerman:server', 'start', '-d']);

        self::assertSame(1, $code, $output . $errors);
        self::assertStringContainsString('Root directory does not exist', (string) \preg_replace('/\s+/', ' ', $output . $errors));
        $this->assertNoServerProcess();

        $this->env['WMB_START_STATIC'] = $this->dir . '/public';
        $this->startDaemon();
        $master = \file_get_contents($this->dir . '/workerman.pid');
        $this->env['WMB_START_STATIC'] = '/does/not/exist';

        $commands = [['restart', '-d']];
        if (\PHP_OS_FAMILY === 'Linux') {
            $commands[] = ['restart', '-d', '--zero-downtime'];
        }
        foreach ($commands as $command) {
            [$code, $output, $errors] = $this->runScript(self::CONSOLE, ['workerman:server', ...$command]);

            self::assertSame(1, $code, $output . $errors);
            self::assertStringContainsString('Root directory does not exist', (string) \preg_replace('/\s+/', ' ', $output . $errors));
            self::assertSame($master, \file_get_contents($this->dir . '/workerman.pid'));
            self::assertNotNull($this->request());
        }
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('restartCommands')]
    public function testARestartWithAnUnusableUnixSocketKeepsTheRunningServer(string $script, array $arguments): void
    {
        $this->env['WMB_START_LISTEN'] = 'http+unix://' . $this->dir . '/app.sock';
        [$code, $output, $errors] = $this->runScript(self::APP, ['start', '-d']);
        self::assertSame(0, $code, $output . $errors);
        $master = \file_get_contents($this->dir . '/workerman.pid');
        $this->env['WMB_START_LISTEN'] = 'http+unix://' . $this->dir . '/missing/app.sock';

        [$code, $output, $errors] = $this->runScript($script, $arguments);

        self::assertSame(1, $code, $output . $errors);
        self::assertStringContainsString('does not exist', (string) \preg_replace('/\s+/', ' ', $errors));
        self::assertSame($master, \file_get_contents($this->dir . '/workerman.pid'));
        self::assertTrue(\posix_kill((int) $master, 0));
    }

    /**
     * @return list<string>
     */
    private function writeStateOfTheRunningServer(): array
    {
        if (!\is_dir($this->dir . '/restart')) {
            \mkdir($this->dir . '/restart', 0700);
        }
        $states = [$this->dir . '/restart/sentinel.state', $this->dir . '/workerman.task.sentinel.immediate'];
        foreach ($states as $state) {
            \touch($state);
        }

        return $states;
    }

    private function startDaemon(): void
    {
        [$code, $output, $errors] = $this->runScript(self::CONSOLE, ['workerman:server', 'start', '-d']);

        self::assertSame(0, $code, $output . $errors);
        self::assertTrue(Wait::until(fn(): bool => $this->request() !== null, 10), $output . $errors);
    }

    private function startDaemonThroughTheFrontController(): void
    {
        [$code, $output, $errors] = $this->runScript(self::APP, ['start', '-d']);

        self::assertSame(0, $code, $output . $errors);
        self::assertTrue(Wait::until(fn(): bool => $this->request() !== null, 10), $output . $errors);
    }

    private function reloadAndWait(int $master): void
    {
        $previous = $this->request();
        \posix_kill($master, \SIGUSR1);

        self::assertTrue(Wait::until(fn(): bool => !\in_array($this->request(), [null, $previous], true), 10), 'The master did not reload its worker');
        self::assertTrue(\posix_kill($master, 0));
    }

    private function log(): string
    {
        return (string) @\file_get_contents($this->dir . '/workerman.log');
    }

    private function assertNoServerProcess(): void
    {
        self::assertTrue(Wait::until(function (): bool {
            $processes = [];
            \exec('ps -A -ww -o command=', $processes);

            return !\str_contains(\implode("\n", $processes), ':' . $this->port);
        }, 10), 'A worker process still runs');
        self::assertFileDoesNotExist($this->dir . '/workerman.pid');
    }

    /**
     * @return array{int, string}
     */
    private function get(string $path): array
    {
        $context = \stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
        $body = (string) \file_get_contents('http://127.0.0.1:' . $this->port . $path, false, $context);

        return [(int) \substr($http_response_header[0] ?? '', 9, 3), $body];
    }

    private function writeRelease(string $release): void
    {
        \file_put_contents($this->dir . '/release.php', "<?php function wmb_release(): string { return '{$release}'; }");
    }

    private function request(): ?string
    {
        $context = \stream_context_create(['http' => ['timeout' => 1]]);
        $body = @\file_get_contents('http://127.0.0.1:' . $this->port . '/', false, $context);

        return $body === false ? null : $body;
    }

    private function freePort(): int
    {
        $server = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($server);
        $port = (int) \substr((string) \strrchr((string) \stream_socket_get_name($server, false), ':'), 1);
        \fclose($server);

        return $port;
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function runScript(string $script, array $arguments): array
    {
        $files = [1 => $this->dir . '/command.out', 2 => $this->dir . '/command.err'];
        $process = \proc_open(
            [PHP_BINARY, $script, ...$arguments],
            [1 => ['file', $files[1], 'w'], 2 => ['file', $files[2], 'w']],
            $pipes,
            null,
            [
                ...\getenv(),
                ...$this->env,
                'WMB_START_DIR' => $this->dir,
                'APP_CACHE_DIR' => $this->dir . '/cache-' . \md5($this->env['WMB_START_LISTEN']),
            ],
        );
        self::assertIsResource($process);

        $status = ['running' => true, 'exitcode' => -1];
        $ended = Wait::until(static function () use ($process, &$status): bool {
            $status = \proc_get_status($process);

            return !$status['running'];
        }, 60);
        if (!$ended) {
            \proc_terminate($process, \SIGKILL);
        }
        \proc_close($process);

        $output = (string) \file_get_contents($files[1]);
        $errors = (string) \file_get_contents($files[2]);
        self::assertTrue($ended, $output . $errors);

        self::assertIsInt($status['exitcode']);

        return [$status['exitcode'], $output, $errors];
    }
}

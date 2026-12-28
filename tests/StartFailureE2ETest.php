<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1258
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1254
 */
#[Group('e2e')]
final class StartFailureE2ETest extends TestCase
{
    private const CONSOLE = __DIR__ . '/Fixtures/start_failure_console.php';

    private const APP = __DIR__ . '/Fixtures/start_failure_app.php';

    private string $dir = '';

    private int $port = 0;

    /** @var list<resource> */
    private array $blockers = [];

    /** @var array<string, string> */
    private array $env = [];

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->dir = \sys_get_temp_dir() . '/wmb1258-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
        $this->port = $this->freePort();
        $this->env = ['WMB_START_LISTEN' => 'http://127.0.0.1:' . $this->port];
    }

    protected function tearDown(): void
    {
        foreach ($this->blockers as $blocker) {
            \fclose($blocker);
        }
        $this->blockers = [];

        if ($this->dir === '') {
            return;
        }

        @\unlink($this->dir . '/noboot');
        if (\is_file($this->dir . '/workerman.pid')) {
            $this->runScript(self::CONSOLE, ['workerman:server', 'stop']);
        }

        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function startCommands(): iterable
    {
        yield 'console' => [self::CONSOLE, ['workerman:server', 'start']];
        yield 'console daemon' => [self::CONSOLE, ['workerman:server', 'start', '-d']];
        yield 'console daemon restart' => [self::CONSOLE, ['workerman:server', 'restart', '-d']];
        yield 'front controller' => [self::APP, ['start']];
        yield 'front controller daemon' => [self::APP, ['start', '-d']];
        yield 'front controller daemon restart' => [self::APP, ['restart', '-d']];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('startCommands')]
    public function testAPortInUseGivesAnExitCodeAndTheReason(string $script, array $arguments): void
    {
        $this->block('tcp://127.0.0.1:' . $this->port);

        [$code, , $errors] = $this->runScript($script, $arguments);

        self::assertSame(1, $code, $errors);
        self::assertStringContainsString('Workerman did not start', $errors);
        self::assertStringContainsString('Address already in use', $errors);
        self::assertStringContainsString('Address already in use', $this->log());
        $this->assertNoServerProcess();
    }

    public function testAnHttpsPortInUseIsReported(): void
    {
        TlsTestCertificates::create($this->dir, 'passphrase');
        $this->block('tcp://127.0.0.1:' . $this->port);
        $this->env['WMB_START_LISTEN'] = 'https://127.0.0.1:' . $this->port;
        $this->env['WMB_START_CERT'] = $this->dir . '/server.pem';
        $this->env['WMB_START_KEY'] = $this->dir . '/server.key';

        [$code, , $errors] = $this->runScript(self::CONSOLE, ['workerman:server', 'start', '-d']);

        self::assertSame(1, $code, $errors);
        self::assertStringContainsString('Address already in use', $errors);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unusableSockets(): iterable
    {
        yield 'another server listens' => ['/used.sock', 'Another server listens'];
        yield 'missing directory' => ['/missing/app.sock', 'does not exist'];
    }

    #[DataProvider('unusableSockets')]
    public function testAnUnusableUnixSocketIsReported(string $path, string $reason): void
    {
        $this->block('unix://' . $this->dir . '/used.sock');
        $this->env['WMB_START_LISTEN'] = 'http+unix://' . $this->dir . $path;

        foreach ([['start'], ['start', '-d'], ['restart', '-d']] as $arguments) {
            [$code, , $errors] = $this->runScript(self::CONSOLE, ['workerman:server', ...$arguments]);

            self::assertSame(1, $code, $errors);
            self::assertStringContainsString($reason, $errors);
        }
    }

    public function testARestartThatCannotStartTheNewServerDoesNotReportSuccess(): void
    {
        $this->startDaemon();
        $busy = $this->freePort();
        $this->block('tcp://127.0.0.1:' . $busy);
        $this->env['WMB_START_LISTEN'] = 'http://127.0.0.1:' . $busy;

        [$code, $output, $errors] = $this->runScript(self::CONSOLE, ['workerman:server', 'restart', '-d']);

        self::assertSame(1, $code, $errors);
        self::assertStringNotContainsString('Workerman restarted.', $output);
        self::assertStringContainsString('Address already in use', $errors);
    }

    public function testAFailureAfterTheDaemonForkReachesTheCommand(): void
    {
        foreach (['throw' => 'listen failed after the fork', 'exit' => 'ended before it was ready'] as $mode => $reason) {
            $this->env['WMB_START_AFTER_FORK'] = $mode;

            [$code, , $errors] = $this->runScript(self::APP, ['start', '-d']);

            self::assertSame(1, $code, $errors);
            self::assertStringContainsString($reason, $errors);
            self::assertStringNotContainsString('ended before it was ready', $mode === 'throw' ? $errors : '');
        }
    }

    public function testANormalStartAndStopGiveZeroAndASecondStartDoesNot(): void
    {
        [$code, , $errors] = $this->runScript(self::APP, ['start', '-d']);
        self::assertSame(0, $code, $errors);
        self::assertNotNull($this->request());

        [$code, $output] = $this->runScript(self::APP, ['start', '-d']);
        self::assertSame(1, $code, $output);
        self::assertStringContainsString('already running', $output);

        self::assertSame(0, $this->runScript(self::APP, ['restart', '-d'])[0]);
        self::assertNotNull($this->request());
        self::assertSame(0, $this->runScript(self::APP, ['stop'])[0]);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function middlewareStartCommands(): iterable
    {
        yield 'console' => [self::CONSOLE, ['workerman:server', 'start', '-d']];
        yield 'front controller' => [self::APP, ['start', '-d']];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('middlewareStartCommands')]
    public function testAMiddlewareThatCannotBeCreatedStopsTheStart(string $script, array $arguments): void
    {
        \touch($this->dir . '/broken');

        foreach (['cold cache', 'fresh cache'] as $case) {
            [$code, $output, $errors] = $this->runScript($script, $arguments);
            $all = (string) \preg_replace('/\s+/', ' ', $output . $errors);

            self::assertNotSame(0, $code, $case);
            self::assertStringContainsString('StartFailureMiddleware" of the server "main" cannot be created', (string) \preg_replace('/\s+/', ' ', $errors), $case);
            self::assertStringNotContainsString('cannot be created', $script === self::CONSOLE ? $output : '', $case);
            self::assertStringContainsString('redis://***@cache:6379', $all, $case);
            self::assertStringNotContainsString('topsecret', $all . $this->log(), $case);
            self::assertStringNotContainsString('started', $this->log(), $case);
            $this->assertNoServerProcess();
        }
    }

    public function testAMiddlewareThatCannotBeCreatedKeepsTheRunningServer(): void
    {
        $this->startDaemon();
        $master = \file_get_contents($this->dir . '/workerman.pid');
        \touch($this->dir . '/broken');

        foreach ([[self::CONSOLE, ['workerman:server', 'restart', '-d']], [self::APP, ['restart', '-d']]] as [$script, $arguments]) {
            [$code, $output, $errors] = $this->runScript($script, $arguments);

            self::assertNotSame(0, $code, $output . $errors);
            self::assertSame($master, \file_get_contents($this->dir . '/workerman.pid'));
            self::assertNotNull($this->request());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function debugModes(): iterable
    {
        yield 'debug off' => [''];
        yield 'debug on' => ['1'];
    }

    #[DataProvider('debugModes')]
    public function testOneStartAndOneRestartCheckTheMiddlewaresOnce(string $debug): void
    {
        $this->env['WMB_START_DEBUG'] = $debug;

        foreach ([[self::CONSOLE, ['workerman:server', 'start', '-d']], [self::CONSOLE, ['workerman:server', 'restart', '-d']], [self::APP, ['restart', '-d']]] as [$script, $arguments]) {
            @\unlink($this->dir . '/created');

            [$code, $output, $errors] = $this->runScript($script, $arguments);

            self::assertSame(0, $code, $output . $errors);
            self::assertTrue(Wait::until(fn(): bool => $this->request() !== null, 10), $output . $errors);
            self::assertSame(2, \strlen((string) \file_get_contents($this->dir . '/created')), 'one check and one worker: ' . \implode(' ', $arguments));
        }
    }

    public function testInDebugModeAMiddlewareThatCannotBeCreatedStopsTheStart(): void
    {
        $this->env['WMB_START_DEBUG'] = '1';
        \touch($this->dir . '/broken');

        [$code, $output, $errors] = $this->runScript(self::CONSOLE, ['workerman:server', 'start', '-d']);
        $all = (string) \preg_replace('/\s+/', ' ', $output . $errors);

        self::assertNotSame(0, $code, $all);
        self::assertStringContainsString('cannot be created', $all);
        self::assertStringNotContainsString('topsecret', $all . $this->log());
        $this->assertNoServerProcess();
    }

    public function testACheckThatDoesNotEndStopsTheStart(): void
    {
        $this->env['WORKERMAN_CACHE_WARMUP_TIMEOUT'] = '30';
        [$code, , $errors] = $this->runScript(self::APP, ['start', '-d']);
        self::assertSame(0, $code, $errors);
        self::assertSame(0, $this->runScript(self::APP, ['stop'])[0]);

        \touch($this->dir . '/slow');
        $this->env['WORKERMAN_CACHE_WARMUP_TIMEOUT'] = '2';
        [$code, $output, $errors] = $this->runScript(self::CONSOLE, ['workerman:server', 'start', '-d']);

        self::assertSame(1, $code, $output . $errors);
        self::assertStringContainsString('did not end within 2', (string) \preg_replace('/\s+/', ' ', $errors));
        $this->assertNoServerProcess();
    }

    public function testZeroDowntimeThroughTheFrontControllerChangesNothingWhenItCannotWork(): void
    {
        [$code, , $errors] = $this->runScript(self::APP, ['restart', '-d', '--zero-downtime']);
        self::assertSame(1, $code, $errors);
        self::assertStringContainsString('needs a running server', $errors);
        $this->assertNoServerProcess();

        $this->startDaemon();
        $first = $this->request();

        [$code, , $errors] = $this->runScript(self::APP, ['restart', '--zero-downtime']);

        self::assertSame(1, $code, $errors);
        self::assertStringContainsString('needs "-d"', $errors);
        self::assertSame($first, $this->request());

        [$code, , $errors] = $this->runScript(self::APP, ['restart', '-d', '--zero-downtime']);

        self::assertSame(1, $code, $errors);
        self::assertStringContainsString('bin/console workerman:server restart -d --zero-downtime', $errors);
        self::assertSame($first, $this->request());
    }

    public function testWorkersWithoutARestartStateStillWait(): void
    {
        if (\posix_geteuid() === 0) {
            self::markTestSkipped('root can write into every directory.');
        }

        $this->startDaemon();
        $first = $this->request();
        \touch($this->dir . '/broken');
        \chmod($this->dir . '/restart', 0500);

        try {
            $this->runScript(self::CONSOLE, ['workerman:server', 'reload']);

            self::assertTrue(Wait::until(fn(): bool => \substr_count($this->log(), 'cannot start') >= 2, 30), $this->log());
            $times = $this->failureTimes();
            self::assertGreaterThanOrEqual(5, $times[1] - $times[0]);
            self::assertStringContainsString('the wait is fixed at 5 seconds', $this->log());
            self::assertStringNotContainsString('topsecret', $this->log());
        } finally {
            \chmod($this->dir . '/restart', 0700);
        }

        \unlink($this->dir . '/broken');
        self::assertTrue(Wait::until(fn(): bool => !\in_array($this->request(), [null, $first], true), 30), $this->log());
    }

    public function testWorkersThatCannotStartWaitLongerAndRecover(): void
    {
        $this->startDaemon();
        $first = $this->request();
        \touch($this->dir . '/broken');

        $this->runScript(self::CONSOLE, ['workerman:server', 'reload']);

        self::assertTrue(Wait::until(fn(): bool => \substr_count($this->log(), 'cannot start') >= 3, 20), $this->log());
        $times = $this->failureTimes();
        self::assertGreaterThanOrEqual(2, $times[2] - $times[1], 'The wait must grow');
        self::assertStringContainsString('StartFailureMiddleware.php:', $this->log());
        self::assertStringNotContainsString('topsecret', $this->log());

        \unlink($this->dir . '/broken');
        self::assertTrue(Wait::until(fn(): bool => !\in_array($this->request(), [null, $first], true), 30), $this->log());
    }

    public function testAReloadEndsTheWaitOfAWorkerThatCannotStart(): void
    {
        $this->startDaemon();
        $first = $this->request();
        \touch($this->dir . '/broken');
        $this->runScript(self::CONSOLE, ['workerman:server', 'reload']);
        self::assertTrue(Wait::until(fn(): bool => \substr_count($this->log(), 'cannot start') >= 4, 30), $this->log());
        \unlink($this->dir . '/broken');

        $this->runScript(self::CONSOLE, ['workerman:server', 'reload']);

        self::assertTrue(Wait::until(fn(): bool => !\in_array($this->request(), [null, $first], true), 6), $this->log());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function restartDelays(): iterable
    {
        yield 'no restart delay' => ['0'];
        yield 'restart delay' => ['1'];
    }

    #[DataProvider('restartDelays')]
    public function testBackgroundWorkersThatCannotBootWaitLongerAndRecover(string $delay): void
    {
        $this->env['WMB_START_BACKGROUND'] = '1';
        $this->env['WMB_START_RESTART_DELAY'] = $delay;
        $this->startFrontController();
        \touch($this->dir . '/noboot');

        $this->reloadMaster();

        foreach (['Worker "scheduler"', 'Process "watched"'] as $worker) {
            self::assertTrue(Wait::until(fn(): bool => \count($this->failureTimes($worker)) >= 4, 30), $this->log());
            $times = $this->failureTimes($worker);
            self::assertGreaterThanOrEqual(3, $times[3] - $times[2], 'The wait must grow');
        }
        self::assertStringNotContainsString('topsecret', $this->log());

        \unlink($this->dir . '/noboot');
        $runs = $this->bytes('runs');
        $ticks = $this->bytes('ticks');
        self::assertTrue(Wait::until(fn(): bool => $this->bytes('runs') > $runs && $this->bytes('ticks') > $ticks, 40), $this->log());
    }

    public function testBackgroundWorkersEndTheirWaitAtAReloadAndAtAStop(): void
    {
        $this->env['WMB_START_BACKGROUND'] = '1';
        $this->startFrontController();
        \touch($this->dir . '/noboot');
        $this->reloadMaster();
        self::assertTrue(Wait::until(fn(): bool => \count($this->failureTimes('Process "watched"')) >= 4, 30), $this->log());
        \unlink($this->dir . '/noboot');
        $runs = $this->bytes('runs');
        $ticks = $this->bytes('ticks');

        $this->reloadMaster();

        self::assertTrue(Wait::until(fn(): bool => $this->bytes('runs') > $runs && $this->bytes('ticks') > $ticks, 5), $this->log());

        \touch($this->dir . '/noboot');
        $failures = \count($this->failureTimes('Worker "scheduler"'));
        $this->reloadMaster();
        self::assertTrue(Wait::until(fn(): bool => \count($this->failureTimes('Worker "scheduler"')) >= $failures + 4, 30), $this->log());
        $started = \microtime(true);

        self::assertSame(0, $this->runScript(self::APP, ['stop'])[0]);

        self::assertLessThan(6.0, \microtime(true) - $started);
        $this->assertNoServerProcess();
    }

    public function testAProcessThatEndsByItselfStillStartsAgainAtOnce(): void
    {
        $this->env['WMB_START_BACKGROUND'] = '1';
        \touch($this->dir . '/crash');

        $this->startFrontController();

        self::assertTrue(Wait::until(fn(): bool => $this->bytes('runs') >= 6, 12), $this->log());
        self::assertStringNotContainsString('cannot start', $this->log());
    }

    private function startFrontController(): void
    {
        [$code, $output, $errors] = $this->runScript(self::APP, ['start', '-d']);

        self::assertSame(0, $code, $output . $errors);
        self::assertTrue(Wait::until(fn(): bool => $this->bytes('runs') > 0, 10), $this->log());
    }

    private function reloadMaster(): void
    {
        self::assertTrue(\posix_kill((int) \file_get_contents($this->dir . '/workerman.pid'), \SIGUSR1));
    }

    private function bytes(string $file): int
    {
        \clearstatcache();

        return (int) @\filesize($this->dir . '/' . $file);
    }

    /**
     * @return list<int>
     */
    private function failureTimes(string $worker = 'HTTP server "main"'): array
    {
        \preg_match_all('/^(\S+ \S+) pid:\d+ \[ERROR\] ' . $worker . ' cannot start/m', $this->log(), $matches);

        return \array_map(static fn(string $time): int => (int) \strtotime($time), $matches[1]);
    }

    private function startDaemon(): void
    {
        [$code, $output, $errors] = $this->runScript(self::CONSOLE, ['workerman:server', 'start', '-d']);

        self::assertSame(0, $code, $output . $errors);
        self::assertTrue(Wait::until(fn(): bool => $this->request() !== null, 10), $output . $errors);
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

    private function block(string $address): void
    {
        $server = \stream_socket_server($address);
        self::assertIsResource($server);
        $this->blockers[] = $server;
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

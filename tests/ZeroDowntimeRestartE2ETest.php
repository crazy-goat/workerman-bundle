<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\MasterFingerprint;
use CrazyGoat\WorkermanBundle\Runtime;
use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Test\Fixtures\ZeroDowntimeTask;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/997
 */
#[Group('e2e')]
final class ZeroDowntimeRestartE2ETest extends TestCase
{
    private const LOAD = __DIR__ . '/Fixtures/zero_downtime_load.php';

    private const RESTART = ['restart', '-d', '--zero-downtime'];

    private string $dir = '';

    private string $runDir = '';

    private string $console = __DIR__ . '/Fixtures/zero_downtime_console.php';

    private int $port = 0;

    private int $exitCode = 0;

    /** @var list<resource> */
    private array $loads = [];

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->dir = (\getenv('WMB_TEST_TMP') ?: \sys_get_temp_dir()) . '/wmb997-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
        $this->runDir = $this->dir;
        $socket = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($socket);
        $name = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);
        $this->port = (int) \substr($name, (int) \strrpos($name, ':') + 1);
    }

    protected function tearDown(): void
    {
        if ($this->dir === '') {
            return;
        }

        \touch($this->dir . '/stop-load');
        foreach ($this->loads as $load) {
            Wait::until(static fn(): bool => !\proc_get_status($load)['running'], 20);
        }
        if (\is_file($this->runDir . '/workerman.pid')) {
            $this->console('1', ['stop']);
        }
        if (PHP_OS_FAMILY === 'Linux') {
            foreach ($this->processes() as $pid) {
                \posix_kill($pid, \SIGKILL);
            }
        }
        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    public function testRefusesWithoutDaemonModeAndWithAnotherAction(): void
    {
        self::assertStringContainsString('works only with restart', $this->console('1', ['stop', '--zero-downtime']));
        self::assertSame(1, $this->exitCode);

        $expected = PHP_OS_FAMILY === 'Linux' ? 'needs "-d"' : 'works on Linux only';
        self::assertStringContainsString($expected, $this->console('1', ['restart', '--zero-downtime']));
        self::assertSame(1, $this->exitCode);
    }

    public function testNoRequestFailsAndTheNewReleaseTakesOver(): void
    {
        $this->requireLinux();
        $this->startServer();
        $first = $this->masterPid();
        $this->waitForLog('task.log');
        $this->waitForLog('process.log');

        $this->startLoad('new');
        $this->startLoad('keepalive');
        \usleep(500_000);

        foreach ([1 => '2', 2 => '3'] as $switch => $release) {
            $previous = $this->masterPid();
            foreach (['slow-running', 'slow-release', 'slow-master'] as $marker) {
                @\unlink($this->dir . '/' . $marker);
            }
            $running = \stream_socket_client('tcp://127.0.0.1:' . $this->port);
            self::assertIsResource($running);
            \fwrite($running, "GET /slow HTTP/1.1\r\nHost: localhost\r\n\r\n");
            self::assertTrue(Wait::until(function (): bool {
                \clearstatcache();

                return \is_file($this->dir . '/slow-running');
            }, 20), 'The slow request must run before the restart');
            $restart = $this->startRestart($release);
            self::assertTrue(Wait::until(fn(): bool => \substr_count((string) \file_get_contents($this->dir . '/workerman.log'), 'hands over to the new master') === $switch, 20), 'The old master must start to drain');
            \touch($this->dir . '/slow-release');
            $answer = (string) \stream_get_contents($running);
            $status = ['running' => true, 'exitcode' => -1];
            self::assertTrue(Wait::until(static function () use ($restart, &$status): bool {
                $status = \proc_get_status($restart);

                return !$status['running'];
            }, 30));
            \array_pop($this->loads);
            $output = (string) \file_get_contents($this->dir . '/restart.log');
            self::assertSame(0, $status['exitcode'], $output);
            self::assertStringContainsString('Workerman restarted', $output);
            self::assertStringEndsWith((string) ((int) $release - 1), $answer, 'A running request ends. ' . $output . \file_get_contents($this->dir . '/workerman.log'));
            self::assertSame((string) $previous, \file_get_contents($this->dir . '/slow-master'), 'The old master must live when the answer is made');
            self::assertNotSame($previous, $this->masterPid());
            self::assertFalse($this->isAlive($previous), 'The old master must be gone');
            self::assertSame($release, $this->body());
        }

        foreach ($this->stopLoads() as $result) {
            self::assertGreaterThan(100, $result['total']);
            if ($this->migratesAcceptQueue()) {
                self::assertSame(0, $result['failed'], (string) \json_encode($result['errors']));
            } else {
                self::assertLessThanOrEqual(\max(2, \intdiv($result['total'], 5000)), $result['failed'], (string) \json_encode($result['errors']));
            }
        }

        self::assertFalse($this->isAlive($first));
        self::assertSame(2, \substr_count((string) \file_get_contents($this->dir . '/workerman.log'), 'has been stopped'), 'Both old masters end by themselves');
        $status = '';
        self::assertTrue(Wait::until(function () use (&$status): bool {
            $status = $this->console('3', ['status']);

            return \preg_match_all('/^\d+\s.*\[Server\]/m', $status) === 2;
        }, 10), $status);
        $this->assertNoOverlap('task.log');
        $this->assertNoOverlap('process.log');

        $this->console('3', ['reload']);
        self::assertTrue(Wait::until(fn(): bool => $this->body() === '3', 10), 'The new release answers after a reload');
        $this->console('3', ['stop']);
        self::assertSame(0, $this->exitCode);
        self::assertFalse(Wait::until(fn(): bool => $this->body() !== null, 1));
    }

    public function testRestartWorksWithTheRuntimeOfTheBundleInTheEnvironment(): void
    {
        $this->requireLinux();
        $this->console = __DIR__ . '/Fixtures/zero_downtime_runtime_console.php';
        $env = ['APP_RUNTIME' => Runtime::class];
        $this->startServer($env);
        $first = $this->masterPid();

        $output = $this->console('2', self::RESTART, $env);

        self::assertSame(0, $this->exitCode, $output);
        self::assertNotSame($first, $this->masterPid());
        self::assertTrue(Wait::until(fn(): bool => $this->body() === '2', 10), $output);
        $this->console('2', ['stop'], $env);
        self::assertSame(0, $this->exitCode);
    }

    public function testAReleaseThatDoesNotGetReadyLeavesTheOldServer(): void
    {
        $this->requireLinux();
        $this->startServer();
        $master = $this->masterPid();
        $processes = $this->countProcesses();
        $this->startLoad('new');

        foreach (['fail' => 'this release cannot boot', 'hang' => 'was not ready after 3 seconds'] as $boot => $message) {
            $output = $this->console('2', [...self::RESTART, '--ready-timeout=3'], ['WMB_ZDT_BOOT' => $boot]);

            self::assertSame(1, $this->exitCode, $output);
            self::assertStringContainsString($message, (string) \preg_replace('/\s+/', ' ', $output));
            self::assertSame($master, $this->masterPid());
            self::assertSame('1', $this->body());
            self::assertTrue(Wait::until(fn(): bool => $this->countProcesses() === $processes, 10), 'Nothing of the new server may stay');
        }

        foreach ($this->stopLoads() as $result) {
            self::assertSame(0, $result['failed'], (string) \json_encode($result['errors']));
        }
    }

    public function testTheOldMasterKillsAStuckRequestDuringTheDrain(): void
    {
        $this->requireLinux();
        $limit = ['WMB_ZDT_HARD_LIMIT' => '1'];
        $this->startServer($limit);
        $previous = $this->masterPid();
        $stuck = \stream_socket_client('tcp://127.0.0.1:' . $this->port);
        self::assertIsResource($stuck);
        \fwrite($stuck, "GET /stuck HTTP/1.1\r\nHost: localhost\r\n\r\n");
        self::assertTrue(Wait::until(function (): bool {
            \clearstatcache();

            return \is_file($this->dir . '/stuck-running');
        }, 20));

        $output = $this->console('2', self::RESTART, $limit);

        self::assertSame(0, $this->exitCode, $output);
        self::assertSame('', (string) \stream_get_contents($stuck));
        self::assertStringContainsString('hard_execution_time of 1 s exceeded by GET /stuck;', (string) \file_get_contents($this->dir . '/workerman.log'));
        self::assertTrue(Wait::until(fn(): bool => !$this->isAlive($previous), 10));
        self::assertSame('2', $this->body());
    }

    public function testARestartWithMetricsAndTheHardLimit(): void
    {
        $this->requireLinux();
        $socket = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($socket);
        $name = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);
        $port = \substr($name, (int) \strrpos($name, ':') + 1);
        $env = ['WMB_ZDT_METRICS' => $port, 'WMB_ZDT_HARD_LIMIT' => '1'];
        $this->startServer($env);
        $previous = $this->masterPid();
        $stuck = $this->sendStuck();

        $output = $this->console('2', self::RESTART, $env);

        self::assertSame(0, $this->exitCode, $output);
        self::assertSame('', (string) \stream_get_contents($stuck));
        self::assertTrue(Wait::until(fn(): bool => !$this->isAlive($previous), 10));
        self::assertSame('2', $this->body());
        self::assertSame('', (string) \stream_get_contents($this->sendStuck()), 'The new master has the limit too');
        self::assertSame(2, \substr_count((string) \file_get_contents($this->dir . '/workerman.log'), 'hard_execution_time of 1 s exceeded by GET /stuck;'));
        $context = \stream_context_create(['http' => ['timeout' => 5]]);
        self::assertTrue(Wait::until(static fn(): bool => \preg_match(
            '/^workerman_worker_restarts_total\{[^}]+\} 1$/m',
            (string) @\file_get_contents("http://127.0.0.1:{$port}/metrics", false, $context),
        ) === 1, 10), 'The new server serves the metrics');
    }

    /**
     * @return resource
     */
    private function sendStuck()
    {
        @\unlink($this->dir . '/stuck-running');
        $stuck = \stream_socket_client('tcp://127.0.0.1:' . $this->port);
        self::assertIsResource($stuck);
        \stream_set_timeout($stuck, 15);
        \fwrite($stuck, "GET /stuck HTTP/1.1\r\nHost: localhost\r\n\r\n");
        self::assertTrue(Wait::until(function (): bool {
            \clearstatcache();

            return \is_file($this->dir . '/stuck-running');
        }, 20));

        return $stuck;
    }

    public function testAStraySignalDoesNothing(): void
    {
        $this->requireLinux();
        $this->startServer();
        $master = $this->masterPid();
        $processes = $this->countProcesses();

        \posix_kill($master, \SIGURG);
        \posix_kill(-(int) \posix_getpgid($master), \SIGURG);
        \usleep(1_500_000);

        self::assertSame($master, $this->masterPid());
        self::assertTrue(Wait::until(fn(): bool => $this->countProcesses() === $processes, 10), 'The number of processes must not change');
        self::assertSame('1', $this->body());
        self::assertStringNotContainsString('hands over', (string) \file_get_contents($this->dir . '/workerman.log'));
        self::assertSame(0600, \fileperms($this->dir . '/workerman.pid.handover') & 0777);

        $foreign = \proc_open([\PHP_BINARY, '-r', 'sleep(60);'], [], $pipes);
        self::assertIsResource($foreign);
        \file_put_contents($this->dir . '/workerman.pid', (string) \proc_get_status($foreign)['pid']);
        \posix_kill($master, \SIGURG);
        \usleep(1_500_000);
        \file_put_contents($this->dir . '/workerman.pid', (string) $master);
        \proc_terminate($foreign, \SIGKILL);
        \proc_close($foreign);

        self::assertSame('1', $this->body());
        self::assertStringNotContainsString('hands over', (string) \file_get_contents($this->dir . '/workerman.log'));
    }

    public function testAForeignProcessInTheRuntimeFilesGetsNoSignal(): void
    {
        $this->requireLinux();
        $this->startServer();
        $master = $this->masterPid();
        $files = [];
        foreach (['workerman.pid', 'workerman.pid.fingerprint', 'workerman.pid.handover'] as $name) {
            $files[$name] = (string) \file_get_contents($this->dir . '/' . $name);
        }

        $foreign = \proc_open([\PHP_BINARY, '-r', 'sleep(120);'], [], $pipes);
        self::assertIsResource($foreign);
        $pid = \proc_get_status($foreign)['pid'];
        $startTime = MasterFingerprint::readStartTimeForPid($pid);
        $state = \json_decode($files['workerman.pid.handover'], true);
        self::assertIsArray($state);
        \file_put_contents($this->dir . '/workerman.pid', (string) $pid);
        \file_put_contents($this->dir . '/workerman.pid.fingerprint', (new MasterFingerprint($pid, $startTime, \posix_getuid()))->toString());
        \file_put_contents($this->dir . '/workerman.pid.handover', (string) \json_encode(['pid' => $pid, 'startTime' => $startTime] + $state));

        try {
            $this->assertRefused('is not a WorkerMan master', '2');
            self::assertTrue(\proc_get_status($foreign)['running']);
        } finally {
            \proc_terminate($foreign, \SIGKILL);
            \proc_close($foreign);
            if ($this->masterPid() === $pid) {
                foreach ($files as $name => $content) {
                    \file_put_contents($this->dir . '/' . $name, $content);
                }
            }
        }

        self::assertSame($master, $this->masterPid());
        self::assertSame('1', $this->body());
    }

    public function testRootRunsScheduledTasksWithAUserAndARootOnlyPidDirectory(): void
    {
        $this->requireRoot();
        \chmod($this->dir, 0755);
        $this->runDir = $this->dir . '/run';
        \mkdir($this->runDir, 0700);
        foreach (['process.log', 'task.log', 'workerman.log'] as $log) {
            \touch($this->dir . '/' . $log);
            \chown($this->dir . '/' . $log, 'nobody');
        }
        $this->copyProjectWhereTheUserCanReadIt();
        $previous = $this->runDir . '/workerman.task.' . \hash('xxh64', ZeroDowntimeTask::class . '::__invoke') . '.pid';
        $held = \fopen($previous, 'c');
        self::assertIsResource($held);
        \chmod($previous, 0644);
        self::assertTrue(\flock($held, LOCK_EX));
        $env = ['WMB_ZDT_USER' => 'nobody'];
        $mask = \umask(0022);
        $this->warmUp('1', $env);
        $this->startServer($env);
        \umask($mask);
        \usleep(2_500_000);
        self::assertSame('', \file_get_contents($this->dir . '/task.log'), 'The run under the previous path still goes on');

        \flock($held, LOCK_UN);
        \fclose($held);

        self::assertTrue(Wait::until(fn(): bool => (string) \file_get_contents($this->dir . '/task.log') !== '', 15), 'A task must run');
        \clearstatcache();
        self::assertSame(\posix_getpwnam('nobody')['uid'] ?? null, \fileowner($this->runDir . '/workerman.scheduler'));
        self::assertStringNotContainsString('cannot open PID file', (string) \file_get_contents($this->dir . '/workerman.log'));
        $this->console('1', ['stop'], $env);
        self::assertSame(0, $this->exitCode);
    }

    public function testRootSwitchesToTheNewReleaseWithAUserAndARootOnlyPidDirectory(): void
    {
        $this->requireRoot();
        \chmod($this->dir, 0755);
        $this->runDir = $this->dir . '/run';
        \mkdir($this->runDir);
        \chmod($this->runDir, 0755);
        foreach (['process.log', 'task.log', 'workerman.log'] as $log) {
            \touch($this->dir . '/' . $log);
            \chown($this->dir . '/' . $log, 'nobody');
        }
        $this->copyProjectWhereTheUserCanReadIt();
        $env = ['WMB_ZDT_USER' => 'nobody'];
        $mask = \umask(0022);
        $this->warmUp('1', $env);
        $this->warmUp('2', $env);
        $this->startServer($env);
        $master = $this->masterPid();
        $this->waitForLog('process.log');
        self::assertTrue(Wait::until(fn(): bool => (string) \file_get_contents($this->dir . '/task.log') !== '', 15), 'A task must run');

        $started = \microtime(true);
        $restart = $this->startRestart('2', [...$env, 'WMB_ZDT_BOOT' => 'slow'], '--ready-timeout=30');
        $this->waitForSwitch($master);
        $switched = \microtime(true);
        self::assertTrue($this->isAlive($master), 'Both masters live at the switch');
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($restart)['running'], 30));
        $output = (string) \file_get_contents($this->dir . '/restart.log');
        self::assertTrue(Wait::until(fn(): bool => \substr_count((string) \file_get_contents($this->dir . '/task.log'), "\n2 ") >= 2, 15));
        \umask($mask);

        self::assertStringContainsString('Workerman restarted', $output);
        $this->assertOneRunForEachInterval($started, $switched);
        self::assertNotSame($master, $this->masterPid());
        self::assertFalse($this->isAlive($master));
        self::assertSame('2', $this->body());
        $this->assertNoOverlap('process.log', 2);
        $this->assertNoOverlap('task.log', 2);
        self::assertSame(0600, \fileperms($this->runDir . '/workerman.pid.handover.lock') & 0777);
        $this->console('2', ['stop'], $env);
        self::assertSame(0, $this->exitCode);
    }

    public function testRootRefusesZeroDowntimeWhenAnotherUserCanChangeThePidDirectory(): void
    {
        $env = $this->startInADirectoryOfAnotherUser();
        $master = $this->masterPid();
        self::assertFileDoesNotExist($this->runDir . '/workerman.pid.handover');

        $this->assertRefused('another user can change the directory', '2', $env);
        self::assertFileDoesNotExist($this->runDir . '/workerman.pid.handover.lock');

        $foreign = \proc_open([\PHP_BINARY, '-r', 'sleep(120);'], [], $pipes);
        self::assertIsResource($foreign);
        $pid = \proc_get_status($foreign)['pid'];
        \file_put_contents($this->runDir . '/workerman.pid', (string) $pid);
        \file_put_contents($this->runDir . '/workerman.pid.handover', $this->forgedState($pid, $this->port));
        \posix_kill($master, \SIGURG);
        \usleep(1_500_000);
        \file_put_contents($this->runDir . '/workerman.pid', (string) $master);
        \proc_terminate($foreign, \SIGKILL);
        \proc_close($foreign);

        self::assertSame('1', $this->body());
        self::assertStringNotContainsString('hands over', (string) \file_get_contents($this->dir . '/workerman.log'));
    }

    public function testRootIsNotBlockedByAPipeAtTheLockPathOfAnotherUser(): void
    {
        $env = $this->startInADirectoryOfAnotherUser();
        $lock = $this->runDir . '/workerman.pid.handover.lock';
        \posix_mkfifo($lock, 0666);
        \chown($lock, 'nobody');

        foreach (['reload', 'stop'] as $command) {
            $output = $this->console('1', [$command], $env);
            self::assertSame(0, $this->exitCode, $output);
        }
    }

    public function testRootIsNotRefusedByAHeldLockOfAnotherUser(): void
    {
        $env = $this->startInADirectoryOfAnotherUser();
        $lock = \fopen($this->runDir . '/workerman.pid.handover.lock', 'c');
        self::assertIsResource($lock);
        self::assertTrue(\flock($lock, LOCK_EX));

        $output = $this->console('1', ['stop'], $env);

        \fclose($lock);
        self::assertSame(0, $this->exitCode, $output);
    }

    public function testRootDoesNotSignalAnotherMasterNamedByForgedFiles(): void
    {
        $env = $this->startInADirectoryOfAnotherUser();
        $master = $this->masterPid();
        \mkdir($this->dir . '/other', 0755);
        $socket = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($socket);
        $name = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);
        $other = [
            'WMB_ZDT_DIR' => $this->dir . '/other',
            'WMB_ZDT_RUN_DIR' => $this->dir . '/other',
            'WMB_ZDT_PORT' => \substr($name, (int) \strrpos($name, ':') + 1),
            'WMB_ZDT_TASKS' => '0',
            'APP_CACHE_DIR' => $this->dir . '/other/release-1/cache',
        ];
        $output = $this->console('1', ['start', '-d'], $other);
        self::assertTrue(Wait::until(fn(): bool => \is_file($this->dir . '/other/workerman.pid.handover'), 15), $output);
        $victim = (int) \file_get_contents($this->dir . '/other/workerman.pid');
        \file_put_contents($this->runDir . '/workerman.pid', (string) $victim);
        \file_put_contents($this->runDir . '/workerman.pid.fingerprint', (new MasterFingerprint($victim, MasterFingerprint::readStartTimeForPid($victim), 0))->toString());
        \file_put_contents($this->runDir . '/workerman.pid.handover', $this->forgedState($victim, $this->port));

        $output = $this->console('2', self::RESTART, $env);
        $exitCode = $this->exitCode;
        $died = Wait::until(fn(): bool => !$this->isAlive($victim), 12);
        \file_put_contents($this->runDir . '/workerman.pid', (string) $master);
        \unlink($this->runDir . '/workerman.pid.fingerprint');
        $this->console('1', ['stop'], $other);

        self::assertFalse($died, 'The other master must stay alive');
        self::assertSame(1, $exitCode, $output);
    }

    public function testAnInterruptedCommandStopsTheNewServer(): void
    {
        $this->requireLinux();
        $this->startServer();
        $master = $this->masterPid();
        $processes = $this->countProcesses();

        foreach ([\SIGINT, \SIGTERM] as $signal) {
            $restart = $this->startRestart('2', ['WMB_ZDT_BOOT' => 'hang']);
            \usleep(500_000);
            \proc_terminate($restart, $signal);
            $status = ['running' => true, 'exitcode' => -1];
            self::assertTrue(Wait::until(static function () use ($restart, &$status): bool {
                $status = \proc_get_status($restart);

                return !$status['running'];
            }, 20));

            $output = (string) \preg_replace('/\s+/', ' ', (string) \file_get_contents($this->dir . '/restart.log'));
            self::assertSame(1, $status['exitcode'], $output);
            self::assertStringContainsString('The restart was interrupted. The old server keeps running.', $output);
            self::assertSame($master, $this->masterPid());
            self::assertSame('1', $this->body());
            self::assertTrue(Wait::until(fn(): bool => $this->countProcesses() === $processes, 10), 'Nothing of the new server may stay');
        }
    }

    public function testCommandsAreRefusedAndOtherAddressesToo(): void
    {
        $this->requireLinux();
        $this->startServer();
        $master = $this->masterPid();

        $this->assertRefused('same listen addresses', '2', ['WMB_ZDT_PORT' => (string) ($this->port === 65535 ? 1024 : $this->port + 1)]);
        self::assertSame('1', $this->body());

        $restart = $this->startRestart('3', ['WMB_ZDT_BOOT' => 'hang']);
        foreach ([['stop'], ['reload'], ['start', '-d'], ['restart', '-d']] as $command) {
            $output = $this->console('1', $command);
            self::assertSame(1, $this->exitCode, $output);
            self::assertStringContainsString('A zero-downtime restart is running', $output);
        }

        \proc_terminate($restart, \SIGKILL);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($restart)['running'], 10));
        self::assertSame($master, $this->masterPid());
        self::assertSame('1', $this->body());
        $output = $this->console('1', ['stop']);
        self::assertSame(0, $this->exitCode, $output);
    }

    public function testNoCommitWhenTheOldMasterDiesDuringTheWait(): void
    {
        $this->requireLinux();
        $this->startServer();
        $master = $this->masterPid();
        $processes = $this->countProcesses();

        $restart = $this->startRestart('2', ['WMB_ZDT_BOOT' => 'slow'], '--ready-timeout=20');
        \posix_kill($master, \SIGKILL);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($restart)['running'], 30));

        $output = (string) \preg_replace('/\s+/', ' ', (string) \file_get_contents($this->dir . '/restart.log'));
        self::assertStringContainsString('The old master was killed during the restart', $output);
        self::assertSame($master, $this->masterPid());
        self::assertTrue(Wait::until(fn(): bool => $this->countProcesses() === $processes - 1, 10), 'Only the old workers may stay');
    }

    public function testAKilledOldMasterDuringTheDrainLeavesNoOldWorker(): void
    {
        $this->requireLinux();
        $this->startServer();
        $master = $this->masterPid();
        $this->waitForLog('process.log');
        $this->waitForLog('task.log');
        $witness = $this->openKeepAlive();
        $socket = $this->openKeepAlive();
        \fwrite($socket, "GET /release HTTP/1.1\r\n");

        $restart = $this->startRestart('2');
        $this->waitForSwitch($master);
        self::assertSame('', \stream_get_contents($witness), 'A draining worker closes an idle connection');
        self::assertFalse(\stream_get_meta_data($witness)['timed_out']);
        \posix_kill($master, \SIGKILL);
        \fwrite($socket, "Host: localhost\r\n\r\n");
        self::assertStringContainsStringIgnoringCase("\nconnection: close", (string) \stream_get_contents($socket));
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($restart)['running'], 30));

        self::assertStringContainsString('Workerman restarted', (string) \file_get_contents($this->dir . '/restart.log'));
        self::assertTrue(Wait::until(fn(): bool => \str_contains((string) \file_get_contents($this->dir . '/process.log'), "\n2 "), 20), 'The new process must start');
        \usleep(1_500_000);
        $this->assertNoOverlap('process.log', 2);
        $this->assertNoOverlap('task.log', 2);
    }

    public function testAKilledCommandAfterTheSwitchStillRetiresTheOldServer(): void
    {
        $this->requireLinux();
        $this->startServer();
        $master = $this->masterPid();
        $socket = $this->openKeepAlive();

        $restart = $this->startRestart('2');
        $this->waitForSwitch($master);
        \proc_terminate($restart, \SIGKILL);

        self::assertTrue(Wait::until(fn(): bool => !$this->isAlive($master), 20), 'The old master must end');
        self::assertSame('2', $this->body());
        self::assertTrue(Wait::until(fn(): bool => \str_contains((string) @\file_get_contents($this->dir . '/process.log'), "\n2 "), 20));
        \fclose($socket);
    }

    public function testRefusesWhenTheNewOrTheRunningServerCannotHandOver(): void
    {
        $this->requireLinux();
        $this->assertRefused('needs a running server', '2');

        $this->startServer();
        $this->assertRefused('does not have "reuse_port: true"', '3', ['WMB_ZDT_REUSE_PORT' => '0']);
        $this->assertRefused('Unix socket', '4', ['WMB_ZDT_UNIX' => '1']);
        $this->console('1', ['stop']);

        \exec('rm -rf ' . \escapeshellarg($this->dir . '/release-1'));
        $this->startServer(['WMB_ZDT_REUSE_PORT' => '0']);
        $this->assertRefused('not possible with the running server', '2');
    }

    /**
     * @param array<string, string> $env
     */
    private function assertRefused(string $message, string $release, array $env = []): void
    {
        $pid = \is_file($this->runDir . '/workerman.pid') ? $this->masterPid() : null;
        $output = $this->console($release, self::RESTART, $env);

        self::assertSame(1, $this->exitCode, $output);
        self::assertStringContainsString($message, (string) \preg_replace('/\s+/', ' ', $output));
        if ($pid !== null) {
            self::assertSame($pid, $this->masterPid());
            self::assertTrue($this->isAlive($pid));
        }
    }

    /**
     * @param array<string, string> $env
     * @return resource
     */
    private function startRestart(string $release, array $env = [], string ...$options)
    {
        $process = \proc_open(
            [\PHP_BINARY, $this->console, 'workerman:server', ...self::RESTART, ...\array_values($options)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->dir . '/restart.log', 'w'], 2 => ['file', $this->dir . '/restart.log', 'a']],
            $pipes,
            $this->dir,
            $this->env($release, $env),
        );
        self::assertIsResource($process);
        $this->loads[] = $process;
        self::assertTrue(Wait::until(function (): bool {
            $lock = @\fopen($this->runDir . '/workerman.pid.handover.lock', 'r');

            return $lock !== false && !\flock($lock, LOCK_SH | LOCK_NB);
        }, 20), 'The restart did not start');

        return $process;
    }

    private function waitForSwitch(int $previous): void
    {
        $deadline = \microtime(true) + 20;
        while ($this->masterPid() === $previous && \microtime(true) < $deadline) {
            \usleep(5_000);
        }
        self::assertNotSame($previous, $this->masterPid());
    }

    /**
     * @return resource
     */
    private function openKeepAlive()
    {
        $socket = \stream_socket_client('tcp://127.0.0.1:' . $this->port);
        self::assertIsResource($socket);
        \stream_set_timeout($socket, 5);
        self::assertStringNotContainsStringIgnoringCase('Connection: close', $this->send($socket, '/release'));

        return $socket;
    }

    /**
     * @param resource $socket
     */
    private function send($socket, string $path): string
    {
        \fwrite($socket, 'GET ' . $path . " HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $head = '';
        while (($line = \fgets($socket)) !== false && $line !== "\r\n") {
            $head .= $line;
        }
        \stream_get_contents($socket, 1);

        return $head;
    }

    private function requireRoot(): void
    {
        $this->requireLinux();
        if (\posix_geteuid() !== 0 || \posix_getpwnam('nobody') === false) {
            self::markTestSkipped('Needs root and the user "nobody".');
        }
    }

    private function copyProjectWhereTheUserCanReadIt(): void
    {
        $root = \dirname(__DIR__);
        $project = $this->dir . '/project';
        \mkdir($project . '/tests/App', 0755, true);
        foreach (['composer.json', 'vendor', 'src', 'tests/Fixtures', 'tests/App/SubprocessCoverage.php'] as $part) {
            \exec('cp -R ' . \escapeshellarg($root . '/' . $part) . ' ' . \escapeshellarg($project . '/' . $part));
        }
        \exec('chmod -R a+rX ' . \escapeshellarg($project));
        $this->console = $project . '/tests/Fixtures/zero_downtime_console.php';
    }

    /**
     * @return array<string, string>
     */
    private function startInADirectoryOfAnotherUser(): array
    {
        $this->requireRoot();
        \chmod($this->dir, 0755);
        $this->runDir = $this->dir . '/run';
        \mkdir($this->runDir);
        \chmod($this->runDir, 0755);
        \chown($this->runDir, 'nobody');
        $env = ['WMB_ZDT_TASKS' => '0'];
        $this->startServer($env);

        return $env;
    }

    private function forgedState(int $pid, int $port): string
    {
        return (string) \json_encode([
            'pid' => $pid,
            'startTime' => MasterFingerprint::readStartTimeForPid($pid),
            'processGroup' => \posix_getpgid($pid),
            'gracefulStopTimeout' => 3,
            'slots' => 2,
            'blocker' => null,
            'listens' => ['http://127.0.0.1:' . $port],
        ]);
    }

    /**
     * @param array<string, string> $env
     */
    private function warmUp(string $release, array $env): void
    {
        $process = \proc_open(
            [\PHP_BINARY, $this->console, 'cache:warmup'],
            [1 => ['file', $this->dir . '/warmup.log', 'w'], 2 => ['file', $this->dir . '/warmup.log', 'a']],
            $pipes,
            $this->dir,
            $this->env($release, $env),
        );
        self::assertIsResource($process);
        self::assertSame(0, \proc_close($process), (string) \file_get_contents($this->dir . '/warmup.log'));
    }

    private function requireLinux(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('"--zero-downtime" works on Linux only.');
        }
    }

    private function migratesAcceptQueue(): bool
    {
        return \trim((string) @\file_get_contents('/proc/sys/net/ipv4/tcp_migrate_req')) === '1';
    }

    /**
     * @param array<string, string> $env
     */
    private function startServer(array $env = []): void
    {
        $output = $this->console('1', ['start', '-d'], $env);
        self::assertTrue(Wait::until(fn(): bool => $this->body() === '1', 15), $output);
    }

    private function masterPid(): int
    {
        return (int) \file_get_contents($this->runDir . '/workerman.pid');
    }

    private function isAlive(int $pid): bool
    {
        $stat = @\file_get_contents('/proc/' . $pid . '/stat');

        return \is_string($stat) && !\str_contains($stat, ') Z ');
    }

    private function countProcesses(): int
    {
        return \count($this->processes());
    }

    /**
     * @return list<int>
     */
    private function processes(): array
    {
        $pids = [];
        foreach (\glob('/proc/[0-9]*', \GLOB_ONLYDIR) ?: [] as $directory) {
            $pid = (int) \basename($directory);
            $cwd = @\readlink($directory . '/cwd');
            $hidden = $cwd === false && \str_starts_with((string) @\file_get_contents($directory . '/cmdline'), 'WorkerMan: worker process');
            if (($cwd === \realpath($this->dir) || $hidden) && $this->isAlive($pid)) {
                $pids[] = $pid;
            }
        }

        return $pids;
    }

    private function body(): ?string
    {
        $context = \stream_context_create(['http' => ['timeout' => 2, 'header' => 'Connection: close']]);
        $body = @\file_get_contents('http://127.0.0.1:' . $this->port . '/release', false, $context);

        return \is_string($body) ? $body : null;
    }

    private function waitForLog(string $file): void
    {
        self::assertTrue(Wait::until(fn(): bool => \is_file($this->dir . '/' . $file), 15), $file);
    }

    private function assertNoOverlap(string $file, int $last = 3): void
    {
        self::assertTrue(Wait::until(
            fn(): bool => \str_contains("\n" . \file_get_contents($this->dir . '/' . $file), "\n" . $last . ' '),
            10,
        ), $file . ' has no entry of the last release');

        $entries = [];
        foreach (\file($this->dir . '/' . $file, \FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            [$release, $time] = \explode(' ', $line);
            $entries[$time] = (int) $release;
        }
        \ksort($entries);
        $releases = \array_values($entries);
        $sorted = $releases;
        \sort($sorted);

        self::assertSame($sorted, $releases, $file);
    }

    private function assertOneRunForEachInterval(float $from, float $to): void
    {
        $runs = [];
        foreach (\file($this->dir . '/task.log', \FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            [$release, $time] = \explode(' ', $line);
            $runs[] = [(int) $release, (float) $time];
        }
        \usort($runs, static fn(array $a, array $b): int => $a[1] <=> $b[1]);

        $whileBothLive = \array_values(\array_filter($runs, static fn(array $run): bool => $run[1] > $from && $run[1] < $to));
        self::assertGreaterThanOrEqual(3, \count($whileBothLive), 'The old server runs the task during the restart');
        self::assertSame([1], \array_values(\array_unique(\array_column($whileBothLive, 0))));

        foreach (\array_slice($runs, 1) as $i => [$release, $time]) {
            self::assertGreaterThan(0.7, $time - $runs[$i][1], 'Two runs in one interval');
        }
        foreach (\array_slice($whileBothLive, 1) as $i => [$release, $time]) {
            self::assertLessThan(1.7, $time - $whileBothLive[$i][1], 'An interval without a run');
        }
    }

    private function startLoad(string $mode): void
    {
        $load = \proc_open(
            [\PHP_BINARY, self::LOAD, (string) $this->port, '4', $mode, $this->dir . '/stop-load'],
            [1 => ['file', $this->dir . '/load-' . \count($this->loads), 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($load);
        $this->loads[] = $load;
    }

    /**
     * @return list<array{total: int, failed: int, errors: array<string, int>}>
     */
    private function stopLoads(): array
    {
        \touch($this->dir . '/stop-load');
        $results = [];
        foreach ($this->loads as $i => $load) {
            self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($load)['running'], 20));
            $result = \json_decode((string) \file_get_contents($this->dir . '/load-' . $i), true);
            self::assertIsArray($result);
            self::assertIsArray($result['errors']);
            $errors = [];
            foreach ($result['errors'] as $error => $count) {
                $errors[(string) $error] = (int) $count;
            }
            $results[] = ['total' => (int) $result['total'], 'failed' => (int) $result['failed'], 'errors' => $errors];
        }

        return $results;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     */
    private function console(string $release, array $arguments, array $env = []): string
    {
        $output = $this->dir . '/command.log';
        $process = \proc_open(
            [\PHP_BINARY, $this->console, 'workerman:server', ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']],
            $pipes,
            $this->dir,
            $this->env($release, $env),
        );
        self::assertIsResource($process);
        $status = ['running' => true, 'exitcode' => -1];
        self::assertTrue(Wait::until(static function () use ($process, &$status): bool {
            $status = \proc_get_status($process);

            return !$status['running'];
        }, 40), 'The command did not finish');
        $this->exitCode = (int) $status['exitcode'];
        \proc_close($process);

        return (string) \file_get_contents($output);
    }

    /**
     * @param array<string, string> $env
     * @return array<string, string>
     */
    private function env(string $release, array $env): array
    {
        return [...\getenv(), 'WMB_ZDT_DIR' => $this->dir, 'WMB_ZDT_RUN_DIR' => $this->runDir, 'WMB_ZDT_PORT' => (string) $this->port, 'WMB_ZDT_RELEASE' => $release, 'APP_CACHE_DIR' => $this->dir . '/release-' . $release . '/cache', ...$env];
    }
}

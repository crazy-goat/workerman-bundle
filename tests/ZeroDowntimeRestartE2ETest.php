<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/997
 */
#[Group('e2e')]
final class ZeroDowntimeRestartE2ETest extends TestCase
{
    private const CONSOLE = __DIR__ . '/Fixtures/zero_downtime_console.php';

    private const LOAD = __DIR__ . '/Fixtures/zero_downtime_load.php';

    private const RESTART = ['restart', '-d', '--zero-downtime'];

    private string $dir = '';

    private int $port = 0;

    private int $exitCode = 0;

    /** @var list<resource> */
    private array $loads = [];

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->dir = \sys_get_temp_dir() . '/wmb997-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
        $socket = \stream_socket_server('tcp://127.0.0.1:0');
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
        if (\is_file($this->dir . '/workerman.pid')) {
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

        foreach (['2', '3'] as $release) {
            $previous = $this->masterPid();
            $running = \stream_socket_client('tcp://127.0.0.1:' . $this->port);
            self::assertIsResource($running);
            \fwrite($running, "GET /slow HTTP/1.1\r\nHost: localhost\r\n\r\n");
            \usleep(100_000);
            $output = $this->console($release, self::RESTART);
            self::assertSame(0, $this->exitCode, $output);
            self::assertStringContainsString('Workerman restarted', $output);
            self::assertNotSame($previous, $this->masterPid());
            self::assertFalse($this->isAlive($previous), 'The old master must be gone');
            self::assertSame($release, $this->body());
            self::assertStringEndsWith((string) ((int) $release - 1), (string) \stream_get_contents($running), 'A running request ends');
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
        self::assertSame('3', $this->body());
        $this->console('3', ['stop']);
        self::assertSame(0, $this->exitCode);
        self::assertFalse(Wait::until(fn(): bool => $this->body() !== null, 1));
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
        self::assertSame($processes, $this->countProcesses());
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
        $socket = $this->openKeepAlive();

        $restart = $this->startRestart('2');
        $this->waitForSwitch($master);
        self::assertTrue(Wait::until(fn(): bool => \str_contains((string) \file_get_contents($this->dir . '/workerman.log'), 'hands over to the new master'), 10));
        self::assertStringContainsStringIgnoringCase('Connection: close', $this->send($socket, '/release'), 'A draining worker closes the connection');
        \posix_kill($master, \SIGKILL);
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
        $pid = \is_file($this->dir . '/workerman.pid') ? $this->masterPid() : null;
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
            [\PHP_BINARY, self::CONSOLE, 'workerman:server', ...self::RESTART, ...\array_values($options)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->dir . '/restart.log', 'w'], 2 => ['file', $this->dir . '/restart.log', 'a']],
            $pipes,
            $this->dir,
            $this->env($release, $env),
        );
        self::assertIsResource($process);
        $this->loads[] = $process;
        self::assertTrue(Wait::until(function (): bool {
            $lock = @\fopen($this->dir . '/workerman.pid.handover.lock', 'r');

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
        return (int) \file_get_contents($this->dir . '/workerman.pid');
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
            if (@\readlink($directory . '/cwd') === \realpath($this->dir) && $this->isAlive($pid)) {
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
            [\PHP_BINARY, self::CONSOLE, 'workerman:server', ...$arguments],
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
        return [...\getenv(), 'WMB_ZDT_DIR' => $this->dir, 'WMB_ZDT_PORT' => (string) $this->port, 'WMB_ZDT_RELEASE' => $release, 'APP_CACHE_DIR' => $this->dir . '/release-' . $release . '/cache', ...$env];
    }
}

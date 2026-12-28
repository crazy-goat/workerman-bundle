<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\ProcessInspector;
use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1156
 */
#[Group('e2e')]
final class DaemonizeHungForkE2ETest extends TestCase
{
    private const HOOK = __DIR__ . '/Fixtures/hang_daemonize_forks.php';

    private string $dir = '';

    /** @var array<string, string> */
    private array $env = [];

    /** @var list<int> */
    private array $sessions = [];

    private int $port = 0;

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->dir = \sys_get_temp_dir() . '/wmb1156-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
        $this->port = $this->freePort();
    }

    protected function tearDown(): void
    {
        if ($this->dir === '') {
            return;
        }

        foreach ($this->sessions as $session) {
            if ($this->isOwnGroup($session)) {
                \posix_kill(-$session, \SIGKILL);
            }
        }
        foreach ($this->hungProcesses() as $pid) {
            if ($pid > 1) {
                \posix_kill($pid, \SIGKILL);
            }
        }

        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function stopSignals(): iterable
    {
        yield 'SIGTERM' => [\SIGTERM, false];
        yield 'SIGQUIT' => [\SIGQUIT, false];
        yield 'SIGTERM after restart -d' => [\SIGTERM, true];
    }

    #[DataProvider('stopSignals')]
    public function testNoProcessIsLeftAfterADirectStopSignal(int $signal, bool $restart): void
    {
        $this->env = [
            'WMB_START_DIR' => $this->dir,
            'WMB_START_LISTEN' => 'http://127.0.0.1:' . $this->port,
            'APP_CACHE_DIR' => $this->dir . '/cache',
        ];

        $this->console('start_failure_console.php', ['start', '-d']);
        $master = $this->assertNoForkIsLeft();
        if ($restart) {
            $this->console('start_failure_console.php', ['restart', '-d']);
            $previous = $master;
            $master = $this->assertNoForkIsLeft();
            self::assertNotSame($previous, $master);
        }

        \posix_kill($master, $signal);

        $inspector = new ProcessInspector();
        self::assertTrue(Wait::until(static fn(): bool => !$inspector->isProcessAlive($master), 20), 'The master did not stop.');
        self::assertSame([], $this->hungProcesses());
    }

    public function testAZeroDowntimeRestartLeavesNoFork(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('A zero-downtime restart works on Linux only.');
        }

        $this->env = [
            'WMB_ZDT_DIR' => $this->dir,
            'WMB_ZDT_RUN_DIR' => $this->dir,
            'WMB_ZDT_PORT' => (string) $this->port,
            'WMB_ZDT_RELEASE' => '1',
            'APP_CACHE_DIR' => $this->dir . '/cache',
        ];
        $this->console('zero_downtime_console.php', ['start', '-d']);
        $first = $this->assertNoForkIsLeft();

        $this->console('zero_downtime_console.php', ['restart', '-d', '--zero-downtime']);
        $second = $this->assertNoForkIsLeft();
        self::assertNotSame($first, $second);

        $this->console('zero_downtime_console.php', ['stop']);
        $inspector = new ProcessInspector();
        self::assertTrue(Wait::until(static fn(): bool => !$inspector->isProcessAlive($second), 20), 'The master did not stop.');
    }

    private function assertNoForkIsLeft(): int
    {
        \clearstatcache();
        $master = (int) \file_get_contents($this->dir . '/workerman.pid');
        self::assertGreaterThan(0, $master);
        $session = \posix_getsid($master);
        self::assertIsInt($session);
        self::assertNotSame($master, $session);
        $this->sessions[] = $session;

        $inspector = new ProcessInspector();
        self::assertTrue(Wait::until(static fn(): bool => !$inspector->isProcessAlive($session), 10), 'The intermediate process of daemonize still runs.');
        self::assertSame([], $this->hungProcesses());

        return $master;
    }

    private function isOwnGroup(int $group): bool
    {
        if ($group <= 1 || $group === \posix_getpgrp()) {
            return false;
        }

        $processes = [];
        \exec('ps -A -ww -o pgid=,command=', $processes);
        foreach ($processes as $process) {
            [$pgid, $command] = \explode(' ', \trim($process), 2) + [1 => ''];
            if ((int) $pgid === $group && \str_contains($command, ':' . $this->port)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<int>
     */
    private function hungProcesses(): array
    {
        \clearstatcache();
        $file = $this->dir . '/hung';
        $lines = \is_file($file) ? \file($file, \FILE_IGNORE_NEW_LINES) : [];

        return \array_values(\array_map(\intval(...), $lines === false ? [] : $lines));
    }

    /**
     * @param list<string> $arguments
     */
    private function console(string $script, array $arguments): void
    {
        $output = $this->dir . '/command.log';
        $process = \proc_open(
            [PHP_BINARY, '-d', 'auto_prepend_file=' . self::HOOK, __DIR__ . '/Fixtures/' . $script, 'workerman:server', ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            [...\getenv(), ...$this->env, 'WMB_HUNG_FILE' => $this->dir . '/hung'],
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

        $log = (string) \file_get_contents($output);
        self::assertTrue($ended, $log);
        self::assertSame(0, $status['exitcode'], $log);
    }

    private function freePort(): int
    {
        $server = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($server);
        $port = (int) \substr((string) \strrchr((string) \stream_socket_get_name($server, false), ':'), 1);
        \fclose($server);

        return $port;
    }
}

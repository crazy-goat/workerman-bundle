<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1005
 */
#[Group('e2e')]
final class LogFileMaxSizeE2ETest extends TestCase
{
    use CleansUpOnSignal;

    private const OLDEST = "the oldest line\n";

    private string $dir = '';

    private int $port = 0;

    private int $exitCode = 0;

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->cleanUpOnSignal();
        $this->dir = \sys_get_temp_dir() . '/wmb1005-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700, true);
        \file_put_contents($this->dir . '/workerman.log', self::OLDEST . \str_repeat(\str_repeat('x', 1023) . "\n", 11 * 1024));

        $probe = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($probe);
        $name = (string) \stream_socket_get_name($probe, false);
        $this->port = (int) \substr($name, (int) \strrpos($name, ':') + 1);
        \fclose($probe);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->restoreSignalHandlers();
    }

    private function cleanUp(): void
    {
        if ($this->dir === '' || !\is_dir($this->dir)) {
            return;
        }
        if (\is_file($this->dir . '/workerman.pid')) {
            $this->execute('socket_options_app.php', ['stop'], '0');
        }
        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    public function testZeroFromAnEnvVarKeepsTheOldLines(): void
    {
        $this->start('0');
        $this->execute('socket_options_app.php', ['stop'], '0');

        self::assertStringStartsWith(self::OLDEST, $this->log());
        self::assertStringContainsString('has been stopped', $this->log());
    }

    public function testARefusedRestartKeepsTheRunningServer(): void
    {
        $this->start('0');
        $masterPid = (string) \file_get_contents($this->dir . '/workerman.pid');

        $output = $this->execute('socket_options_console.php', ['workerman:server', 'restart', '-d'], '-1');

        $output = (string) \preg_replace('/\s+/', ' ', $output);
        self::assertNotSame(0, $this->exitCode);
        self::assertStringContainsString('"log_file_max_size" option must be', $output);
        self::assertStringContainsString('The running server was not stopped.', $output);
        self::assertSame($masterPid, \file_get_contents($this->dir . '/workerman.pid'));
    }

    public function testAWrongValueDoesNotBlockTheStopAndKeepsTheOldLines(): void
    {
        $this->start('0');

        $output = $this->execute('socket_options_app.php', ['stop'], '-1');

        self::assertTrue(Wait::until(fn(): bool => !$this->listens(), 10), $output);
        self::assertStringStartsWith(self::OLDEST, $this->log());
    }

    private function start(string $limit): void
    {
        $output = $this->execute('socket_options_app.php', ['start', '-d'], $limit);
        self::assertTrue(Wait::until(fn(): bool => \is_file($this->dir . '/workerman.pid') && $this->listens(), 30), 'No server: ' . $output);
    }

    private function listens(): bool
    {
        $client = @\stream_socket_client('tcp://127.0.0.1:' . $this->port);
        if ($client === false) {
            return false;
        }
        \fclose($client);

        return true;
    }

    /**
     * @param list<string> $arguments
     */
    private function execute(string $app, array $arguments, string $limit): string
    {
        $output = $this->dir . '/command.log';
        \file_put_contents($output, '');
        $process = \proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/' . $app, ...$arguments],
            [1 => ['file', $output, 'a'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            [
                ...\getenv(),
                'APP_CACHE_DIR' => $this->dir . '/cache',
                'WMB_SOCKET_DIR' => $this->dir,
                'WMB_SOCKET_LISTEN' => 'http://127.0.0.1:' . $this->port,
                'WMB_SOCKET_LOG_MAX' => $limit,
            ],
        );
        self::assertIsResource($process);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 40), 'The command did not finish');
        $this->exitCode = \proc_close($process);

        return (string) \file_get_contents($output);
    }

    private function log(): string
    {
        return (string) \file_get_contents($this->dir . '/workerman.log');
    }
}

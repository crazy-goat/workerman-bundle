<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1010
 */
#[Group('e2e')]
final class RunOverridesE2ETest extends TestCase
{
    private const CONSOLE = __DIR__ . '/Fixtures/run_overrides_console.php';

    private string $dir = '';

    private int $yamlPort = 0;

    private int $port = 0;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/wmb1010-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
        $this->yamlPort = $this->freePort();
        $this->port = $this->freePort();
    }

    protected function tearDown(): void
    {
        if (\is_file($this->dir . '/workerman.pid')) {
            $this->console(['stop']);
        }

        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    public function testOverridesApplyToThisRunOnly(): void
    {
        $listen = '--listen=http://127.0.0.1:' . $this->port;
        $output = $this->console(['start', '-d', $listen, '--processes=2', '--max-requests=3']);
        $this->waitForServer($this->port, $output);

        self::assertNull($this->requestPid($this->yamlPort), 'The YAML address must not be used');
        self::assertSame(2, $this->countServerProcesses());
        $this->assertWorkersAreReplaced();
        $cache = $this->readCache();
        self::assertStringContainsString((string) $this->yamlPort, $cache);
        self::assertStringNotContainsString((string) $this->port, $cache);

        $pid = $this->requestPid($this->port);
        $this->console(['reload']);
        self::assertTrue(Wait::until(fn(): bool => !\in_array($this->requestPid($this->port), [null, $pid], true), 10));
        self::assertSame(2, $this->countServerProcesses(), 'A reload keeps the values');
        $this->assertWorkersAreReplaced();

        $output = $this->console(['restart', '-d', '--processes=0']);
        self::assertStringContainsString('processes', $output);
        self::assertNotNull($this->requestPid($this->port), 'A bad value must not stop the running server');

        $this->console(['stop']);
        self::assertSame($cache, $this->readCache());

        $this->yamlPort = $this->freePort();
        $output = $this->console(['start', '-d', $listen]);
        $this->waitForServer($this->port, $output);
        $cache = $this->readCache();
        self::assertStringContainsString((string) $this->yamlPort, $cache, 'The changed env var must re-warm the cache');
        self::assertStringNotContainsString((string) $this->port, $cache);
    }

    private function assertWorkersAreReplaced(): void
    {
        $pids = [];
        self::assertTrue(Wait::until(function () use (&$pids): bool {
            $pid = $this->requestPid($this->port);
            if ($pid !== null) {
                $pids[$pid] = true;
            }

            return \count($pids) > 2;
        }, 10), '--max-requests must replace the value of the YAML');
    }

    private function countServerProcesses(): int
    {
        $count = 0;
        Wait::until(function () use (&$count): bool {
            $count = (int) \preg_match_all('/^\d+\s.*\[Server\]/m', $this->console(['status']));

            return $count === 2;
        }, 10);

        return $count;
    }

    private function readCache(): string
    {
        return (string) \file_get_contents($this->dir . '/cache/test/workerman/config.cache.php');
    }

    private function waitForServer(int $port, string $output): void
    {
        self::assertTrue(Wait::until(fn(): bool => $this->requestPid($port) !== null, 15), 'No response: ' . $output);
    }

    private function requestPid(int $port): ?int
    {
        $context = \stream_context_create(['http' => ['timeout' => 2, 'header' => 'Connection: close']]);
        $body = @\file_get_contents('http://127.0.0.1:' . $port . '/pid', false, $context);

        return \is_string($body) ? (int) $body : null;
    }

    /**
     * @param list<string> $arguments
     */
    private function console(array $arguments): string
    {
        $output = $this->dir . '/command.log';
        $process = \proc_open(
            [\PHP_BINARY, self::CONSOLE, 'workerman:server', ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            [
                ...\getenv(),
                'APP_CACHE_DIR' => $this->dir . '/cache',
                'WMB_OVERRIDES_RUNTIME_DIR' => $this->dir,
                'WMB_OVERRIDES_YAML_PORT' => (string) $this->yamlPort,
            ],
        );
        self::assertIsResource($process);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 20), 'The command did not finish');
        \proc_close($process);

        return (string) \file_get_contents($output);
    }

    private function freePort(): int
    {
        $socket = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);

        return (int) \substr($name, (int) \strrpos($name, ':') + 1);
    }
}

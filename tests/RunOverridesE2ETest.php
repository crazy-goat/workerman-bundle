<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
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

    private const RESTART_THROUGH_SERVER_MANAGER = __DIR__ . '/Fixtures/run_overrides_restart.php';

    private string $dir = '';

    private int $yamlPort = 0;

    private int $port = 0;

    /** @var array<string, string> */
    private array $env = [];

    /** @var resource|null */
    private $command;

    /** @var list<int> */
    private array $handledSignals = [];

    private bool $asyncSignals = false;

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->cleanUpOnSignal();
        $this->dir = \sys_get_temp_dir() . '/wmb1010-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
        $this->yamlPort = $this->freePort();
        $this->port = $this->freePort();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();

        foreach ($this->handledSignals as $signal) {
            \pcntl_signal($signal, SIG_DFL);
        }
        $this->handledSignals = [];

        if (\extension_loaded('pcntl')) {
            \pcntl_async_signals($this->asyncSignals);
        }
    }

    public function testRefusedRestartKeepsTheRunningServer(): void
    {
        $output = $this->console(['start', '-d', '--listen=http://127.0.0.1:' . $this->port]);
        $this->waitForServer($this->port, $output);
        $masterPid = $this->masterPid();
        \file_put_contents($this->dir . '/file', '');

        $refused = [
            '--listen=http://127.0.0.1:70000' => 'Invalid listen address',
            '--listen=http://127.0.0.1:0' => 'Invalid listen address',
            '--listen=http://127.0.0.1:abc' => 'Invalid listen address',
            '--listen=http://127.0.0.1' => 'Invalid listen address',
            '--listen=http://::1:' . $this->port => 'http://[::1]:9000',
            '--listen=https://127.0.0.1:' . $this->port => 'local_cert',
            '--listen=http+unix://relative.sock' => 'must be absolute',
            '--listen=http+unix://' . $this->dir . '/missing/app.sock' => 'does not exist',
            '--listen=http+unix://' . $this->dir . '/file' => 'is not a socket',
            '--listen=tcp://127.0.0.1:9000' => 'Unsupported listen scheme',
            '--processes=+2' => 'Invalid type',
        ];
        foreach ($refused as $option => $message) {
            $output = $this->console(['restart', '-d', $option]);
            $this->assertRefused($message, $output, $option);
            $this->assertStillRunning($masterPid, $option);
        }

        foreach ([['--server', 'stop', 'restart', '-d', '--processes=1'], ['--server', 'stop', 'start', '-d']] as $arguments) {
            $this->assertRefused('Workerman would run "stop"', $this->console($arguments), \implode(' ', $arguments));
            $this->assertStillRunning($masterPid, \implode(' ', $arguments));
        }
        foreach (['-d', '-g'] as $value) {
            self::assertStringContainsString('requires a value', $this->console(['restart', '--server', $value, '--processes=1']));
            $this->assertStillRunning($masterPid, '--server ' . $value);
        }

        $this->assertRefused('refused:', $this->script([self::RESTART_THROUGH_SERVER_MANAGER]), 'ServerManager::restart()');
        $this->assertStillRunning($masterPid, 'ServerManager::restart()');
    }

    public function testMaxRequestsIsRefusedForADecoratedRequestHandler(): void
    {
        $this->env['WMB_OVERRIDES_DECORATE'] = '1';

        $output = $this->console(['start', '-d', '--max-requests=3']);

        $this->assertRefused('"--max-requests" has no effect', $output, '--max-requests');
        self::assertFileDoesNotExist($this->dir . '/workerman.pid');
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
        self::assertStringContainsString(':' . $this->yamlPort, $cache);
        self::assertStringNotContainsString(':' . $this->port, $cache);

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
        self::assertStringContainsString(':' . $this->yamlPort, $cache, 'The changed env var must re-warm the cache');
        self::assertStringNotContainsString(':' . $this->port, $cache);
    }

    private function cleanUpOnSignal(): void
    {
        $this->asyncSignals = \pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM] as $signal) {
            if (\pcntl_signal_get_handler($signal) !== SIG_DFL) {
                continue;
            }
            \pcntl_signal($signal, function (int $signal): void {
                $this->cleanUp();
                \pcntl_signal($signal, SIG_DFL);
                \posix_kill((int) \getmypid(), $signal);
            });
            $this->handledSignals[] = $signal;
        }
    }

    private function cleanUp(): void
    {
        $command = $this->command;
        if ($command !== null) {
            Wait::until(static fn(): bool => !\proc_get_status($command)['running'], 20);
            $this->command = null;
        }

        if ($this->dir === '' || !\is_dir($this->dir)) {
            return;
        }

        if (\is_file($this->dir . '/workerman.pid')) {
            $this->console(['stop']);
        }

        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    private function masterPid(): int
    {
        return (int) \file_get_contents($this->dir . '/workerman.pid');
    }

    private function assertRefused(string $message, string $output, string $case): void
    {
        self::assertStringContainsString($message, (string) \preg_replace('/\s+/', ' ', $output), $case);
        self::assertStringNotContainsString('[critical]', $output, $case);
    }

    private function assertStillRunning(int $masterPid, string $case): void
    {
        self::assertSame($masterPid, $this->masterPid(), $case);
        self::assertTrue(\posix_kill($masterPid, 0), $case);
        self::assertNotNull($this->requestPid($this->port), $case);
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
        return $this->script([self::CONSOLE, 'workerman:server', ...$arguments]);
    }

    /**
     * @param list<string> $arguments
     */
    private function script(array $arguments): string
    {
        $output = $this->dir . '/command.log';
        $process = \proc_open(
            [\PHP_BINARY, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            [
                ...\getenv(),
                'APP_CACHE_DIR' => $this->dir . '/cache',
                'WMB_OVERRIDES_RUNTIME_DIR' => $this->dir,
                'WMB_OVERRIDES_YAML_PORT' => (string) $this->yamlPort,
                ...$this->env,
            ],
        );
        self::assertIsResource($process);
        $this->command = $process;
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 20), 'The command did not finish');
        $this->command = null;
        \proc_close($process);

        return (string) \file_get_contents($output);
    }

    private function freePort(): int
    {
        $socket = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($socket);
        $name = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);

        return (int) \substr($name, (int) \strrpos($name, ':') + 1);
    }
}

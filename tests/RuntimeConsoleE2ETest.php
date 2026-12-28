<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Runtime;
use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1378
 */
#[Group('e2e')]
final class RuntimeConsoleE2ETest extends TestCase
{
    private const PROBE_ENV = ['WMB_PROBE_LISTEN' => 'http://127.0.0.1:8080', 'WMB_PROBE_PROXY' => '0', 'WMB_PROBE_MAX_REQUESTS' => '1000', 'WMB_PROBE_LOG_HEALTH' => '1'];

    private string $dir = '';

    private int $port = 0;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/wmb1378-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir . '/public', 0700, true);
        $probe = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($probe);
        $this->port = (int) \substr((string) \strrchr((string) \stream_socket_get_name($probe, false), ':'), 1);
        \fclose($probe);
    }

    protected function tearDown(): void
    {
        if (\is_file($this->dir . '/workerman.pid')) {
            $this->console(['workerman:server', 'stop']);
        }
        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    public function testTheConsoleWorksWithTheRuntimeOfTheBundleInTheEnvironment(): void
    {
        $process = \proc_open(
            [\PHP_BINARY, __DIR__ . '/Fixtures/console_app.php', 'list', 'workerman'],
            [1 => ['pipe', 'w'], 2 => ['file', $this->dir . '/stderr.log', 'a']],
            $pipes,
            null,
            [...\getenv(), 'APP_RUNTIME' => Runtime::class, 'APP_CACHE_DIR' => $this->dir . '/cache', 'WMB_PROBE_DIR' => $this->dir, ...self::PROBE_ENV],
        );
        self::assertIsResource($process);
        $output = (string) \stream_get_contents($pipes[1]);
        \fclose($pipes[1]);

        self::assertSame(0, \proc_close($process), $output . \file_get_contents($this->dir . '/stderr.log'));
        self::assertStringContainsString('workerman:server', $output);
    }

    public function testTheServerCommandsWorkWithTheRuntimeOfTheBundleInTheEnvironment(): void
    {
        [$code, $output] = $this->console(['workerman:server', 'start', '-d']);
        self::assertSame(0, $code, $output);
        self::assertStringStartsWith('app ', $this->body($output));

        foreach ([['status'], ['reload'], ['restart', '-d']] as $command) {
            [$code, $output] = $this->console(['workerman:server', ...$command]);
            self::assertSame(0, $code, $command[0] . ': ' . $output);
            self::assertStringStartsWith('app ', $this->body($output));
        }

        [$code, $output] = $this->console(['workerman:server', 'stop']);
        self::assertSame(0, $code, $output);
        self::assertFileDoesNotExist($this->dir . '/workerman.pid');
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function console(array $arguments): array
    {
        $log = $this->dir . '/command.log';
        $process = \proc_open(
            [\PHP_BINARY, __DIR__ . '/Fixtures/console_app.php', ...$arguments],
            [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
            $pipes,
            null,
            [...\getenv(), 'APP_RUNTIME' => Runtime::class, 'APP_CACHE_DIR' => $this->dir . '/cache', 'WMB_PROBE_DIR' => $this->dir, ...self::PROBE_ENV, 'WMB_PROBE_LISTEN' => 'http://127.0.0.1:' . $this->port],
        );
        self::assertIsResource($process);
        $status = ['running' => true, 'exitcode' => -1];
        self::assertTrue(Wait::until(static function () use ($process, &$status): bool {
            $status = \proc_get_status($process);

            return !$status['running'];
        }, 30), 'The command did not finish');
        \proc_close($process);

        return [(int) $status['exitcode'], (string) \file_get_contents($log)];
    }

    private function body(string $commandOutput): string
    {
        $body = '';
        Wait::until(function () use (&$body): bool {
            $body = (string) @\file_get_contents('http://127.0.0.1:' . $this->port . '/app');

            return $body !== '';
        }, 15);
        self::assertNotSame('', $body, $commandOutput . @\file_get_contents($this->dir . '/workerman.log'));

        return $body;
    }
}

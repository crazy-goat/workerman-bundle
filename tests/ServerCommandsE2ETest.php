<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1283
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

    private function startDaemon(): void
    {
        [$code, $output, $errors] = $this->runScript(self::CONSOLE, ['workerman:server', 'start', '-d']);

        self::assertSame(0, $code, $output . $errors);
        self::assertTrue(Wait::until(fn(): bool => $this->request() !== null, 10), $output . $errors);
    }

    private function request(): ?string
    {
        $context = \stream_context_create(['http' => ['timeout' => 1]]);
        $body = @\file_get_contents('http://127.0.0.1:' . $this->port . '/', false, $context);

        return $body === false ? null : $body;
    }

    private function freePort(): int
    {
        $server = \stream_socket_server('tcp://127.0.0.1:0');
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

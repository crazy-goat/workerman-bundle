<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1014
 */
#[Group('e2e')]
final class OpenTelemetryE2ETest extends TestCase
{
    private const APP = __DIR__ . '/Fixtures/open_telemetry_app.php';

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/wmb1014-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        if (\is_file($this->dir . '/workerman.pid')) {
            $this->command(['stop']);
        }

        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    /**
     * @param list<string> $phpOptions
     */
    #[TestWith([[]])]
    #[TestWith([['-d', 'disable_functions=pcntl_exec']])]
    public function testEveryProcessSendsItsSpansOnce(array $phpOptions): void
    {
        $this->command(['start', '-d'], $phpOptions);
        $this->waitForSpans('task', 'process');
        $worker = $this->requestPid();
        self::assertSame([], $this->spans("request $worker"), 'Nothing is sent before the worker stops');

        $this->command(['stop']);

        self::assertSame(["request $worker $worker"], $this->spans("request $worker"), $this->log());
        foreach (['boot', 'consumer'] as $name) {
            self::assertNotSame([], $this->spans("$name "), "$name: " . $this->log());
        }

        $all = $this->spans('');
        self::assertSame($all, \array_values(\array_unique($all)), 'No span is sent two times');
        foreach ($all as $line) {
            [, $creator, $sender] = \explode(' ', $line);
            self::assertSame($creator, $sender, "A forked process sent a span of its parent: $line");
        }
    }

    public function testASlowExporterHoldsNeitherATaskNorAStop(): void
    {
        \touch($this->dir . '/slow');
        $this->command(['start', '-d']);
        $this->requestPid();

        self::assertTrue(Wait::until(
            fn(): bool => \substr_count($this->log(), 'was killed by signal ' . \SIGALRM) >= 2,
            40,
        ), 'The task children did not end: ' . $this->log());

        $started = \microtime(true);
        $this->command(['stop', '-g']);

        self::assertLessThan(20, \microtime(true) - $started, $this->log());
        self::assertSame([], $this->spans(''));
    }

    /**
     * @return list<string>
     */
    private function spans(string $prefix): array
    {
        \clearstatcache();
        $lines = \is_file($this->dir . '/spans') ? \file($this->dir . '/spans', \FILE_IGNORE_NEW_LINES) ?: [] : [];

        return \array_values(\array_filter($lines, static fn(string $line): bool => \str_starts_with($line, $prefix)));
    }

    private function waitForSpans(string ...$names): void
    {
        self::assertTrue(Wait::until(function () use ($names): bool {
            foreach ($names as $name) {
                if ($this->spans("$name ") === []) {
                    return false;
                }
            }

            return true;
        }, 20), 'No spans of ' . \implode(', ', $names) . ': ' . $this->log());
    }

    private function log(): string
    {
        return \is_file($this->dir . '/workerman.log') ? (string) \file_get_contents($this->dir . '/workerman.log') : '';
    }

    private function requestPid(): int
    {
        $socket = false;
        Wait::until(function () use (&$socket): bool {
            $socket = @\stream_socket_client('unix://' . $this->dir . '/app.sock');

            return $socket !== false;
        }, 15);
        self::assertIsResource($socket, $this->log());
        \stream_set_timeout($socket, 10);
        \fwrite($socket, "GET /pid HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        $response = (string) \stream_get_contents($socket);
        \fclose($socket);
        self::assertStringContainsString("\r\n\r\n", $response, $this->log());

        return (int) \substr($response, (int) \strrpos($response, "\r\n\r\n") + 4);
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $phpOptions
     */
    private function command(array $arguments, array $phpOptions = []): void
    {
        $output = $this->dir . '/command.log';
        $process = \proc_open(
            [\PHP_BINARY, ...$phpOptions, self::APP, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            [...\getenv(), 'APP_CACHE_DIR' => $this->dir . '/cache', 'WMB_OTEL_DIR' => $this->dir],
        );
        self::assertIsResource($process);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 40), 'The command did not finish');
        \proc_close($process);
    }
}

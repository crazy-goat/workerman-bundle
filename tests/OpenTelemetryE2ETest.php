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
    public function testEveryProcessSendsItsSpans(array $phpOptions): void
    {
        $this->command(['start', '-d'], $phpOptions);
        $this->waitForSpans('task', 'process');
        $this->waitForSentryLogs('task', 'failing', 'process');
        $worker = $this->requestPid();
        self::assertSame([], $this->spans("request $worker"), 'Nothing is sent before the worker stops');
        self::assertSame([], $this->spans('async '), 'The async process sends nothing while it runs');

        $this->command(['stop']);

        self::assertSame(["request $worker $worker"], $this->spans("request $worker"), $this->log());
        foreach (['consumer', 'async'] as $name) {
            self::assertNotSame([], $this->spans("$name "), "$name: " . $this->log());
        }

        self::assertSame(1, \preg_match('/pid:(\d+) \[Scheduler\] started/', $this->log(), $match));
        $scheduler = $match[1] ?? '';
        self::assertContains("boot $scheduler $scheduler", $this->spans("boot "), 'The scheduler sends its spans when it stops');

        $this->waitForSentryLogs('consumer', 'async', 'request');
        self::assertContains("boot $scheduler", $this->lines('sentry', 'boot '), 'The scheduler sends its Sentry logs when it stops');
        foreach ([...$this->lines('sentry', 'task '), ...$this->lines('sentry', 'failing ')] as $line) {
            $child = \substr($line, (int) \strrpos($line, ' ') + 1);
            self::assertNotContains("boot $child", $this->lines('sentry', 'boot '), 'A task child sends a Sentry log of the scheduler');
        }

        $all = $this->spans('');
        self::assertSame($all, \array_values(\array_unique($all)), 'No process sends a span two times');
        foreach ($all as $line) {
            [$name, $creator, $sender] = \explode(' ', $line);
            if ($creator !== $sender) {
                self::assertSame("boot $scheduler", "$name $creator", "Only a task child sends a span of its parent: $line");
            }
        }
    }

    public function testASlowExporterHoldsNeitherATaskNorAStop(): void
    {
        \touch($this->dir . '/slow');
        $this->command(['start', '-d']);
        $worker = $this->requestPid();

        self::assertTrue(Wait::until(
            fn(): bool => \substr_count($this->log(), 'sending the telemetry data took longer') >= 2
                && \substr_count($this->log(), 'Task "task" called') >= 4,
            40,
        ), 'The scheduler does not wait for the exporter: ' . $this->log());
        self::assertStringContainsString('task output', (string) \file_get_contents($this->dir . '/output'));

        $consumer = $this->dir . '/restart/' . \hash('sha256', 'messenger:0:async:0') . '.json';
        self::assertFileExists($consumer);

        $started = \microtime(true);
        $this->command(['stop', '-g']);

        self::assertLessThan(20, \microtime(true) - $started, $this->log());
        self::assertSame([], $this->spans(''));
        self::assertTrue(Wait::until(static fn(): bool => !\posix_kill($worker, 0), 5), $this->log());
        self::assertDoesNotMatchRegularExpression('/:' . $worker . '\] exit with status (?!' . \SIGALRM . '\b)/', $this->log());
        $events = (string) \file_get_contents($this->dir . '/events');
        self::assertStringContainsString("listener $worker\n", $events);
        self::assertStringContainsString("shutdown $worker\n", $events);
        self::assertStringContainsString("export $worker\n", $events);
        self::assertFileDoesNotExist($consumer, 'A healthy consumer resets its backoff before the send');
    }

    /**
     * @return list<string>
     */
    private function spans(string $prefix): array
    {
        return $this->lines('spans', $prefix);
    }

    private function waitForSentryLogs(string ...$names): void
    {
        foreach ($names as $name) {
            self::assertTrue(
                Wait::until(fn(): bool => $this->lines('sentry', "$name ") !== [], 20),
                "No Sentry log of $name: " . $this->log(),
            );
        }
    }

    /**
     * @return list<string>
     */
    private function lines(string $file, string $prefix): array
    {
        \clearstatcache();
        $lines = \is_file($this->dir . '/' . $file) ? \file($this->dir . '/' . $file, \FILE_IGNORE_NEW_LINES) ?: [] : [];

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
        $stops = $arguments[0] === 'stop';
        self::assertTrue(Wait::until(
            fn(): bool => !\proc_get_status($process)['running']
                || ($stops && \str_contains($this->log(), 'has been stopped')),
            40,
        ), 'The command did not finish: ' . $this->log());
        if (\proc_get_status($process)['running']) {
            \proc_terminate($process, \SIGKILL);
        }
        \proc_close($process);
    }
}

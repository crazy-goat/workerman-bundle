<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/920
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1009
 */
#[Group('e2e')]
final class WorkerLifecycleE2ETest extends TestCase
{
    private const APP = __DIR__ . '/Fixtures/worker_lifecycle_app.php';

    private string $dir = '';

    /** @var resource|null */
    private $pending;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/wmb920-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        if ($this->pending !== null) {
            $this->close($this->pending, 10);
            $this->pending = null;
        }

        if (\is_file($this->dir . '/workerman.pid')) {
            $this->command(['stop']);
        }

        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    public function testEventsAreSentOnceForEachWorker(): void
    {
        $this->start();
        $first = $this->requestPid();
        $this->requestPid();

        self::assertSame(["built $first", "started lifecycle 0 $first", "request $first", "request $first"], $this->events());

        $this->command(['reload']);
        $second = $this->waitForNewWorker($first);
        self::assertSame(
            ["stopping lifecycle 0 $first", "shutdown $first", "built $second", "started lifecycle 0 $second"],
            \array_slice($this->events(), 4, 4),
        );

        $this->command(['stop']);
        self::assertSame(["stopping lifecycle 0 $second", "shutdown $second"], \array_slice($this->events(), -2));
    }

    public function testMaxRequestsReloadSendsTheEvents(): void
    {
        $this->start();
        $first = $this->requestPid();
        for ($i = 0; $i < 3; ++$i) {
            $this->requestPid();
        }

        $second = $this->waitForNewWorker($first);

        self::assertContains("stopping lifecycle 0 $first", $this->events());
        self::assertContains("shutdown $first", $this->events());
        self::assertContains("started lifecycle 0 $second", $this->events());
    }

    public function testWarmServiceThatThrowsIsLoggedAndTheWorkerStays(): void
    {
        $this->start();
        $first = $this->requestPid();

        self::assertSame($first, $this->requestPid());
        self::assertStringContainsString('Warm-up of service "warm.broken" failed: RuntimeException: this service cannot be built', $this->log());
        self::assertContains("built $first", $this->events(), 'The services after the broken one are built');
    }

    public function testListenerThatThrowsIsLoggedAndTheWorkerStays(): void
    {
        \touch($this->dir . '/fail-listeners');
        $this->start();
        $first = $this->requestPid();

        self::assertSame($first, $this->requestPid());
        self::assertStringContainsString('RuntimeException: listener failed on started', $this->log());

        $this->command(['stop']);
        self::assertStringContainsString('RuntimeException: listener failed on stopping', $this->log());
        self::assertContains("shutdown $first", $this->events());
    }

    /**
     * @param list<string> $command
     */
    #[TestWith([['stop', '-g']])]
    #[TestWith([['reload', '-g']])]
    public function testARequestThatEndsAfterTheStopRunsBeforeTheStoppingEvent(array $command): void
    {
        $this->start();
        $connection = $this->connect();
        $first = $this->send($connection);
        \fwrite($connection, "GET /pid HTTP/1.1\r\n");
        $witness = $this->connect();
        $this->send($witness);

        $this->pending = $this->open($command);
        self::assertSame('', (string) \fread($witness, 8192), 'The stop must close the idle connection');
        self::assertNotContains("shutdown $first", $this->events());

        \fwrite($connection, "Host: x\r\n\r\n");
        self::assertStringEndsWith("\r\n\r\n$first", (string) \fread($connection, 8192));
        \fclose($connection);

        self::assertTrue(Wait::until(fn(): bool => \in_array("shutdown $first", $this->events(), true), 10));
        self::assertCount(1, \array_keys($this->events(), "started lifecycle 0 $first", true));
        self::assertCount(1, \array_keys($this->events(), "built $first", true));
    }

    private function start(): void
    {
        $output = $this->command(['start', '-d']);

        self::assertTrue(Wait::until(fn(): bool => \in_array('started', \array_map(
            static fn(string $line): string => \explode(' ', $line)[0],
            $this->events(),
        ), true), 15), 'The worker did not start: ' . $output . $this->log());
    }

    /**
     * @return list<string>
     */
    private function events(): array
    {
        \clearstatcache();

        return \is_file($this->dir . '/events') ? \file($this->dir . '/events', \FILE_IGNORE_NEW_LINES) ?: [] : [];
    }

    private function log(): string
    {
        return \is_file($this->dir . '/workerman.log') ? (string) \file_get_contents($this->dir . '/workerman.log') : '';
    }

    private function waitForNewWorker(int $old): int
    {
        $pid = 0;
        self::assertTrue(Wait::until(function () use ($old, &$pid): bool {
            foreach ($this->events() as $line) {
                if (\preg_match('/^started \S+ \d+ (\d+)$/', $line, $match) === 1 && (int) $match[1] !== $old) {
                    $pid = (int) $match[1];
                }
            }

            return $pid !== 0;
        }, 15), 'No new worker: ' . $this->log());

        return $pid;
    }

    private function requestPid(): int
    {
        $connection = $this->connect();
        $pid = $this->send($connection);
        \fclose($connection);

        return $pid;
    }

    /**
     * @return resource
     */
    private function connect()
    {
        $socket = false;
        Wait::until(function () use (&$socket): bool {
            $socket = @\stream_socket_client('unix://' . $this->dir . '/app.sock');

            return $socket !== false;
        }, 5);
        self::assertIsResource($socket);
        \stream_set_timeout($socket, 5);

        return $socket;
    }

    /**
     * @param resource $connection
     */
    private function send($connection): int
    {
        \fwrite($connection, "GET /pid HTTP/1.1\r\nHost: x\r\n\r\n");
        $response = '';
        while (\preg_match('/\r\n\r\n\d+$/', $response) !== 1) {
            $chunk = \fread($connection, 8192);
            self::assertNotFalse($chunk);
            self::assertNotSame('', $chunk, 'No response: ' . $response . $this->log());
            $response .= $chunk;
        }

        return (int) \substr($response, (int) \strrpos($response, "\r\n\r\n") + 4);
    }

    /**
     * @param list<string> $arguments
     * @return resource
     */
    private function open(array $arguments)
    {
        $output = $this->dir . '/command.log';
        $process = \proc_open(
            [\PHP_BINARY, self::APP, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            [...\getenv(), 'APP_CACHE_DIR' => $this->dir . '/cache', 'WMB_LIFECYCLE_DIR' => $this->dir],
        );
        self::assertIsResource($process);

        return $process;
    }

    /**
     * @param resource $process
     */
    private function close($process, int $seconds): bool
    {
        $ended = Wait::until(static fn(): bool => !\proc_get_status($process)['running'], $seconds);
        if (!$ended) {
            \proc_terminate($process, \SIGKILL);
        }
        \proc_close($process);

        return $ended;
    }

    /**
     * @param list<string> $arguments
     */
    private function command(array $arguments): string
    {
        self::assertTrue($this->close($this->open($arguments), 20), 'The command did not finish');

        return (string) \file_get_contents($this->dir . '/command.log');
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\Group;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1316
 */
#[Group('e2e')]
final class HardExecutionTimeE2ETest extends WorkerTimeTestCase
{
    public function testARequestThatPhpCannotInterruptLosesItsWorker(): void
    {
        $first = $this->start(['max_execution_time' => 1, 'hard_execution_time' => 2]);
        $started = microtime(true);

        $response = $this->exchange('/stuck?token=secret-value');

        self::assertSame('', $response, $this->log());
        self::assertGreaterThan(1.9, microtime(true) - $started);
        $this->waitForWorkers(2);
        self::assertStringContainsString(
            "hard_execution_time of 2 s exceeded by GET /stuck; [Server] time (pid {$first}) gets SIGKILL.",
            $this->log(),
        );
        self::assertStringNotContainsString('secret-value', $this->log());
        self::assertStringNotContainsString("\r\n\r\n$first", $this->exchange('/pid'));
        self::assertSame('', $this->exchange('/stuck'), 'The new worker is watched too');
        $this->waitForWorkers(3);
        self::assertSame([], glob($this->dir . '/workerman.shared-*'));
    }

    public function testRequestsThatAreShorterThanTheLimitKeepTheWorker(): void
    {
        $first = $this->start(['hard_execution_time' => 2]);
        $until = microtime(true) + 3.5;
        while (microtime(true) < $until) {
            self::assertStringContainsString("\r\n\r\n$first", $this->exchange('/pid?ms=900'));
        }

        self::assertSame([$first], $this->workers());
        self::assertStringNotContainsString('hard_execution_time', $this->log());
    }

    public function testAnIdleWorkerStaysWhileTheMasterKillsAStuckOne(): void
    {
        $this->start(['hard_execution_time' => 1, 'processes' => 2]);
        $this->waitForWorkers(2);
        $workers = $this->workers();
        $served = (int) explode("\r\n\r\n", $this->exchange('/pid'))[1];
        self::assertContains($served, $workers);

        self::assertSame('', $this->exchange('/stuck'), $this->log());

        $this->waitForWorkers(3);
        self::assertSame(1, substr_count($this->log(), 'gets SIGKILL'));
        self::assertCount(1, array_filter($workers, static fn(int $pid): bool => posix_kill($pid, 0)));
    }

    public function testTheLimitActsAfterAReload(): void
    {
        $this->start(['hard_execution_time' => 1]);
        $this->command(['reload']);
        $this->waitForWorkers(2);

        self::assertSame('', $this->exchange('/stuck'), $this->log());
        $this->waitForWorkers(3);
    }

    public function testAGracefulReloadEndsBehindAStuckRequest(): void
    {
        $this->start(['hard_execution_time' => 2]);
        $socket = $this->connect();
        \fwrite($socket, "GET /stuck HTTP/1.1\r\nHost: x\r\n\r\n");

        $this->command(['reload', '-g']);

        $this->waitForWorkers(2);
        self::assertSame('', (string) \stream_get_contents($socket));
        self::assertStringContainsString('hard_execution_time of 2 s exceeded by GET /stuck;', $this->log());
        \fclose($socket);
    }

    public function testRootMasterWatchesAWorkerOfAnotherUser(): void
    {
        if (\posix_getuid() !== 0) {
            self::markTestSkipped('Needs root.');
        }

        \chmod($this->dir, 0777);
        $owner = \posix_getpwuid((int) \fileowner(__DIR__));
        $user = \is_array($owner) && $owner['uid'] !== 0 ? $owner['name'] : 'nobody';
        $first = $this->start(['hard_execution_time' => 1, 'user' => $user]);

        self::assertStringContainsString("\r\n\r\n$first", $this->exchange('/pid?ms=300'));
        self::assertSame('', $this->exchange('/stuck'), $this->log());
        $this->waitForWorkers(2);
        self::assertStringContainsString("(pid {$first}) gets SIGKILL.", $this->log());
    }

    public function testTheOptionIsOffByDefault(): void
    {
        $this->start([]);
        $socket = $this->connect();
        \fwrite($socket, "GET /stuck HTTP/1.1\r\nHost: x\r\n\r\n");
        $read = [$socket];
        $write = $except = null;

        self::assertSame(0, \stream_select($read, $write, $except, 3));
        self::assertCount(1, $this->workers());
        \fclose($socket);
    }
}

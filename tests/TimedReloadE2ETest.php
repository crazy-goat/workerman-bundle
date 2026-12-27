<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\Group;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1008
 */
#[Group('e2e')]
final class TimedReloadE2ETest extends WorkerTimeTestCase
{
    public function testTtlReloadsAWorkerWithoutRequests(): void
    {
        $this->start(['reload_strategy' => ['ttl' => ['active' => true, 'seconds' => 2]]]);

        $this->waitForWorkers(2);

        self::assertNotSame($this->workers()[0], $this->workers()[1]);
        self::assertStringContainsString('reloads, ttl is over', $this->log());
    }

    public function testRunningRequestGetsItsResponseBeforeTheTtlReload(): void
    {
        $first = $this->start(['reload_strategy' => ['ttl' => ['active' => true, 'seconds' => 1]]]);

        $response = $this->exchange('/pid?ms=2500');

        self::assertStringStartsWith('HTTP/1.1 200 ', $response);
        $this->waitForWorkers(2);
        self::assertStringEndsWith("\r\n\r\n$first", $response);
    }

    public function testIdleTtlWaitsForAFirstRequest(): void
    {
        $first = $this->start(['reload_strategy' => [
            'idle_ttl' => ['active' => true, 'seconds' => '%env(int:WMB_TEST_ONE_SECOND)%'],
        ]]);
        \usleep(3_500_000);
        self::assertSame([$first], $this->workers());

        self::assertStringEndsWith("\r\n\r\n$first", $this->exchange('/pid'));

        $this->waitForWorkers(2);
        self::assertStringContainsString('reloads, idle_ttl is over', $this->log());
    }
}

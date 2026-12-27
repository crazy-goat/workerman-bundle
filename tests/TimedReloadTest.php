<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Reboot\TimedReload;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Workerman\Connection\TcpConnection;
use Workerman\Worker;

final class TimedReloadTest extends TestCase
{
    private float $now = 1000.0;

    private int $reloads = 0;

    private string $logFile = '';

    private bool $daemonize = false;

    protected function setUp(): void
    {
        [$this->logFile, $this->daemonize] = [Worker::$logFile, Worker::$daemonize];
        Worker::$logFile = '/dev/null';
        Worker::$daemonize = true;
    }

    protected function tearDown(): void
    {
        [Worker::$logFile, Worker::$daemonize] = [$this->logFile, $this->daemonize];
    }

    public function testWorkersWithJitterReloadAtDifferentTimesAndOnlyOnce(): void
    {
        $times = [];
        foreach ([1, 2, 3] as $seed) {
            $this->now = 1000.0;
            $timedReload = $this->timedReload(ttl: 100, jitter: 50, seed: $seed);
            $timedReload->start();
            $worker = new Worker();

            while ($this->reloads < $seed && $this->now < 1200.0) {
                ++$this->now;
                $timedReload->check($worker);
            }
            $times[] = $this->now - 1000.0;
            $timedReload->check($worker);

            self::assertSame($seed, $this->reloads, 'A worker that reloads is not reloaded again');
        }

        self::assertGreaterThan(1, \count(\array_unique($times)), \implode(', ', $times));
        self::assertGreaterThanOrEqual(100.0, \min($times));
        self::assertLessThanOrEqual(150.0, \max($times), 'The jitter does not add up');
    }

    public function testNoReloadWhileAResponseIsUnfinished(): void
    {
        $timedReload = $this->timedReload(ttl: 10, idleTtl: 5);
        $timedReload->start();
        $timedReload->wrap(static function (): void {
        })();
        $connection = $this->createStub(TcpConnection::class);
        $connection->method('getSendBufferQueueSize')->willReturnOnConsecutiveCalls(10, 0, 0);
        $worker = new Worker();
        $worker->connections = [$connection];

        $this->now += 20;
        $timedReload->check($worker);
        self::assertSame(0, $this->reloads);

        $timedReload->check($worker);
        self::assertSame(1, $this->reloads);
    }

    public function testAFailedReloadIsTriedAgainAfterAPause(): void
    {
        $attempts = 0;
        $timedReload = new TimedReload(1, now: fn(): float => $this->now, reload: static function () use (&$attempts): bool {
            ++$attempts;

            return false;
        });
        $timedReload->start();
        $worker = new Worker();

        for ($second = 0; $second < 60; ++$second) {
            ++$this->now;
            $timedReload->check($worker);
        }
        self::assertSame(1, $attempts);

        ++$this->now;
        $timedReload->check($worker);
        self::assertSame(2, $attempts);
    }

    public function testIdleTimeStartsAtTheLastRequest(): void
    {
        $timedReload = $this->timedReload(idleTtl: 5);
        $timedReload->start();
        $handler = $timedReload->wrap(static function (): void {
        });
        $worker = new Worker();

        $this->now += 100;
        $timedReload->check($worker);
        self::assertSame(0, $this->reloads, 'A worker without a request stays');

        $handler();
        $this->now += 4;
        $timedReload->check($worker);
        $handler();
        $this->now += 4;
        $timedReload->check($worker);
        self::assertSame(0, $this->reloads);

        ++$this->now;
        $timedReload->check($worker);
        self::assertSame(1, $this->reloads);
    }

    #[TestWith([0, 0, null, 'ttl.seconds'])]
    #[TestWith([1, -1, null, 'ttl.jitter'])]
    #[TestWith([null, 0, 0, 'idle_ttl.seconds'])]
    public function testRefusesAWrongValue(?int $ttl, int $jitter, ?int $idleTtl, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new TimedReload($ttl, $jitter, $idleTtl);
    }

    private function timedReload(?int $ttl = null, int $jitter = 0, ?int $idleTtl = null, int $seed = 1): TimedReload
    {
        return new TimedReload(
            $ttl,
            $jitter,
            $idleTtl,
            new Randomizer(new Mt19937($seed)),
            fn(): float => $this->now,
            function (): bool {
                ++$this->reloads;

                return true;
            },
        );
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Worker\ExecutionTimeLimit;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\TcpConnection;
use Workerman\Worker;

final class ExecutionTimeLimitTest extends TestCase
{
    protected function tearDown(): void
    {
        \pcntl_alarm(0);
        \pcntl_signal(SIGALRM, SIG_DFL);
        \pcntl_signal(SIGUSR1, SIG_DFL);
    }

    #[TestWith([null])]
    #[TestWith([0])]
    public function testNoLimitByDefault(mixed $seconds): void
    {
        self::assertNull(ExecutionTimeLimit::fromConfig($seconds, 'web'));
    }

    #[TestWith([-1])]
    #[TestWith(['10'])]
    public function testRefusesAWrongValue(mixed $seconds): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "max_execution_time" option of the server "web"');

        ExecutionTimeLimit::fromConfig($seconds, 'web');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheAlarmIsClearedAfterTheHandler(bool $throws): void
    {
        $async = \pcntl_async_signals();
        $remaining = null;
        $handler = function () use ($throws, &$remaining): void {
            $remaining = \pcntl_alarm(30);
            if ($throws) {
                throw new \LogicException('from the handler');
            }
        };

        try {
            $this->call($handler);
        } catch (\LogicException) {
        }

        self::assertGreaterThan(0, $remaining, 'The alarm is set while the handler runs');
        self::assertSame(0, \pcntl_alarm(0));
        self::assertSame($async, \pcntl_async_signals());
    }

    public function testASignalOfWorkermanWaitsForTheEndOfTheRequest(): void
    {
        $calls = [];
        \pcntl_signal(SIGUSR1, function () use (&$calls): void {
            $calls[] = 'signal';
        });

        $this->call(function () use (&$calls): void {
            \posix_kill(\posix_getpid(), SIGUSR1);
            \usleep(1000);
            $calls[] = 'end of request';
        });
        \pcntl_signal_dispatch();

        self::assertSame(['end of request', 'signal'], $calls);
    }

    private function call(\Closure $handler): void
    {
        $limit = ExecutionTimeLimit::fromConfig(60, 'web');
        self::assertNotNull($limit);
        $wrapped = $limit->wrap($handler, new Worker(), static function (): void {
        });

        $wrapped($this->createStub(TcpConnection::class), new Request("GET / HTTP/1.1\r\nHost: x\r\n\r\n"));
    }
}

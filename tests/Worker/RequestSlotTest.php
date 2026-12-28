<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Worker\RequestSlot;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\TcpConnection;

final class RequestSlotTest extends TestCase
{
    public function testTwoRequestsInFibersNeverAddUpTheirTimes(): void
    {
        $slot = RequestSlot::create(__DIR__);
        self::assertInstanceOf(RequestSlot::class, $slot);
        $handler = $slot->wrap(static function (): void {
            \Fiber::suspend();
        });
        $connection = $this->createMock(TcpConnection::class);
        $request = new Request("GET /a HTTP/1.1\r\nHost: x\r\n\r\n");
        $first = new \Fiber($handler);
        $second = new \Fiber($handler);
        $third = new \Fiber($handler);

        $first->start($connection, $request);
        self::assertSame([1, 'GET /a'], $slot->read());
        $second->start($connection, $request);
        self::assertSame(2, $slot->read()[0], 'A new number starts the time of the master again');
        $first->resume();
        self::assertSame(0, $slot->read()[0], 'The second request still runs: the check misses it');
        $third->start($connection, $request);
        self::assertSame(3, $slot->read()[0], 'A number never comes back');
        $second->resume();
        $third->resume();

        self::assertSame(0, $slot->read()[0]);
        $slot->closeReader();
        $slot->closeWriter();
    }
}

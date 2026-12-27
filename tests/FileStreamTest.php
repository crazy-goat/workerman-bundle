<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Http\FileStream;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\TcpConnection;

/**
 * @see \CrazyGoat\WorkermanBundle\Http\FileStream
 */
final class FileStreamTest extends TestCase
{
    public function testACloseOverTlsThatWaitsForTheBufferKeepsTheDrainCallback(): void
    {
        $calls = 0;
        $connection = $this->createMock(TcpConnection::class);
        $connection->transport = 'ssl';
        $connection->method('getStatus')->willReturn(TcpConnection::STATUS_ESTABLISHED);
        $connection->method('getSendBufferQueueSize')->willReturnOnConsecutiveCalls(10, 10);
        $connection->expects(self::never())->method('end');
        $connection->onBufferDrain = static function () use (&$calls): void {
            ++$calls;
        };

        FileStream::closeInStages($connection);
        self::assertIsCallable($connection->onBufferDrain);
        ($connection->onBufferDrain)($connection);

        self::assertSame(1, $calls);
    }
}

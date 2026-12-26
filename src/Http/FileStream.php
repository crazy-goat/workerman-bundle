<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http;

use Workerman\Connection\TcpConnection;

/**
 * @internal
 */
final class FileStream
{
    public static function track(TcpConnection $connection): void
    {
        if (!self::isSending($connection)) {
            return;
        }

        if ($connection->onBufferDrain === null) {
            self::end($connection);

            return;
        }

        $connection->onBufferDrain = self::follow($connection->onBufferDrain);
    }

    public static function closeAfter(TcpConnection $connection): void
    {
        if ($connection->getStatus() !== TcpConnection::STATUS_ESTABLISHED
            || !$connection->context instanceof \stdClass
            || !self::isSending($connection)
        ) {
            $connection->close();

            return;
        }

        $connection->context->closeAfterStream = true;
        $connection->pauseRecv();
    }

    private static function isSending(TcpConnection $connection): bool
    {
        return ($connection->context->streamSending ?? false) === true;
    }

    private static function follow(callable $send): \Closure
    {
        return static function (TcpConnection $connection) use ($send): void {
            $connection->onBufferDrain = $send;
            $send($connection);

            if ($connection->onBufferDrain === $send) {
                $connection->onBufferDrain = self::follow($send);

                return;
            }

            self::end($connection);
        };
    }

    private static function end(TcpConnection $connection): void
    {
        if (!$connection->context instanceof \stdClass) {
            return;
        }

        $connection->context->streamSending = false;

        if (($connection->context->closeAfterStream ?? false) !== true) {
            return;
        }

        if ($connection->getSendBufferQueueSize() === 0) {
            $connection->close();

            return;
        }

        $connection->onBufferDrain = static function (TcpConnection $connection): void {
            $connection->close();
        };
    }
}

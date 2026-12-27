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
        if (!$connection->context instanceof \stdClass) {
            return;
        }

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
        if ($connection->getStatus() !== TcpConnection::STATUS_ESTABLISHED || !$connection->context instanceof \stdClass) {
            $connection->close();

            return;
        }

        if (!self::closeAtTheEnd($connection)) {
            self::closeInStages($connection);
        }
    }

    public static function closeAtTheEnd(TcpConnection $connection): bool
    {
        if (!$connection->context instanceof \stdClass) {
            return false;
        }

        $connection->context->closeAfterStream = true;
        if (!self::isSending($connection)) {
            return false;
        }

        $connection->pauseRecv();

        return true;
    }

    public static function closeInStages(TcpConnection $connection): void
    {
        if ($connection->transport === 'ssl' && $connection->getStatus() === TcpConnection::STATUS_ESTABLISHED) {
            if ($connection->getSendBufferQueueSize() > 0) {
                self::closeWhenSent($connection);

                return;
            }

            @stream_socket_enable_crypto($connection->getSocket(), false);
        }

        $connection->end();
        $connection->resumeRecv();
    }

    private static function closeWhenSent(TcpConnection $connection): void
    {
        $connection->pauseRecv();
        $previous = $connection->onBufferDrain;
        $connection->onBufferDrain = static function (TcpConnection $connection) use ($previous): void {
            $connection->onBufferDrain = $previous;
            if (\is_callable($previous)) {
                $previous($connection);
            }
            self::closeInStages($connection);
        };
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

        if (($connection->context->closeAfterStream ?? false) === true) {
            self::closeInStages($connection);
        }
    }
}

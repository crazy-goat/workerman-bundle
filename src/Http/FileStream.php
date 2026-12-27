<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http;

use CrazyGoat\WorkermanBundle\Handover\Handover;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Response;

/**
 * @internal
 */
final class FileStream
{
    public static function track(TcpConnection $connection, Response $response): void
    {
        if (!$connection->context instanceof \stdClass) {
            return;
        }

        $connection->context->sentFile = $response->file !== null;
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
            || (($connection->context->sentFile ?? false) !== true && !Handover::isDraining())
        ) {
            $connection->close();

            return;
        }

        $connection->context->closeAfterStream = true;
        if (self::isSending($connection)) {
            $connection->pauseRecv();

            return;
        }

        self::closeInStages($connection);
    }

    public static function closeInStages(TcpConnection $connection): void
    {
        $connection->end();
        $connection->resumeRecv();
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

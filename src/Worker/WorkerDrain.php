<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Handover\Handover;
use CrazyGoat\WorkermanBundle\Http\FileStream;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;
use Workerman\Worker;

/**
 * @internal
 * @see docs/deployment.md#connections-at-a-graceful-stop-or-reload
 */
final class WorkerDrain
{
    private const CHECK_INTERVAL = 0.1;

    private const FIRST_REQUEST_SECONDS = 1.0;

    private const FIRST_REQUEST_SECONDS_AT_A_FAST_RELOAD = 0.5;

    private const LINGER_SECONDS = 0.5;

    private static float $firstRequestSeconds = self::FIRST_REQUEST_SECONDS;

    public static function attach(Worker $worker): void
    {
        $previous = $worker->onWorkerStop;
        $worker->onWorkerStop = static function (Worker $worker) use ($previous): void {
            if (Worker::getGracefulStop()) {
                self::closeIdleConnections($worker);
            }

            if ($previous !== null) {
                $previous($worker);
            }
        };
    }

    public static function acceptQueuedBeforeReload(Worker $worker): void
    {
        if (!$worker->reusePort || \PHP_OS_FAMILY !== 'Linux') {
            return;
        }

        $open = $worker->connections;
        Handover::drain([$worker]);
        $worker->unlisten();

        if (Worker::getGracefulStop() || !self::closeAllWithoutRequest($worker, $open)) {
            return;
        }
        unset($open);

        self::$firstRequestSeconds = self::FIRST_REQUEST_SECONDS_AT_A_FAST_RELOAD;
        MasterWorker::stopGracefully();
    }

    public static function releaseClosed(TcpConnection $connection): void
    {
        (function (): void {
            if ($this->endLingerTimerId !== 0) {
                Timer::del($this->endLingerTimerId);
                $this->endLingerTimerId = 0;
            }
        })->call($connection);
    }

    /**
     * @param array<mixed> $open
     */
    private static function closeAllWithoutRequest(Worker $worker, array $open): bool
    {
        $unanswered = array_diff_key($worker->connections, $open);
        foreach ($open as $id => $connection) {
            if ($connection instanceof TcpConnection && self::hasUnreadData($connection)) {
                $unanswered[$id] = $connection;
            }
        }
        if ($unanswered === []) {
            return false;
        }

        foreach (array_diff_key($open, $unanswered) as $connection) {
            if ($connection instanceof TcpConnection && $connection->getRecvBufferQueueSize() === 0) {
                $connection->close();
            }
        }

        return true;
    }

    private static function closeIdleConnections(Worker $worker): void
    {
        Handover::startDraining();

        $firstRequestUntil = hrtime(true) + (int) (self::$firstRequestSeconds * 1_000_000_000);
        Timer::add(self::CHECK_INTERVAL, static function () use ($worker, $firstRequestUntil): void {
            $isFirstRequestOver = hrtime(true) >= $firstRequestUntil;
            foreach ($worker->connections as $connection) {
                if ($connection instanceof TcpConnection
                    && self::isIdle($connection)
                    && ($isFirstRequestOver || ($connection->context->requestCompleted ?? false) === true)
                ) {
                    $connection->lingerTimeout = self::LINGER_SECONDS;
                    FileStream::closeInStages($connection);
                }
            }
        });
    }

    private static function isIdle(TcpConnection $connection): bool
    {
        if ($connection->getStatus() !== TcpConnection::STATUS_ESTABLISHED
            || ($connection->context->streamSending ?? false) === true
            || $connection->getSendBufferQueueSize() > 0
            || $connection->getRecvBufferQueueSize() > 0
        ) {
            return false;
        }

        return !self::hasUnreadData($connection);
    }

    private static function hasUnreadData(TcpConnection $connection): bool
    {
        $read = [$connection->getSocket()];
        $write = $except = null;

        return @stream_select($read, $write, $except, 0) === 1;
    }
}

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

    private const EXIT_BEFORE_KILL_SECONDS = 0.5;

    private const END_CHECK_INTERVAL = 0.01;

    private static float $firstRequestSeconds = self::FIRST_REQUEST_SECONDS;

    private static bool $finishing = false;

    /**
     * @var array<int, true>
     */
    private static array $queuedIds = [];

    private static ?Worker $worker = null;

    private static ?\Closure $whenDrained = null;

    private static float $endAt = \INF;

    public static function attach(Worker $worker): void
    {
        self::$worker = $worker;
        $previous = $worker->onWorkerStop;
        $worker->onWorkerStop = static function (Worker $worker) use ($previous): void {
            if (!Worker::getGracefulStop()) {
                self::finishWhatArrived($worker);
            }

            if (Worker::getGracefulStop()) {
                self::closeIdleConnections($worker);
            }

            if ($previous !== null) {
                self::runWhenDrained($worker, $previous);
            }
        };
    }

    public static function endBeforeKill(float $killAfter): void
    {
        $worker = self::$worker;
        $seconds = max(0.1, $killAfter - self::EXIT_BEFORE_KILL_SECONDS);
        $endAt = microtime(true) + $seconds;
        if (!$worker instanceof Worker || $endAt >= self::$endAt) {
            return;
        }

        self::$endAt = $endAt;
        Timer::add($seconds, static function () use ($worker): void {
            foreach ($worker->connections as $connection) {
                if ($connection instanceof TcpConnection) {
                    $connection->destroy();
                }
            }
            self::runPending();
            MasterWorker::stopAtOnce();
        }, [], false);
    }

    public static function acceptQueuedBeforeReload(Worker $worker): void
    {
        if (!$worker->reusePort || \PHP_OS_FAMILY !== 'Linux') {
            return;
        }

        $open = $worker->connections;
        Handover::drain([$worker]);
        $worker->unlisten();
        self::$queuedIds = array_fill_keys(array_keys(array_diff_key($worker->connections, $open)), true);
    }

    public static function isFinishing(): bool
    {
        return self::$finishing;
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

    private static function finishWhatArrived(Worker $worker): void
    {
        $unfinished = array_intersect_key($worker->connections, self::$queuedIds);
        foreach ($worker->connections as $id => $connection) {
            if ($connection instanceof TcpConnection && self::isUnfinished($connection)) {
                $unfinished[$id] = $connection;
            }
        }
        if ($unfinished === []) {
            return;
        }

        foreach (array_diff_key($worker->connections, $unfinished) as $connection) {
            if ($connection instanceof TcpConnection) {
                $connection->close();
            }
        }

        self::$finishing = true;
        self::$firstRequestSeconds = self::FIRST_REQUEST_SECONDS_AT_A_FAST_RELOAD;
        MasterWorker::stopGracefully();
        self::endBeforeKill(MasterWorker::stopTimeout());
    }

    private static function runWhenDrained(Worker $worker, callable $stop): void
    {
        if (!Worker::getGracefulStop() || $worker->connections === []) {
            $stop($worker);

            return;
        }

        $pid = getmypid();
        self::$whenDrained = static function () use ($worker, $stop, $pid): void {
            if (getmypid() === $pid) {
                $stop($worker);
            }
        };
        register_shutdown_function(self::runPending(...));

        $timer = 0;
        $timer = Timer::add(self::END_CHECK_INTERVAL, static function () use ($worker, &$timer): void {
            if ($worker->connections === []) {
                Timer::del($timer);
                self::runPending();
            }
        });
    }

    private static function runPending(): void
    {
        $pending = self::$whenDrained;
        self::$whenDrained = null;
        if ($pending instanceof \Closure) {
            $pending();
        }
    }

    private static function isUnfinished(TcpConnection $connection): bool
    {
        return $connection->getRecvBufferQueueSize() > 0
            || $connection->getSendBufferQueueSize() > 0
            || ($connection->context->streamSending ?? false) === true
            || self::hasUnreadData($connection);
    }

    private static function closeIdleConnections(Worker $worker): void
    {
        Handover::startDraining();

        $window = (int) (self::$firstRequestSeconds * 1_000_000_000);
        $firstRequestUntil = hrtime(true) + $window;
        Timer::add(self::CHECK_INTERVAL, static function () use ($worker, $window, $firstRequestUntil): void {
            if (self::$finishing && $worker->connections === []) {
                MasterWorker::stopAtOnce();
            }

            foreach ($worker->connections as $connection) {
                if (!$connection instanceof TcpConnection || !$connection->context instanceof \stdClass) {
                    continue;
                }

                if (!self::$finishing && self::isHandshaking($connection)) {
                    $connection->context->firstRequestUntil = hrtime(true) + $window;
                } else {
                    self::closeIfIdle($connection, $connection->context, $firstRequestUntil);
                }
            }
        });
    }

    private static function closeIfIdle(TcpConnection $connection, \stdClass $context, int $firstRequestUntil): void
    {
        $isUsed = ($context->requestCompleted ?? false) === true;
        if (!$isUsed && hrtime(true) < ($context->firstRequestUntil ?? $firstRequestUntil)) {
            return;
        }

        if (!self::isIdle($connection)) {
            return;
        }

        $connection->lingerTimeout = $isUsed ? self::LINGER_SECONDS : 0.0;
        FileStream::closeInStages($connection);
    }

    private static function isHandshaking(TcpConnection $connection): bool
    {
        return $connection->transport === 'ssl'
            && (fn(): bool => $this->sslHandshakeCompleted !== true)->call($connection);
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

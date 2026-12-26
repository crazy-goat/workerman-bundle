<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Supervisor;

use CrazyGoat\WorkermanBundle\Util\ProcessTerminator;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;
use Workerman\Worker;

/**
 * @internal
 * @see docs/supervisor.md#processes-on-the-event-loop
 */
final class EventLoopProcess
{
    private const EXCEPTION_EXIT_CODE = 250;

    /**
     * @param \Closure(\Throwable): void $report
     */
    public static function attach(Worker $worker, \Closure $report, ?bool $hardExit = null): void
    {
        $report = static function (\Throwable $error) use ($report): void {
            try {
                $report($error);
            } catch (\Throwable $listenerError) {
                Worker::log((string) $listenerError);
            }
        };
        $onStop = $worker->onWorkerStop;
        $stopping = false;
        $worker->onWorkerStop = static function (Worker $worker) use ($onStop, $report, $hardExit, &$stopping): void {
            $error = self::exceptionThatStops();
            if ($error instanceof \Throwable) {
                $report($error);
            }

            if ($stopping) {
                return;
            }
            $stopping = true;

            try {
                if ($onStop !== null) {
                    $onStop($worker);
                }
            } catch (\Throwable $e) {
                $report($e);
            }

            self::release();

            if ($error instanceof \Throwable) {
                ProcessTerminator::terminate(self::EXCEPTION_EXIT_CODE, $hardExit);
            }
        };
    }

    private static function exceptionThatStops(): ?\Throwable
    {
        foreach (debug_backtrace(0) as $frame) {
            if ($frame['function'] !== 'stopAll' || ($frame['class'] ?? null) !== Worker::class) {
                continue;
            }

            $error = $frame['args'][1] ?? null;

            return ($frame['args'][0] ?? null) === self::EXCEPTION_EXIT_CODE && $error instanceof \Throwable ? $error : null;
        }

        return null;
    }

    private static function release(): void
    {
        foreach (TcpConnection::$connections as $connection) {
            $connection->close();
        }
        Timer::delAll();

        if (!Worker::getGracefulStop()) {
            return;
        }

        Timer::add(0.01, static function (): void {
            foreach (TcpConnection::$connections as $connection) {
                if ($connection->getStatus() === TcpConnection::STATUS_CLOSING) {
                    return;
                }
            }

            Worker::$globalEvent?->stop();
            ProcessTerminator::terminate(0);
        });
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Handover;

use CrazyGoat\WorkermanBundle\Util\ProcFileReader;
use CrazyGoat\WorkermanBundle\Util\ProcStatParser;
use Workerman\Worker;

/**
 * @internal
 */
final class Handover
{
    private const DRAIN_SECONDS = 0.5;

    /** @var resource|null */
    private static $channel;

    private static int $predecessorPid = 0;

    private static int $predecessorStartTime = 0;

    private static int $coordinatorPid = 0;

    private static bool $draining = false;

    /**
     * @param resource $channel
     */
    public static function becomeSuccessor(mixed $channel, int $predecessorPid, int $predecessorStartTime, int $coordinatorPid): void
    {
        self::$channel = $channel;
        self::$predecessorPid = $predecessorPid;
        self::$predecessorStartTime = $predecessorStartTime;
        self::$coordinatorPid = $coordinatorPid;
    }

    public static function isSuccessor(): bool
    {
        return self::$channel !== null;
    }

    /**
     * @return resource|null
     */
    public static function channel(): mixed
    {
        return self::$channel;
    }

    public static function coordinatorPid(): int
    {
        return self::$coordinatorPid;
    }

    public static function report(string $message): void
    {
        if (self::$channel !== null) {
            @fwrite(self::$channel, str_replace(["\r", "\n"], ' ', $message) . "\n");
        }
    }

    public static function isDraining(): bool
    {
        return self::$draining;
    }

    /**
     * @param Worker[] $workers
     */
    public static function drain(array $workers): void
    {
        self::$draining = true;
        foreach ($workers as $worker) {
            $socket = $worker->getMainSocket();
            $until = microtime(true) + self::DRAIN_SECONDS;
            while (\is_resource($socket) && microtime(true) < $until) {
                $read = [$socket];
                $write = $except = null;
                if (!@stream_select($read, $write, $except, 0)) {
                    break;
                }

                $before = \count($worker->connections);
                $worker->acceptTcpConnection($socket);
                if (\count($worker->connections) === $before) {
                    break;
                }
            }
        }
    }

    public static function holdBackgroundWorkers(): void
    {
        foreach (Worker::getAllWorkers() as $worker) {
            $start = $worker->onWorkerStart;
            if ($worker instanceof HandoverWorker || $start === null) {
                continue;
            }

            $worker->onWorkerStart = static function (Worker $worker) use ($start): void {
                while (self::isPredecessorAlive()) {
                    usleep(100_000);
                    pcntl_signal_dispatch();
                }

                if (Worker::getStatus() !== Worker::STATUS_SHUTDOWN) {
                    $start($worker);
                }
            };
        }
    }

    private static function isPredecessorAlive(): bool
    {
        $stat = ProcFileReader::read('/proc/' . self::$predecessorPid . '/stat');
        $fields = $stat === null ? null : ProcStatParser::splitFields($stat);

        return $fields !== null
            && ($fields[0] ?? 'Z') !== 'Z'
            && (int) ($fields[19] ?? 0) === self::$predecessorStartTime;
    }
}

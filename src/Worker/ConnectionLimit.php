<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use Workerman\Connection\TcpConnection;
use Workerman\Worker;

/**
 * @internal
 */
final readonly class ConnectionLimit
{
    public const RECHECK_INTERVAL = 1;

    private function __construct(private Worker $worker, private int $max)
    {
    }

    public static function fromConfig(Worker $worker, mixed $max, string $serverName): ?self
    {
        $max = self::maxFromConfig($max, $serverName);

        return $max === null ? null : new self($worker, $max);
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function maxFromConfig(mixed $max, string $serverName): ?int
    {
        if ($max === null) {
            return null;
        }

        if (!\is_int($max) || $max < 1) {
            throw new \InvalidArgumentException(sprintf(
                'The "max_connections" option of the server "%s" must be a positive integer or null, got %s.',
                $serverName,
                var_export($max, true),
            ));
        }

        return $max;
    }

    public function connectionOpened(): void
    {
        if (\count($this->worker->connections) >= $this->max) {
            $this->worker->pauseAccept();
        }
    }

    public function connectionClosed(TcpConnection $connection): void
    {
        $this->resumeBelowLimit(\count($this->worker->connections) - (int) isset($this->worker->connections[$connection->id]));
    }

    public function recheck(): void
    {
        $this->resumeBelowLimit(\count($this->worker->connections));
    }

    private function resumeBelowLimit(int $open): void
    {
        if ($open < $this->max) {
            $this->worker->resumeAccept();
        }
    }
}

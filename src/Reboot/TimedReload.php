<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Reboot;

use CrazyGoat\WorkermanBundle\Metrics\WorkerMetrics;
use CrazyGoat\WorkermanBundle\Utils;
use Psr\Container\ContainerInterface;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;
use Workerman\Worker;

/**
 * @internal
 * @see docs/reload-strategies.md#ttl
 */
final class TimedReload
{
    public const SERVICE_ID = 'workerman.timed_reload';

    private const CHECK_INTERVAL = 1.0;

    private const RETRY_SECONDS = 60.0;

    private ?float $deadline = null;

    private ?float $lastRequestAt = null;

    private bool $reloading = false;

    private float $retryAt = 0.0;

    /** @var \Closure(): float */
    private readonly \Closure $now;

    /** @var \Closure(): bool */
    private readonly \Closure $reload;

    /**
     * @param (\Closure(): float)|null $now
     * @param (\Closure(): bool)|null  $reload
     */
    public function __construct(
        private readonly ?int $ttl,
        private readonly int $jitter = 0,
        private readonly ?int $idleTtl = null,
        private readonly \Random\Randomizer $randomizer = new \Random\Randomizer(),
        ?\Closure $now = null,
        ?\Closure $reload = null,
    ) {
        if ($ttl !== null && $ttl < 1) {
            throw new \InvalidArgumentException(sprintf('ttl.seconds must be at least 1, got %d.', $ttl));
        }
        if ($jitter < 0) {
            throw new \InvalidArgumentException(sprintf('ttl.jitter must be at least 0, got %d.', $jitter));
        }
        if ($idleTtl !== null && $idleTtl < 1) {
            throw new \InvalidArgumentException(sprintf('idle_ttl.seconds must be at least 1, got %d.', $idleTtl));
        }

        $this->now = $now ?? static fn(): float => hrtime(true) / 1e9;
        $this->reload = $reload ?? Utils::reload(...);
    }

    public static function attach(ContainerInterface $container, Worker $worker, callable $handler): callable
    {
        if (!$container->has(self::SERVICE_ID)) {
            return $handler;
        }

        $timedReload = $container->get(self::SERVICE_ID);
        \assert($timedReload instanceof self);

        $timedReload->start();
        Timer::add(self::CHECK_INTERVAL, static function () use ($timedReload, $worker): void {
            $timedReload->check($worker);
        });

        return $timedReload->wrap($handler);
    }

    public function start(): void
    {
        if ($this->ttl !== null) {
            $this->deadline = ($this->now)() + $this->ttl + $this->randomizer->getInt(0, $this->jitter);
        }
    }

    public function wrap(callable $handler): callable
    {
        if ($this->idleTtl === null) {
            return $handler;
        }

        return function (mixed ...$arguments) use ($handler): void {
            try {
                $handler(...$arguments);
            } finally {
                $this->lastRequestAt = ($this->now)();
            }
        };
    }

    public function check(Worker $worker): void
    {
        if ($this->reloading || Worker::getStatus() === Worker::STATUS_SHUTDOWN) {
            return;
        }

        $now = ($this->now)();
        if ($now < $this->retryAt) {
            return;
        }

        if ($this->hasUnfinishedResponse($worker)) {
            $this->lastRequestAt = $this->lastRequestAt === null ? null : $now;

            return;
        }

        $reason = $this->reason($now);
        if ($reason === null || !ReloadTurn::take()) {
            return;
        }

        Worker::log(sprintf('%s: worker %d reloads, %s is over', $worker->name, $worker->id, $reason));
        WorkerMetrics::stopping('ttl');
        $this->reloading = ($this->reload)();
        $this->retryAt = $this->reloading ? 0.0 : $now + self::RETRY_SECONDS;
    }

    private function reason(float $now): ?string
    {
        if ($this->deadline !== null && $now >= $this->deadline) {
            return 'ttl';
        }

        if ($this->idleTtl !== null && $this->lastRequestAt !== null && $now - $this->lastRequestAt >= $this->idleTtl) {
            return 'idle_ttl';
        }

        return null;
    }

    private function hasUnfinishedResponse(Worker $worker): bool
    {
        foreach ($worker->connections as $connection) {
            if ($connection instanceof TcpConnection
                && ($connection->getSendBufferQueueSize() > 0 || ($connection->context->streamSending ?? false) === true)
            ) {
                return true;
            }
        }

        return false;
    }
}

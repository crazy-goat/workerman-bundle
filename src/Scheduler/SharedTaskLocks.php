<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Scheduler;

use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Workerman\Events\EventInterface;

/**
 * @internal
 */
final class SharedTaskLocks
{
    private ?LockFactory $factory = null;

    private float $factoryBuiltAt = 0.0;

    /** @var array<int, array{lock: LockInterface, holdUntil: ?float, task: string, key: string, timer: ?int}> */
    private array $running = [];

    /** @var array<string, array{lock: LockInterface, task: string, timer: ?int}> */
    private array $held = [];

    /**
     * @param \Closure(): LockFactory $createFactory
     * @param \Closure(string): void  $log
     */
    public function __construct(
        private readonly \Closure $createFactory,
        private readonly ?EventInterface $loop,
        private readonly \Closure $log,
        private readonly float $ttl = 60.0,
        private readonly float $rebuildAfter = 60.0,
    ) {
    }

    /**
     * @throws \Throwable
     */
    public function acquire(string $resource): ?LockInterface
    {
        try {
            if (!$this->factory instanceof LockFactory) {
                $this->factory = ($this->createFactory)();
                $this->factoryBuiltAt = microtime(true);
            }

            $lock = $this->factory->createLock($resource, $this->ttl, false);

            return $lock->acquire() ? $lock : null;
        } catch (\Throwable $e) {
            if (microtime(true) - $this->factoryBuiltAt >= $this->rebuildAfter) {
                $this->factory = null;
            }

            throw $e;
        }
    }

    public function watch(int $pid, LockInterface $lock, ?float $holdUntil, string $taskName, string $key = ''): void
    {
        $this->running[$pid] = [
            'lock' => $lock,
            'holdUntil' => $holdUntil,
            'task' => $taskName,
            'key' => $key,
            'timer' => $this->refreshEvery($pid),
        ];
    }

    public function rebase(string $key, float $holdUntil): void
    {
        foreach ($this->running as $pid => $run) {
            if ($run['key'] === $key) {
                if ($run['timer'] !== null) {
                    $this->loop?->offRepeat($run['timer']);
                }
                $this->running[$pid] = ['holdUntil' => $holdUntil, 'timer' => $this->refreshEvery($pid)] + $run;
                $this->refresh($pid);
            }
        }

        $held = $this->held[$key] ?? null;
        if ($held === null) {
            return;
        }

        if ($held['timer'] !== null) {
            $this->loop?->offDelay($held['timer']);
        }
        $this->hold($key, $held['lock'], $held['task'], $holdUntil - microtime(true));
    }

    public function refresh(int $pid): void
    {
        $run = $this->running[$pid] ?? null;
        if ($run === null) {
            return;
        }

        try {
            $run['lock']->refresh();
        } catch (LockConflictedException) {
            $this->forget($pid);
            ($this->log)(sprintf('Task "%s" lost its shared lock. The run continues, and another scheduler can start the task too', $run['task']));
        } catch (\Throwable $e) {
            ($this->log)(sprintf('Task "%s" cannot refresh its shared lock: %s', $run['task'], $e->getMessage()));
        }
    }

    public function finished(int $pid): void
    {
        $run = $this->running[$pid] ?? null;
        if ($run === null) {
            return;
        }

        $this->forget($pid);
        $remaining = $run['holdUntil'] === null ? $this->ttl : $run['holdUntil'] - microtime(true);
        $this->hold($run['key'], $run['lock'], $run['task'], $remaining);
    }

    public function release(LockInterface $lock, string $taskName): void
    {
        try {
            $lock->release();
        } catch (\Throwable $e) {
            ($this->log)(sprintf('Task "%s" cannot release its shared lock: %s', $taskName, $e->getMessage()));
        }
    }

    private function hold(string $key, LockInterface $lock, string $taskName, float $remaining): void
    {
        unset($this->held[$key]);
        if ($remaining <= 0) {
            $this->release($lock, $taskName);

            return;
        }

        try {
            $lock->refresh(max(1.0, $remaining));
        } catch (\Throwable $e) {
            ($this->log)(sprintf('Task "%s" cannot keep its shared lock after the run: %s', $taskName, $e->getMessage()));
        }

        $timer = $this->loop?->delay($remaining, function () use ($key, $lock, $taskName): void {
            unset($this->held[$key]);
            $this->release($lock, $taskName);
        });
        $this->held[$key] = ['lock' => $lock, 'task' => $taskName, 'timer' => $timer];
    }

    private function refreshEvery(int $pid): ?int
    {
        return $this->loop?->repeat($this->ttl / 3, function () use ($pid): void {
            $this->refresh($pid);
        });
    }

    private function forget(int $pid): void
    {
        $timer = $this->running[$pid]['timer'] ?? null;
        if ($timer !== null) {
            $this->loop?->offRepeat($timer);
        }

        unset($this->running[$pid]);
    }
}

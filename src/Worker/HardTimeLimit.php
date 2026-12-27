<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Util\ProcFileReader;
use CrazyGoat\WorkermanBundle\Util\ProcStatParser;
use Workerman\Timer;
use Workerman\Worker;

/**
 * @internal
 * @see docs/configuration.md#hard-execution-time
 */
final class HardTimeLimit
{
    /** @var array<int, array{slot: RequestSlot, limit: int, worker: string, sequence: int, since: int}> */
    private static array $watched = [];

    /**
     * @param Worker[] $workers
     * @param \Closure(): array<int, int> $children
     * @param \Closure(string): void $log
     */
    public static function start(array $workers, \Closure $children, \Closure $log): void
    {
        foreach ($workers as $worker) {
            if ($worker instanceof MasterWorker && $worker->hardTimeLimit > 0) {
                Timer::add(1, static function () use ($children, $log): void {
                    self::check($children(), $log);
                });

                return;
            }
        }
    }

    /**
     * @param \Closure(): void $fork
     * @param \Closure(): array<int, int> $children
     */
    public static function fork(Worker $worker, \Closure $fork, \Closure $children, string $pidFile): void
    {
        if (!$worker instanceof MasterWorker || $worker->hardTimeLimit === 0) {
            $fork();

            return;
        }

        $slot = RequestSlot::create(\dirname($pidFile));
        if (!$slot instanceof RequestSlot) {
            MasterWorker::log(sprintf('[WARN] %s has no hard_execution_time: cannot create a file in "%s".', $worker->name, \dirname($pidFile)));
        }

        $worker->requestSlot = $slot;
        $before = $children();
        $fork();
        $worker->requestSlot = null;

        $pid = array_key_first(array_diff_key($children(), $before));
        if ($slot instanceof RequestSlot && \is_int($pid)) {
            $slot->closeWriter();
            self::$watched[$pid] = ['slot' => $slot, 'limit' => $worker->hardTimeLimit, 'worker' => $worker->name, 'sequence' => 0, 'since' => 0];
        }
    }

    public static function forgetInChild(?RequestSlot $own): void
    {
        $own?->closeReader();
        foreach (self::$watched as $entry) {
            $entry['slot']->closeReader();
        }
        self::$watched = [];
    }

    /**
     * @param array<int, int> $children
     * @param \Closure(string): void $log
     */
    public static function check(array $children, \Closure $log): void
    {
        foreach (array_keys(self::$watched) as $pid) {
            if (isset($children[$pid])) {
                self::checkOne($pid, $log);

                continue;
            }

            self::forget($pid);
        }
    }

    /**
     * @param \Closure(string): void $log
     */
    private static function checkOne(int $pid, \Closure $log): void
    {
        $entry = self::$watched[$pid];
        [$sequence, $request] = $entry['slot']->read();
        if ($sequence === 0 || $sequence !== $entry['sequence']) {
            self::$watched[$pid] = ['sequence' => $sequence, 'since' => (int) hrtime(true)] + $entry;

            return;
        }

        if (hrtime(true) - $entry['since'] < $entry['limit'] * 1_000_000_000
            || !self::isOwnChild($pid)
            || $entry['slot']->read()[0] !== $sequence
        ) {
            return;
        }

        $log(sprintf(
            '[ERROR] hard_execution_time of %d s exceeded by %s; %s (pid %d) gets SIGKILL.',
            $entry['limit'],
            $request,
            $entry['worker'],
            $pid,
        ));
        posix_kill($pid, \SIGKILL);
        self::forget($pid);
    }

    private static function forget(int $pid): void
    {
        self::$watched[$pid]['slot']->closeReader();
        unset(self::$watched[$pid]);
    }

    private static function isOwnChild(int $pid): bool
    {
        $stat = ProcFileReader::read("/proc/{$pid}/stat");
        if ($stat === null) {
            return true;
        }

        return (int) (ProcStatParser::splitFields($stat)[1] ?? 0) === posix_getpid();
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Scheduler;

use CrazyGoat\WorkermanBundle\Scheduler\Trigger\PeriodicalTrigger;
use Workerman\Events\EventInterface;
use Workerman\Events\Select;

/**
 * @internal
 */
final class IntervalTimers
{
    private const TOLERANCE_SECONDS = 5;

    private const CHECK_SECONDS = 5;

    /**
     * @var array<string, array{trigger: PeriodicalTrigger, armedAt: int, id: int, arguments: mixed[]}>
     */
    private array $timers = [];

    private bool $watches = false;

    /**
     * @param mixed[] $arguments
     */
    public function armed(string $key, PeriodicalTrigger $trigger, \DateTimeImmutable $now, int $id, array $arguments): void
    {
        $this->timers[$key] = ['trigger' => $trigger, 'armedAt' => $now->getTimestamp(), 'id' => $id, 'arguments' => $arguments];
    }

    public function isOvertaken(string $key, ?\DateTimeImmutable $planned, \DateTimeImmutable $now): bool
    {
        $timer = $this->timers[$key] ?? null;

        return $timer !== null
            && $planned instanceof \DateTimeImmutable
            && $now->getTimestamp() < $timer['armedAt'] - self::TOLERANCE_SECONDS
            && $timer['trigger']->getNextRunDate($now) < $planned;
    }

    /**
     * @param array<string, \DateTimeImmutable> $planned
     * @return array<string, array{id: int, arguments: mixed[]}>
     */
    public function overtaken(array $planned, \DateTimeImmutable $now): array
    {
        return array_filter(
            $this->timers,
            fn(string $key): bool => $this->isOvertaken($key, $planned[$key] ?? null, $now),
            \ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @param \Closure(): void $check
     */
    public function watch(?EventInterface $loop, \Closure $check): void
    {
        if ($this->timers === [] || !$loop instanceof Select || !\function_exists('pcntl_alarm')) {
            return;
        }

        $loop->onSignal(\SIGALRM, static function () use ($check): void {
            pcntl_alarm(self::CHECK_SECONDS);
            $check();
        });
        pcntl_alarm(self::CHECK_SECONDS);
        $this->watches = true;
    }

    public function stopWatching(): void
    {
        if ($this->watches) {
            pcntl_alarm(0);
            pcntl_signal(\SIGALRM, \SIG_DFL);
            $this->watches = false;
        }
    }
}

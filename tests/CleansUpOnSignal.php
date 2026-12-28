<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

/**
 * @phpstan-require-extends \PHPUnit\Framework\TestCase
 */
trait CleansUpOnSignal
{
    /** @var array<int, callable|int> */
    private array $replacedHandlers = [];

    private bool $asyncSignals = false;

    abstract private function cleanUp(): void;

    private function cleanUpOnSignal(): void
    {
        $this->asyncSignals = \pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM] as $signal) {
            $previous = \pcntl_signal_get_handler($signal);
            if ($previous === SIG_IGN) {
                continue;
            }
            \pcntl_signal($signal, function (int $signal) use ($previous): void {
                $this->cleanUp();
                if (\is_callable($previous)) {
                    (new \ReflectionFunction(\Closure::fromCallable($previous)))->invoke($signal);

                    return;
                }
                \pcntl_signal($signal, SIG_DFL);
                \posix_kill((int) \getmypid(), $signal);
            });
            $this->replacedHandlers[$signal] = $previous;
        }
    }

    private function restoreSignalHandlers(): void
    {
        foreach ($this->replacedHandlers as $signal => $handler) {
            \pcntl_signal($signal, $handler);
        }
        $this->replacedHandlers = [];

        if (\extension_loaded('pcntl')) {
            \pcntl_async_signals($this->asyncSignals);
        }
    }
}

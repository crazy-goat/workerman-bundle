<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

/**
 * @phpstan-require-extends \PHPUnit\Framework\TestCase
 */
trait CleansUpOnSignal
{
    /** @var list<int> */
    private array $handledSignals = [];

    private bool $asyncSignals = false;

    abstract private function cleanUp(): void;

    private function cleanUpOnSignal(): void
    {
        $this->asyncSignals = \pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM] as $signal) {
            if (\pcntl_signal_get_handler($signal) !== SIG_DFL) {
                continue;
            }
            \pcntl_signal($signal, function (int $signal): void {
                $this->cleanUp();
                \pcntl_signal($signal, SIG_DFL);
                \posix_kill((int) \getmypid(), $signal);
            });
            $this->handledSignals[] = $signal;
        }
    }

    private function restoreSignalHandlers(): void
    {
        foreach ($this->handledSignals as $signal) {
            \pcntl_signal($signal, SIG_DFL);
        }
        $this->handledSignals = [];

        if (\extension_loaded('pcntl')) {
            \pcntl_async_signals($this->asyncSignals);
        }
    }
}

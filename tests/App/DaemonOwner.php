<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\App;

final class DaemonOwner
{
    public const ENV = 'WMB_TEST_DAEMON_OWNER';

    private function __construct()
    {
    }

    public static function claim(\Closure $stop): bool
    {
        if (\getenv(self::ENV) !== false) {
            return false;
        }

        $owner = (int) \getmypid();
        \putenv(self::ENV . '=' . $owner);

        $stopAsOwner = static function () use ($owner, $stop): void {
            if (\getmypid() === $owner) {
                $stop();
            }
        };

        \register_shutdown_function($stopAsOwner);

        if (\extension_loaded('pcntl') && \extension_loaded('posix')) {
            self::stopOnSignal($stopAsOwner);
        }

        return true;
    }

    private static function stopOnSignal(\Closure $stop): void
    {
        \pcntl_async_signals(true);
        foreach ([\SIGINT, \SIGTERM] as $signal) {
            if (\pcntl_signal_get_handler($signal) !== \SIG_DFL) {
                continue;
            }

            \pcntl_signal($signal, static function (int $signal) use ($stop): void {
                $stop();
                \pcntl_signal($signal, \SIG_DFL);
                \posix_kill((int) \getmypid(), $signal);
            }, false);
        }
    }
}

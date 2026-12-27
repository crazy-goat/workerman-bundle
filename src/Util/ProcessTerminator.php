<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Util;

/**
 * @see docs/troubleshooting.md
 */
final class ProcessTerminator
{
    private const DEFERRALS = 3;

    public static function terminate(int $code, ?bool $hardExit = null): never
    {
        if ($hardExit ?? \extension_loaded('grpc')) {
            \posix_kill(\posix_getpid(), \SIGKILL);

            exit($code);
        }

        exit($code);
    }

    public static function terminateAfterShutdown(?bool $hardExit = null): void
    {
        if (!($hardExit ?? \extension_loaded('grpc'))) {
            return;
        }

        $pid = \posix_getpid();
        self::deferToEndOfShutdown(static function () use ($pid): void {
            if (\posix_getpid() !== $pid) {
                return;
            }

            while (\ob_get_level() > 0 && @\ob_end_flush()) {
            }

            self::terminate(0, true);
        }, self::DEFERRALS);
    }

    private static function deferToEndOfShutdown(\Closure $last, int $deferrals): void
    {
        \register_shutdown_function($deferrals === 0 ? $last : static fn() => self::deferToEndOfShutdown($last, $deferrals - 1));
    }
}

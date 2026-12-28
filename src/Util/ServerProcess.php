<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Util;

/**
 * @internal
 */
final class ServerProcess
{
    private const TITLE = 'WorkerMan: master process';

    public static function isMaster(int $pid): bool
    {
        if (\PHP_OS_FAMILY !== 'Linux') {
            return true;
        }

        $command = $pid > 0 ? (string) ProcFileReader::read('/proc/' . $pid . '/cmdline') : '';
        if (str_starts_with($command, self::TITLE)) {
            return true;
        }

        $binary = @readlink('/proc/' . $pid . '/exe');

        return $binary !== false && $binary === @readlink('/proc/self/exe') && self::startsServer(explode("\0", $command));
    }

    /**
     * @param list<string> $arguments
     */
    private static function startsServer(array $arguments): bool
    {
        foreach ($arguments as $argument) {
            if ($argument === 'start' || $argument === 'restart' || str_ends_with($argument, '/src/clean_start.php')) {
                return true;
            }
        }

        return false;
    }
}

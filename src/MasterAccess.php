<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Util\ProcFileReader;

/**
 * @internal
 */
final class MasterAccess
{
    private const EPERM = 1;

    /**
     * @param (\Closure(int): (string|null))|null $title
     */
    public static function denial(string $pidFile, bool $starts = false, ?\Closure $title = null): ?string
    {
        if ($pidFile === '') {
            return null;
        }

        if (self::isHidden($pidFile)) {
            return \sprintf('Permission denied for the pid file "%s". Run the command as the user that started the server.', $pidFile);
        }

        $pid = \is_file($pidFile) ? (int) @\file_get_contents($pidFile) : 0;
        if ($pid <= 0 || \posix_kill($pid, 0) || \posix_get_last_error() !== self::EPERM) {
            return null;
        }

        $command = ($title ?? self::title(...))($pid);
        if ($command === null) {
            return $starts ? null : \sprintf('Permission denied: the process %d from the pid file belongs to another user. Run the command as the user that started the server.', $pid);
        }

        return \str_contains($command, 'WorkerMan: master process')
            ? \sprintf('Permission denied to signal the master process %d. Run the command as the user that started the server.', $pid)
            : null;
    }

    private static function title(int $pid): ?string
    {
        return \PHP_OS_FAMILY === 'Linux' ? ProcFileReader::read("/proc/{$pid}/cmdline") : null;
    }

    private static function isHidden(string $path): bool
    {
        \clearstatcache();
        if (\file_exists($path)) {
            return !\is_readable($path);
        }

        do {
            $path = \dirname($path);
        } while (!\file_exists($path) && $path !== \dirname($path));

        return !\is_executable($path);
    }
}

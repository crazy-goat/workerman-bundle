<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Util\DirectoryTrust;
use CrazyGoat\WorkermanBundle\Util\LogFilePath;
use Workerman\Worker;

/**
 * @internal
 * @phpstan-import-type Account from RootFile
 * @see docs/security.md#root-start-and-runtime-files
 */
final class WorkerLogFile
{
    private static bool $failing = false;

    public static function prepare(string $logFile, string $pidDir): ?string
    {
        $account = RootFile::workerAccount();
        if ($account === null || posix_getuid() !== 0 || $logFile === '/dev/null' || str_contains($logFile, '://') || LogFilePath::isStreamPath($logFile)) {
            return null;
        }

        self::createDirectory(\dirname($logFile), $pidDir, $account);
        RootFile::access($logFile, static function (string $path): void {
            clearstatcache(true, $path);
            if (!file_exists($path) && @touch($path)) {
                @chmod($path, 0644);
            }
            self::share($path);
        });

        return self::warning($logFile, $account);
    }

    /**
     * @param \Closure(): void $write
     */
    public static function write(string $path, \Closure $write): void
    {
        $limit = Worker::$logFileMaxSize;
        if (\function_exists('posix_getuid') && posix_getuid() !== 0 && @fileowner($path) === 0 && !is_writable(\dirname($path))) {
            Worker::$logFileMaxSize = 0;
        }

        $failure = null;
        set_error_handler(static function (int $code, string $message) use (&$failure): bool {
            if ((error_reporting() & $code) !== 0) {
                $failure ??= $message;
            }

            return true;
        });
        try {
            $write();
        } finally {
            restore_error_handler();
            Worker::$logFileMaxSize = $limit;
        }

        self::report($path, $failure);
        self::share($path);
    }

    public static function report(string $path, ?string $failure): void
    {
        if ($failure !== null && !self::$failing) {
            error_log(\sprintf('[WARN] Cannot write to the log file "%s", so lines are lost until a write works again: %s', $path, $failure));
        }
        self::$failing = $failure !== null;
    }

    private static function share(string $path): void
    {
        $account = RootFile::workerAccount();
        if ($account === null || posix_getuid() !== 0) {
            return;
        }

        clearstatcache(true, $path);
        $entry = @lstat($path);
        if ($entry === false || ($entry['mode'] & 0170000) !== 0100000 || $entry['nlink'] !== 1 || $entry['uid'] !== 0 || $entry['gid'] !== 0) {
            return;
        }

        if (@lchgrp($path, $account['gid'])) {
            @chmod($path, $entry['mode'] & 0775 | 0060);
        }
    }

    /**
     * @param Account $account
     */
    private static function createDirectory(string $directory, string $pidDir, array $account): void
    {
        clearstatcache(true);
        $missing = [];
        for ($path = $directory; !file_exists($path) && !is_link($path) && $path !== \dirname($path); $path = \dirname($path)) {
            array_unshift($missing, $path);
        }

        if ($missing === [] || !@mkdir($directory, 0700, true)) {
            return;
        }

        foreach ($missing as $path) {
            $own = $path === $directory && !str_starts_with($pidDir . '/', $directory . '/');
            self::openCreated($path, $own ? $account : null);
        }
    }

    /**
     * @param Account|null $owner
     */
    private static function openCreated(string $directory, ?array $owner): void
    {
        $previous = (string) getcwd();
        if (!@chdir($directory)) {
            return;
        }

        try {
            clearstatcache(true);
            $held = stat('.');
            $walk = DirectoryTrust::walk(str_starts_with($directory, '/') ? $directory : $previous . '/' . $directory);
            if ($held === false || $held['uid'] !== 0 || $walk['foreignLink'] !== null || $walk['path'] !== getcwd()) {
                return;
            }

            if ($owner === null) {
                RootStateDirectory::addSearchPermission('.');
            } elseif (lchown('.', $owner['uid'])) {
                lchgrp('.', $owner['gid']);
            }
        } finally {
            @chdir($previous);
            clearstatcache(true);
        }
    }

    /**
     * @param Account $account
     */
    private static function warning(string $logFile, array $account): ?string
    {
        $appends = false;
        $cuts = false;
        RootStateDirectory::asAccount($account['uid'], $account['gid'], static function () use ($logFile, &$appends, &$cuts): void {
            clearstatcache(true);
            $handle = is_file($logFile) ? @fopen($logFile, 'a') : false;
            if ($handle !== false) {
                fclose($handle);
                $appends = true;
            }
            $probe = \dirname($logFile) . '/.probe-' . bin2hex(random_bytes(8));
            $cuts = @file_put_contents($probe, '') !== false && @unlink($probe);
        });

        if (!$appends) {
            return \sprintf('[WARN] The workers cannot write to "%s", so their lines are lost. Give the user "%s" write access to the file, and search access to each directory of its path.', $logFile, $account['name']);
        }

        return $cuts || Worker::$logFileMaxSize === 0
            ? null
            : \sprintf('[INFO] Only root cuts "%s", because the user "%s" cannot write to its directory. The file can grow beyond "log_file_max_size" until root writes a line.', $logFile, $account['name']);
    }
}

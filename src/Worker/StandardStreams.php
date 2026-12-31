<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

/**
 * @internal
 */
final class StandardStreams
{
    private const OPEN_STDERR = '/dev/fd/2';

    /** @var list<resource> */
    private static array $streams = [];

    public static function close(): void
    {
        foreach (self::$streams as $stream) {
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }
        self::$streams = [];
    }

    public static function open(string $stdoutFile, mixed $outputStream, bool $errorLogByPath): void
    {
        if (!is_resource($outputStream)) {
            $sink = @fopen('/dev/null', 'w');
            if ($sink !== false) {
                self::$streams[] = $sink;
            }
        }

        $stream = @fopen($stdoutFile, 'a');
        $stderrTarget = $stdoutFile;
        if ($stream === false) {
            $stream = @fopen('/dev/null', 'w');
            $stderrTarget = '/dev/null';
        }

        if ($stream !== false) {
            self::$streams[] = $stream;
        }

        if (ini_get('error_log') === '') {
            @ini_set('error_log', $errorLogByPath || $stderrTarget === '/dev/null' ? $stderrTarget : self::OPEN_STDERR);
        }
    }

    public static function followUser(string $stdoutFile): void
    {
        if (ini_get('error_log') === self::OPEN_STDERR && \posix_geteuid() !== 0) {
            @ini_set('error_log', $stdoutFile);
        }
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

/**
 * @internal
 */
final class StartReport
{
    public const STARTED = 'started';

    public const TIMEOUT = 30;

    public static function describe(\Throwable $failure): string
    {
        $reason = sprintf('%s: %s', $failure::class, $failure->getMessage());
        $reason = (string) preg_replace(
            ['#(://)[^/\s"\']*@#', '#\b(password|passwd|pwd)=[^\s;&"\']+#i'],
            ['$1***@', '$1=***'],
            $reason,
        );

        return trim((string) preg_replace('/\s+/', ' ', $reason));
    }

    /**
     * @param resource $channel
     */
    public static function read(mixed $channel, float $timeout): ?string
    {
        stream_set_blocking($channel, false);
        $deadline = microtime(true) + $timeout;
        $received = '';
        while (!str_contains($received, "\n") && !feof($channel)) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return null;
            }

            $read = [$channel];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 0, (int) min(100_000, $left * 1_000_000)) > 0) {
                $received .= (string) fread($channel, 8192);
            }
        }

        return explode("\n", $received)[0];
    }

    /**
     * @param resource $channel
     * @param resource|null $errors
     */
    public static function exitCode(mixed $channel, float $timeout, string $logFile, mixed $errors = null): int
    {
        $report = self::read($channel, $timeout);
        if ($report === self::STARTED) {
            return 0;
        }

        fwrite($errors ?? \STDERR, match ($report) {
            null => sprintf("The server did not report its start within %d seconds. It can still start: run \"status\" and read %s\n", (int) $timeout, $logFile),
            '' => sprintf("Workerman did not start: the server process ended before it was ready. Read %s\n", $logFile),
            default => sprintf("Workerman did not start: %s\n", $report),
        });

        return 1;
    }
}

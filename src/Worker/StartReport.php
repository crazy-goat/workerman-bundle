<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Exception\WorkerStartException;

/**
 * @internal
 */
final class StartReport
{
    public const STARTED = 'started';

    public const TIMEOUT = 30;

    public static function describe(\Throwable $failure): string
    {
        if ($failure instanceof WorkerStartException) {
            return $failure->getMessage();
        }

        return sprintf(
            '%s: %s in %s:%d',
            $failure::class,
            self::hidePasswords($failure->getMessage()),
            $failure->getFile(),
            $failure->getLine(),
        );
    }

    public static function hidePasswords(string $text): string
    {
        $text = (string) preg_replace(
            [
                '#(://)(?:[^\s/"\'@:]*:[^\s"\']*|[^\s/"\'@]*)@#',
                '#(?<![\w./-])(?![a-z][a-z0-9+.-]*://)[\w.%+-]+:(?!//)[^\s"\']+@(?=[\w\[])#i',
                '#(authorization\\\\?["\']?\s*[:=]\s*\\\\?["\']?(?:(?:bearer|basic|token)\s+)?)[^\s"\'\\\\,]+#i',
                '#\b(bearer\s+)[\w.~+/=-]{8,}#i',
                '#((?:passw(?:or)?d|pwd|(?<![a-z])pass(?![a-z])|secret|token|api[_-]?key|access[_-]?key)(?:[_-][a-z]+)*\\\\?["\']?\s*(?:=>|=|:(?!:))\s*)(?:(\\\\?["\'])(.*?)\2|[^\s;&,"\'\\\\}]+)#i',
            ],
            ['$1***@', '***@', '$1***', '$1***', '$1$2***$2'],
            $text,
        );

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    public static function hidePasswordsInTrace(string $trace): string
    {
        return implode("\n", array_map(
            static fn(string $line): string => (string) preg_replace("#'.*\\.\\.\\.'#", "'...'", self::hidePasswords($line)),
            explode("\n", $trace),
        ));
    }

    /**
     * @param resource $channel
     */
    public static function send(mixed $channel, string $report): void
    {
        $previous = pcntl_signal_get_handler(\SIGPIPE);
        pcntl_signal(\SIGPIPE, \SIG_IGN);
        try {
            @fwrite($channel, $report . "\n");
        } finally {
            pcntl_signal(\SIGPIPE, $previous);
        }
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

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http;

use Workerman\Worker;

/**
 * @internal
 * @see docs/http-server.md#output-of-the-application
 */
final class OutputCapture
{
    private const BUFFERS_WITH_ONE_SPARE = 2;

    private const KEPT_BYTES = 65536;

    private const LINE_BYTES = 2000;

    private static string $serverName = '';

    private static int $owner = 0;

    private static bool $warned = false;

    private static bool $debug = false;

    private static int $base = 0;

    private static int $open = 0;

    private static string $text = '';

    private static int $bytes = 0;

    private static ?Request $request = null;

    public static function start(string $serverName): void
    {
        self::$serverName = $serverName;
        self::$owner = (int) getmypid();
        if (self::$open === 0) {
            self::$base = ob_get_level();
        }
        self::restore();
    }

    public static function debug(bool $debug): void
    {
        self::$debug = $debug;
    }

    public static function begin(Request $request): void
    {
        self::settle();
        self::$request = $request;
    }

    public static function ready(): void
    {
        self::settle();
        self::warnIfHeadersSent('a new worker can have the same fault, so this one stays');
    }

    public static function end(): bool
    {
        self::settle();
        $replace = self::warnIfHeadersSent('the worker is replaced after this request');
        self::$request = null;

        return $replace;
    }

    public static function report(): void
    {
        if (self::$bytes === 0 || getmypid() !== self::$owner) {
            return;
        }

        $text = self::$text;
        $bytes = self::$bytes;
        self::$text = '';
        self::$bytes = 0;

        $header = sprintf(
            '[WARN] Server "%s": %d bytes of application output %s were not sent to the client:',
            self::$serverName,
            $bytes,
            self::during(),
        );

        if (self::$debug && !Worker::$daemonize && \is_resource(Worker::$outputStream)) {
            @fwrite(Worker::$outputStream, sprintf(
                "%s\n%s%s\n",
                $header,
                $text,
                $bytes > self::KEPT_BYTES ? ' [truncated]' : '',
            ));

            return;
        }

        Worker::log(sprintf(
            '%s %s%s',
            $header,
            self::printable($text, self::LINE_BYTES),
            $bytes > self::LINE_BYTES ? ' [truncated]' : '',
        ));
    }

    public static function stop(): void
    {
        while (self::$open > 0 && @ob_end_clean()) {
        }
        self::$request = null;
        self::$warned = false;
    }

    private static function during(): string
    {
        return self::$request instanceof Request
            ? sprintf('during %s %s', self::printable(self::$request->method(), 16), self::printable(self::$request->path(), 200))
            : 'outside a request';
    }

    private static function warnIfHeadersSent(string $action): bool
    {
        if (self::$warned || !headers_sent($file, $line) || getmypid() !== self::$owner) {
            return false;
        }

        self::$warned = true;
        Worker::log(sprintf(
            '[WARN] Server "%s": output passed the buffers of the worker %s (%s:%d), so PHP says that the headers are sent. Native sessions and Early Hints do not work in this process; %s.',
            self::$serverName,
            self::during(),
            self::printable($file, 200),
            $line,
            $action,
        ));

        return true;
    }

    private static function settle(): void
    {
        self::restore();
        self::report();
    }

    private static function restore(): void
    {
        $level = ob_get_level();
        if ($level === self::$base + self::$open && self::$open === self::BUFFERS_WITH_ONE_SPARE) {
            return;
        }

        while ($level > self::$base + self::$open && @ob_end_flush()) {
            $level = ob_get_level();
        }
        self::$base = min(self::$base, $level);

        while (self::$open < self::BUFFERS_WITH_ONE_SPARE && ob_start(self::collect(...), 1)) {
            ++self::$open;
        }
    }

    private static function collect(string $chunk, int $phase): string
    {
        self::$bytes += \strlen($chunk);
        $room = self::KEPT_BYTES - \strlen(self::$text);
        if ($room > 0) {
            self::$text .= substr($chunk, 0, $room);
        }

        if (($phase & \PHP_OUTPUT_HANDLER_FINAL) !== 0 && --self::$open === 0) {
            self::report();
        }

        return '';
    }

    private static function printable(string $value, int $length): string
    {
        $cut = substr($value, 0, $length);
        if (\strlen($value) > $length) {
            $cut = (string) preg_replace('/[\xC0-\xFF][\x80-\xBF]*\z/', '', $cut);
        }

        $unsafe = preg_match('//u', $cut) === 1 ? '/[\p{C}\p{Zl}\p{Zp}\\\\]/u' : '/[^\x20-\x5B\x5D-\x7E]/';

        return (string) preg_replace_callback(
            $unsafe,
            static fn(array $match): string => match ($match[0]) {
                "\n" => '\n',
                "\r" => '\r',
                "\t" => '\t',
                '\\' => '\\\\',
                default => '\x' . implode('\x', str_split(bin2hex($match[0]), 2)),
            },
            $cut,
        );
    }
}

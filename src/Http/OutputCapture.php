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
    private const BUFFERS = 2;

    private const KEPT_BYTES = 65536;

    private const LINE_BYTES = 2000;

    private static string $serverName = '';

    private static bool $debug = false;

    private static int $base = 0;

    private static int $open = 0;

    private static string $text = '';

    private static int $bytes = 0;

    private static ?Request $request = null;

    public static function start(string $serverName): void
    {
        self::$serverName = $serverName;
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

    public static function end(): void
    {
        self::settle();
        self::$request = null;
    }

    public static function report(): void
    {
        if (self::$bytes === 0) {
            return;
        }

        $text = self::$text;
        $bytes = self::$bytes;
        self::$text = '';
        self::$bytes = 0;

        $during = self::$request instanceof Request
            ? sprintf('during %s %s', self::printable(self::$request->method(), 16), self::printable(self::$request->path(), 200))
            : 'outside a request';

        Worker::log(sprintf(
            '[WARN] Server "%s": %d bytes of application output %s were not sent to the client: %s%s',
            self::$serverName,
            $bytes,
            $during,
            self::printable($text, self::LINE_BYTES),
            $bytes > self::LINE_BYTES ? ' [truncated]' : '',
        ));

        if (self::$debug && \is_resource(Worker::$outputStream)) {
            @fwrite(Worker::$outputStream, $text . "\n");
        }
    }

    public static function stop(): void
    {
        while (self::$open > 0 && @ob_end_clean()) {
        }
        self::$request = null;
    }

    private static function settle(): void
    {
        self::restore();
        self::report();
    }

    private static function restore(): void
    {
        $level = ob_get_level();
        if ($level === self::$base + self::$open && self::$open === self::BUFFERS) {
            return;
        }

        while ($level > self::$base + self::$open && @ob_end_flush()) {
            $level = ob_get_level();
        }
        self::$base = min(self::$base, $level);

        while (self::$open < self::BUFFERS && ob_start(self::collect(...), 1)) {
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

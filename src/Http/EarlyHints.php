<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http;

use Symfony\Component\HttpFoundation\Response;
use Workerman\Connection\TcpConnection;

final class EarlyHints
{
    private static bool $enabled = false;
    private static ?TcpConnection $connection = null;
    /** @var \Fiber<mixed, mixed, mixed, mixed>|null */
    private static ?\Fiber $fiber = null;

    public static function configure(bool $enabled): void
    {
        self::$enabled = $enabled;
        if ($enabled) {
            require_once \dirname(__DIR__) . '/polyfill_headers_send.php';
        }
    }

    public static function arm(TcpConnection $connection, string $protocolVersion): void
    {
        if (self::$enabled && $protocolVersion === '1.1') {
            self::$connection = $connection;
            self::$fiber = \Fiber::getCurrent();
        }
    }

    public static function disarm(): void
    {
        self::$connection = null;
        self::$fiber = null;
    }

    public static function send(int $statusCode, ?object $response): void
    {
        $connection = self::$connection;
        if (
            $statusCode !== 103
            || !$connection instanceof TcpConnection
            || !$response instanceof Response
            || self::$fiber !== \Fiber::getCurrent()
        ) {
            return;
        }

        $links = '';
        foreach ($response->headers->all('link') as $value) {
            if (\is_string($value) && \preg_match('/[\x00-\x1F\x7F]/', $value) !== 1) {
                $links .= 'Link: ' . $value . "\r\n";
            }
        }

        if ($links !== '') {
            $connection->send("HTTP/1.1 103 Early Hints\r\n" . $links . "\r\n", true);
        }
    }
}

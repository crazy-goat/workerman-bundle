<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http;

use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Response;

/**
 * @see docs/request-id.md
 */
final class RequestId
{
    public const HEADER = 'X-Request-Id';

    public const ATTRIBUTE = '_request_id';

    private const VALID = '~^[A-Za-z0-9._:+/=@-]{1,128}$~D';

    private static ?string $current = null;

    public static function current(): ?string
    {
        return self::$current;
    }

    /**
     * @internal
     */
    public static function decorate(callable $next, mixed $enabled): callable
    {
        if ($enabled !== true) {
            return $next;
        }

        $next = $next(...);

        return static function (TcpConnection $connection, Request $request) use ($next): void {
            self::$current = self::choose($connection->getRemoteIp(), $request->header('x-request-id'));
            $request->setHeader('x-request-id', self::$current);
            try {
                $next($connection, $request);
            } finally {
                self::$current = null;
            }
        };
    }

    /**
     * @internal
     */
    public static function choose(string $peer, mixed $header): string
    {
        if (\is_string($header)
            && preg_match(self::VALID, $header) === 1
            && (new SymfonyRequest(server: ['REMOTE_ADDR' => $peer ?: '127.0.0.1']))->isFromTrustedProxy()
        ) {
            return $header;
        }

        return bin2hex(random_bytes(16));
    }

    /**
     * @internal
     */
    public static function addToRequest(SymfonyRequest $request): void
    {
        if (self::$current === null) {
            return;
        }

        $request->attributes->set(self::ATTRIBUTE, self::$current);
        $request->headers->set(self::HEADER, self::$current);
        $request->server->set('HTTP_X_REQUEST_ID', self::$current);
    }

    /**
     * @internal
     */
    public static function addToSymfonyResponse(SymfonyResponse $response): void
    {
        if (self::$current !== null) {
            $response->headers->set(self::HEADER, self::$current);
        }
    }

    /**
     * @internal
     */
    public static function addTo(Response $response): void
    {
        if (self::$current === null) {
            return;
        }

        foreach (array_keys($response->getHeaders()) as $name) {
            if (strcasecmp((string) $name, self::HEADER) === 0) {
                $response->withoutHeader((string) $name);
            }
        }
        $response->header(self::HEADER, self::$current);
    }
}

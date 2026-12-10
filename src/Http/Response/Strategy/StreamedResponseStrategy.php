<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http\Response\Strategy;

use CrazyGoat\WorkermanBundle\Http\Response\RequestMethodAwareResponseConverterStrategyInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Response as WorkermanResponse;

final readonly class StreamedResponseStrategy implements RequestMethodAwareResponseConverterStrategyInterface
{
    private const MIN_CHUNK_SIZE = 8192;

    public function __construct(
        private int $chunkSize = self::MIN_CHUNK_SIZE,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function supports(SymfonyResponse $response): bool
    {
        return $response instanceof StreamedResponse;
    }

    public function convert(SymfonyResponse $response, array $headers, TcpConnection $connection, string $protocolVersion, string $requestMethod = 'GET', bool $shouldClose = false): WorkermanResponse
    {
        // A HEAD request must not carry a body (RFC 9110 §9.3.2). Symfony's
        // prepare() sets the streamed flag for HEAD so sendContent() would emit
        // nothing, but the regular path still sends the chunked terminator
        // ("0\r\n\r\n") — a 5-byte message body. Emit the same head the GET
        // would carry with no body and no terminator instead (issue #683). A
        // StreamedResponse has no known content length, so HeadResponse (which
        // rewrites Content-Length) does not apply; mirroring the GET framing
        // satisfies RFC 9110 §9.3.2 "same header fields".
        // A 1xx, 204 or 304 response must have no body (RFC 9112 §6.3) and
        // must not carry Transfer-Encoding in a 1xx or 204 response (§6.1).
        // Like the HEAD path, send only the head — no chunks, no chunked
        // terminator — and never execute the stream callback (issue #1114).
        // This check comes first so a HEAD request for a bodyless status
        // does not emit Transfer-Encoding either.
        if (self::isBodylessStatus($response->getStatusCode())) {
            return $this->convertBodyless($response, $headers, $connection, $protocolVersion, $shouldClose);
        }

        if (strcasecmp($requestMethod, 'HEAD') === 0) {
            return $this->convertHead($response, $headers, $connection, $protocolVersion, $shouldClose);
        }

        $isHttp10 = $protocolVersion === '1.0';
        $sendChunkSize = max($this->chunkSize, self::MIN_CHUNK_SIZE);

        $dropped = false;
        $send = static function (string $data) use ($connection, &$dropped): void {
            if ($dropped) {
                return;
            }
            if ($connection->send($data, true) === false) {
                $dropped = true;
            }
        };

        $head = $this->buildHeaderString($headers, $response->getStatusCode(), $protocolVersion, $shouldClose);
        $send($head);

        if ($connection->context instanceof \stdClass) {
            $connection->context->responseSentDirectly = true;
        }

        $frame = static fn(string $chunk): string => $isHttp10
            ? $chunk
            : dechex(strlen($chunk)) . "\r\n{$chunk}\r\n";

        $initialLevel = ob_get_level();
        $obStarted = ob_start(static function (string $chunk) use ($send, $frame): string {
            if ($chunk !== '') {
                $send($frame($chunk));
            }

            return '';
        }, $sendChunkSize);

        if (!$obStarted) {
            throw new \RuntimeException('Failed to start output buffering');
        }

        try {
            $response->sendContent();
        } catch (\Throwable $e) {
            while (ob_get_level() > $initialLevel) {
                ob_end_clean();
            }
            throw $e;
        }

        while (ob_get_level() > $initialLevel) {
            ob_end_flush();
        }

        if (!$isHttp10) {
            $send("0\r\n\r\n");
        }

        if ($connection->context instanceof \stdClass) {
            $connection->context->responseSentDirectly = true;
        }

        if ($dropped) {
            $this->logger->warning('Streamed response was cut: the send buffer is full or the connection is closed. The connection is closed.');
            $connection->destroy();
        }

        return new WorkermanResponse($response->getStatusCode(), $headers, '');
    }

    /**
     * A status code whose response must have no body (RFC 9112 §6.3): every
     * 1xx status, 204 (No Content) and 304 (Not Modified).
     */
    private static function isBodylessStatus(int $statusCode): bool
    {
        return $statusCode < 200 || $statusCode === 204 || $statusCode === 304;
    }

    /**
     * Send only the head for a bodyless status: the same status line and
     * headers the response would carry, but no Transfer-Encoding: chunked
     * (a 1xx or 204 response must not carry it, RFC 9112 §6.1; a 304 ends at
     * the blank line after the headers, §6.3), no chunks and no chunked
     * terminator — and the stream callback never runs.
     *
     * @param array<string, string|list<string|null>> $headers
     */
    private function convertBodyless(SymfonyResponse $response, array $headers, TcpConnection $connection, string $protocolVersion, bool $shouldClose = false): WorkermanResponse
    {
        $head = $this->buildHeaderString($headers, $response->getStatusCode(), $protocolVersion, $shouldClose, false);
        $connection->send($head, true);

        if ($connection->context instanceof \stdClass) {
            $connection->context->responseSentDirectly = true;
        }

        return new WorkermanResponse($response->getStatusCode(), $headers, '');
    }

    /**
     * Send only the head for a HEAD request: the same status line and headers
     * the GET would carry (Transfer-Encoding: chunked for HTTP/1.1,
     * Connection: close for HTTP/1.0, and Connection: close for HTTP/1.1 when
     * the request asks for it — issue #621), with no body and no chunked
     * terminator.
     *
     * @param array<string, string|list<string|null>> $headers
     */
    private function convertHead(SymfonyResponse $response, array $headers, TcpConnection $connection, string $protocolVersion, bool $shouldClose = false): WorkermanResponse
    {
        $head = $this->buildHeaderString($headers, $response->getStatusCode(), $protocolVersion, $shouldClose);
        $connection->send($head, true);

        if ($connection->context instanceof \stdClass) {
            $connection->context->responseSentDirectly = true;
        }

        return new WorkermanResponse($response->getStatusCode(), $headers, '');
    }

    /**
     * @param array<string, string|list<string|null>> $headers
     */
    private function buildHeaderString(array $headers, int $statusCode, string $protocolVersion, bool $shouldClose = false, bool $chunked = true): string
    {
        $reason = WorkermanResponse::PHRASES[$statusCode] ?? 'Unknown';
        $head = "HTTP/{$protocolVersion} {$statusCode} {$reason}\r\n";

        foreach ($headers as $name => $values) {
            if (strpbrk($name, ":\r\n") !== false) {
                continue;
            }
            if (strcasecmp($name, 'Content-Length') === 0) {
                continue;
            }
            if (strcasecmp($name, 'Transfer-Encoding') === 0) {
                continue;
            }
            if (strcasecmp($name, 'Connection') === 0) {
                continue;
            }
            foreach ((array) $values as $value) {
                if ($value !== null && strpbrk($value, "\r\n") !== false) {
                    continue;
                }
                $head .= "{$name}: {$value}\r\n";
            }
        }

        if ($protocolVersion === '1.0' || $shouldClose) {
            $head .= "Connection: close\r\n";
        }

        if ($protocolVersion !== '1.0' && $chunked) {
            $head .= "Transfer-Encoding: chunked\r\n";
        }

        return $head . "\r\n";
    }
}

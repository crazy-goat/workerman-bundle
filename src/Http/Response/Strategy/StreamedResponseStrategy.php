<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http\Response\Strategy;

use CrazyGoat\WorkermanBundle\Exception\StreamAbortedException;
use CrazyGoat\WorkermanBundle\Http\ConnectionIntent;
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

    private const ABORT_GUARD_SIZE = 4194304;

    private const SINGLE_WRITE_FUNCTIONS = ['ob_flush', 'ob_end_flush', 'ob_get_flush', 'printf', 'vprintf', 'fwrite', 'fputs', 'fputcsv'];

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
        if ($connection->context instanceof \stdClass) {
            $connection->context->directStatus = $response->getStatusCode();
            $connection->context->directBytes = 0;
        }

        $shouldClose = $shouldClose || ConnectionIntent::responseAsksToClose($headers);

        $headOnlyResponse = $this->convertBodylessOrHead($response, $headers, $connection, $protocolVersion, $requestMethod, $shouldClose);
        if ($headOnlyResponse instanceof \Workerman\Protocols\Http\Response) {
            return $headOnlyResponse;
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

        $head = $this->buildHeaderString($this->withSessionCookie($headers, $connection), $response->getStatusCode(), $protocolVersion, $shouldClose);
        $send($head);

        if ($connection->context instanceof \stdClass) {
            $connection->context->responseSentDirectly = true;
        }

        $frame = static fn(string $chunk): string => $isHttp10
            ? $chunk
            : dechex(strlen($chunk)) . "\r\n{$chunk}\r\n";

        $initialLevel = ob_get_level();

        $this->startOutputBuffers(static function (string $chunk) use ($connection, $send, $frame, &$dropped): bool {
            if ($chunk !== '') {
                $send($frame($chunk));
                if (!$dropped && $connection->context instanceof \stdClass) {
                    $connection->context->directBytes += \strlen($chunk);
                }
            }

            return $dropped;
        }, $sendChunkSize);

        try {
            $this->sendContent($response, $initialLevel);
        } catch (\Throwable $error) {
            $this->failDroppedConnection($dropped, $connection);

            throw $error;
        }

        if (!$isHttp10) {
            $send("0\r\n\r\n");
        }

        if ($connection->context instanceof \stdClass) {
            $connection->context->responseSentDirectly = true;
        }

        $this->failDroppedConnection($dropped, $connection);

        return new WorkermanResponse($response->getStatusCode(), $headers, '');
    }

    private function sendContent(SymfonyResponse $response, int $initialLevel): void
    {
        try {
            $response->sendContent();

            while (ob_get_level() > $initialLevel) {
                ob_end_flush();
            }
        } catch (\Throwable $e) {
            try {
                $this->rethrowUnlessAbort($e);
                unset($e);
            } finally {
                while (ob_get_level() > $initialLevel) {
                    ob_end_clean();
                }
            }
        }
    }

    /**
     * @param \Closure(string): bool $sendChunk
     */
    private function startOutputBuffers(\Closure $sendChunk, int $sendChunkSize): void
    {
        $guardSize = max(self::ABORT_GUARD_SIZE, 2 * $sendChunkSize);

        $handler = static function (string $chunk, int $phase) use ($sendChunk, $guardSize): string {
            if (($phase & PHP_OUTPUT_HANDLER_CLEAN) !== 0) {
                return '';
            }

            $isCut = $sendChunk($chunk);
            $isLastCall = ($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0;

            if ($isCut && !$isLastCall && strlen($chunk) < $guardSize && self::canThrowFromHandler()) {
                throw new StreamAbortedException();
            }

            return '';
        };

        if (!ob_start(static fn(): string => '', 1) || !ob_start(null, $guardSize) || !ob_start($handler, $sendChunkSize)) {
            throw new \RuntimeException('Failed to start output buffering');
        }
    }

    private static function canThrowFromHandler(): bool
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        if (isset($trace[1]['file'])) {
            return true;
        }

        return !isset($trace[2]['class']) && in_array($trace[2]['function'] ?? '', self::SINGLE_WRITE_FUNCTIONS, true);
    }

    private function rethrowUnlessAbort(\Throwable $e): void
    {
        for ($cause = $e; $cause instanceof \Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof StreamAbortedException) {
                if ($cause !== $e) {
                    $this->logger->warning('The stream callback threw after the response was cut.', [
                        'exception_class' => $e::class,
                        'exception_message' => $e->getMessage(),
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                    ]);
                }

                return;
            }
        }

        throw $e;
    }

    /**
     * @param array<string, string|list<string|null>> $headers
     */
    private function convertBodylessOrHead(SymfonyResponse $response, array $headers, TcpConnection $connection, string $protocolVersion, string $requestMethod, bool $shouldClose): ?WorkermanResponse
    {
        if ($this->isBodylessStatus($response->getStatusCode())) {
            return $this->convertBodyless($response, $headers, $connection, $protocolVersion, $shouldClose);
        }

        if (strcasecmp($requestMethod, 'HEAD') === 0) {
            return $this->convertHead($response, $headers, $connection, $protocolVersion, $shouldClose);
        }

        return null;
    }

    private function failDroppedConnection(bool $dropped, TcpConnection $connection): void
    {
        if (!$dropped) {
            return;
        }

        $this->logger->warning('Streamed response was cut: the send buffer is full or the connection is closed. The connection is closed.');
        $connection->destroy();
    }

    private function isBodylessStatus(int $statusCode): bool
    {
        return $statusCode < 200 || $statusCode === 204 || $statusCode === 304;
    }

    /**
     * @param array<string, string|list<string|null>> $headers
     */
    private function convertBodyless(SymfonyResponse $response, array $headers, TcpConnection $connection, string $protocolVersion, bool $shouldClose = false): WorkermanResponse
    {
        $head = $this->buildHeaderString($this->withSessionCookie($headers, $connection), $response->getStatusCode(), $protocolVersion, $shouldClose, false);
        $connection->send($head, true);

        if ($connection->context instanceof \stdClass) {
            $connection->context->responseSentDirectly = true;
        }

        return new WorkermanResponse($response->getStatusCode(), $headers, '');
    }

    /**
     * @param array<string, string|list<string|null>> $headers
     */
    private function convertHead(SymfonyResponse $response, array $headers, TcpConnection $connection, string $protocolVersion, bool $shouldClose = false): WorkermanResponse
    {
        $head = $this->buildHeaderString($this->withSessionCookie($headers, $connection), $response->getStatusCode(), $protocolVersion, $shouldClose);
        $connection->send($head, true);

        if ($connection->context instanceof \stdClass) {
            $connection->context->responseSentDirectly = true;
        }

        return new WorkermanResponse($response->getStatusCode(), $headers, '');
    }

    /**
     * @param array<string, string|list<string|null>> $headers
     * @return array<string, string|list<string|null>>
     */
    private function withSessionCookie(array $headers, TcpConnection $connection): array
    {
        $cookies = (array) ($connection->headers['Set-Cookie'] ?? []);
        unset($connection->headers['Set-Cookie']);
        if ($cookies === []) {
            return $headers;
        }

        $headers['Set-Cookie'] = [...array_values((array) ($headers['Set-Cookie'] ?? [])), ...array_values(array_filter($cookies, is_string(...)))];

        return $headers;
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

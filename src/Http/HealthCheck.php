<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http;

use CrazyGoat\WorkermanBundle\Http\Response\Strategy\HeadResponse;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http;
use Workerman\Protocols\Http\Response;
use Workerman\Worker;

/**
 * @internal
 * @see docs/health-check.md
 */
final readonly class HealthCheck
{
    private function __construct(private \Closure $next, private string $path, private ?AccessLog $accessLog)
    {
    }

    public static function decorate(callable $next, mixed $path, ?AccessLog $accessLog = null): callable
    {
        if (!\is_string($path) || $path === '') {
            return $next;
        }

        return new self($next(...), $path, $accessLog?->logsHealthChecks === true ? $accessLog : null);
    }

    public function __invoke(TcpConnection $connection, Request $request): void
    {
        $method = $request->method();
        if (($method !== 'GET' && $method !== 'HEAD') || explode('?', $request->uri(), 2)[0] !== $this->path) {
            ($this->next)($connection, $request);

            return;
        }

        $this->accessLog?->begin($connection);
        $stopping = Worker::getStatus() === Worker::STATUS_SHUTDOWN;
        $close = $stopping || ConnectionIntent::shouldClose($request);
        $status = $stopping ? 503 : 200;
        $body = $stopping ? "Stopping\n" : "OK\n";
        $headers = ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store'];
        if ($close) {
            $headers['Connection'] = 'close';
        }

        $response = $method === 'HEAD'
            ? new HeadResponse($status, $headers, \strlen($body))
            : new Response($status, $headers, $body);
        $response->withProtocolVersion($request->protocolVersion());
        DateHeader::addTo($response);
        RequestId::addTo($response);

        $connection->headers = [];
        $connection->send(Http::encode($response, $connection), true);
        $this->accessLog?->record($response);
        $this->accessLog?->write($connection, $request);

        if ($close) {
            FileStream::closeAfter($connection);
        }
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Middleware;

use CrazyGoat\WorkermanBundle\Exception\CompressionMiddlewareException;
use CrazyGoat\WorkermanBundle\Http\AcceptEncoding;
use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\HeadResponse;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\NotModifiedResponse;
use Workerman\Protocols\Http\Response;

final readonly class CompressionMiddleware implements MiddlewareInterface
{
    private const DEFAULT_TYPES = [
        'text/html',
        'text/plain',
        'text/css',
        'text/xml',
        'text/javascript',
        'application/javascript',
        'application/json',
        'application/xml',
        'image/svg+xml',
    ];

    /** @var list<string> */
    private array $types;

    /**
     * @param string[] $types
     * @throws CompressionMiddlewareException
     */
    public function __construct(
        private int $minSize = 1024,
        private int $level = 6,
        array $types = self::DEFAULT_TYPES,
    ) {
        if (!\function_exists('gzencode')) {
            throw new CompressionMiddlewareException('CompressionMiddleware needs the PHP extension ext-zlib. Install it, or remove the middleware from "workerman.servers[].middlewares".');
        }
        if ($minSize < 0) {
            throw new CompressionMiddlewareException(sprintf('$minSize must be 0 or more, %d given.', $minSize));
        }
        if ($level < 1 || $level > 9) {
            throw new CompressionMiddlewareException(sprintf('$level must be from 1 to 9, %d given.', $level));
        }
        if ($types === []) {
            throw new CompressionMiddlewareException('$types must not be empty.');
        }
        $this->types = array_values(array_map($this->normalizeType(...), $types));
    }

    public function __invoke(Request $request, callable $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() === 304 && !$response instanceof NotModifiedResponse) {
            $response = $this->copy($response);
            $this->handleNotModified($request, $response);

            return $response;
        }

        if (!$this->isCompressible($response)) {
            return $response;
        }

        $response = $this->copy($response);
        $this->addVary($response);

        if (strcasecmp($request->method(), 'HEAD') === 0
            || \strlen($response->rawBody()) <= $this->minSize
            || $this->headerValues($response, 'Transfer-Encoding') !== []
            || !$this->acceptsGzip($request)
        ) {
            return $response;
        }

        $this->compress($response);

        return $response;
    }

    private function normalizeType(mixed $type): string
    {
        if (!\is_string($type)) {
            throw new CompressionMiddlewareException(sprintf('$types must contain only strings, %s given.', get_debug_type($type)));
        }

        $normalized = strtolower(trim($type));
        if (preg_match('~^[a-z0-9!#$&^_.+-]+/[a-z0-9!#$&^_.+-]+$~', $normalized) !== 1) {
            throw new CompressionMiddlewareException(sprintf('$types must contain media types like "text/html", without wildcards or parameters, "%s" given.', $type));
        }

        return $normalized;
    }

    private function copy(Response $response): Response
    {
        return clone $response;
    }

    private function isCompressible(Response $response): bool
    {
        $status = $response->getStatusCode();

        return !$this->isFile($response)
            && $status >= 200 && !\in_array($status, [204, 206, 304], true)
            && $this->headerValues($response, 'Content-Encoding') === []
            && $this->headerValues($response, 'Content-Range') === []
            && !\in_array('no-transform', $this->tokens($response, 'Cache-Control'), true)
            && $this->hasListedType($response);
    }

    private function isFile(Response $response): bool
    {
        return $response->file !== null
            || ($response instanceof HeadResponse && ($response->ofFile || $this->headerValues($response, 'Accept-Ranges') !== []));
    }

    private function hasListedType(Response $response): bool
    {
        $contentType = $this->headerValues($response, 'Content-Type')[0] ?? 'text/html';
        $type = strtolower(trim(explode(';', $contentType, 2)[0]));

        return $type !== 'text/event-stream' && \in_array($type, $this->types, true);
    }

    private function acceptsGzip(Request $request): bool
    {
        $header = $request->header('accept-encoding');
        if (!\is_string($header)) {
            return false;
        }

        $qualities = AcceptEncoding::qualities($header);
        $gzip = $qualities['gzip'] ?? $qualities['*'] ?? 0.0;

        return $gzip > 0.0 && $gzip >= ($qualities['identity'] ?? 0.0);
    }

    private function compress(Response $response): void
    {
        $body = gzencode($response->rawBody(), $this->level);
        if ($body === false) {
            return;
        }

        $response->withBody($body);
        $this->removeHeader($response, 'Content-Length');
        $this->removeHeader($response, 'Accept-Ranges');
        $response->header('Content-Encoding', 'gzip');
        $this->weakenEtag($response);
    }

    private function handleNotModified(Request $request, Response $response): void
    {
        $etag = $this->headerValues($response, 'ETag')[0] ?? null;
        if ($etag === null || ($this->headerValues($response, 'Content-Type') !== [] && !$this->hasListedType($response))) {
            return;
        }

        $this->addVary($response);

        $ifNoneMatch = $request->header('if-none-match');
        if (!\is_string($ifNoneMatch)) {
            return;
        }

        preg_match_all('~(?:W/)?"[^"]*"|[^,\s]+~', $ifNoneMatch, $matches);
        if (\in_array('W/' . $etag, $matches[0], true)) {
            $this->weakenEtag($response);
        }
    }

    private function weakenEtag(Response $response): void
    {
        $etag = $this->headerValues($response, 'ETag')[0] ?? null;
        if ($etag === null || str_starts_with($etag, 'W/')) {
            return;
        }

        $this->removeHeader($response, 'ETag');
        $response->header('ETag', 'W/' . $etag);
    }

    private function addVary(Response $response): void
    {
        $vary = [];
        foreach ($this->headerValues($response, 'Vary') as $value) {
            foreach (explode(',', $value) as $name) {
                $name = trim($name);
                if ($name !== '') {
                    $vary[strtolower($name)] ??= $name;
                }
            }
        }
        if (!isset($vary['*'])) {
            $vary['accept-encoding'] ??= 'Accept-Encoding';
        }

        $this->removeHeader($response, 'Vary');
        $response->header('Vary', implode(', ', $vary));
    }

    /**
     * @return list<string>
     */
    private function tokens(Response $response, string $name): array
    {
        return array_map(
            static fn(string $token): string => strtolower(trim($token)),
            explode(',', implode(',', $this->headerValues($response, $name))),
        );
    }

    /**
     * @return list<string>
     */
    private function headerValues(Response $response, string $name): array
    {
        $values = [];
        foreach ($response->getHeaders() as $header => $value) {
            if (strcasecmp((string) $header, $name) === 0) {
                array_push($values, ...array_values((array) $value));
            }
        }

        return array_map(strval(...), $values);
    }

    private function removeHeader(Response $response, string $name): void
    {
        foreach (array_keys($response->getHeaders()) as $header) {
            if (strcasecmp((string) $header, $name) === 0) {
                $response->withoutHeader((string) $header);
            }
        }
    }
}

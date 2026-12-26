<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Workerman\Protocols\Http\Response as WorkermanResponse;

/**
 * @internal
 */
final readonly class XSendfile
{
    private const CLIENT_HEADERS = ['X-Sendfile-Type', 'X-Accel-Mapping'];

    private const HAND_OFF_HEADERS = ['X-Sendfile', 'X-Accel-Redirect'];

    private const DEFAULT_CONTENT_TYPE = '~^text/html; charset=[^;]+$~i';

    /** @var list<string> */
    private array $realRoots;

    /**
     * @param list<string> $roots
     */
    public function __construct(
        private bool $enabled,
        private string $header,
        array $roots,
        private LoggerInterface $logger = new NullLogger(),
    ) {
        $this->realRoots = $enabled ? $this->resolveRoots($roots) : [];
    }

    public static function rootError(string $root): ?string
    {
        if (!str_starts_with($root, '/') || str_contains($root, "\0")) {
            return 'is not an absolute path';
        }

        $real = realpath($root);
        if ($real === false || !is_dir($real)) {
            return 'does not exist or is not a directory';
        }

        return $real === '/' ? 'is the root of the file system' : null;
    }

    public function removeClientHeaders(Request $request): void
    {
        if (!$this->enabled) {
            return;
        }

        foreach (self::CLIENT_HEADERS as $name) {
            $request->headers->remove($name);
            $request->server->remove('HTTP_' . strtoupper(strtr($name, '-', '_')));
        }
    }

    public function apply(Response $response, Request $request): Response
    {
        if (!$this->enabled || !$this->hasHandOffHeader($response)) {
            return $response;
        }

        $values = $response->headers->all($this->header);
        $clean = clone $response;
        foreach (self::HAND_OFF_HEADERS as $name) {
            $clean->headers->remove($name);
        }

        if ($clean instanceof BinaryFileResponse) {
            $this->removeClientHeaders($request);

            return $clean;
        }

        if (!$response->headers->has($this->header) || $clean->getStatusCode() !== Response::HTTP_OK) {
            return $clean;
        }

        $path = \count($values) === 1 ? $this->resolve((string) $values[0]) : null;
        if ($path === null) {
            $this->logger->warning('x_sendfile: no file sent, the header does not name one readable file under the roots', [
                'header' => $this->header,
                'values' => $values,
            ]);

            return $this->notFound($clean);
        }

        return $this->fileResponse($path, $clean);
    }

    private function hasHandOffHeader(Response $response): bool
    {
        foreach (self::HAND_OFF_HEADERS as $name) {
            if ($response->headers->has($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $roots
     * @return list<string>
     */
    private function resolveRoots(array $roots): array
    {
        clearstatcache(true);
        $realRoots = [];
        foreach ($roots as $root) {
            $error = self::rootError($root);
            if ($error !== null) {
                $this->logger->warning('x_sendfile: no file is sent from a root that is not usable', [
                    'root' => $root,
                    'reason' => $error,
                ]);

                continue;
            }

            $realRoots[] = rtrim((string) realpath($root), '/') . '/';
        }

        return $realRoots;
    }

    private function resolve(string $path): ?string
    {
        if (!str_starts_with($path, '/')
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
            || \in_array('..', explode('/', $path), true)
        ) {
            return null;
        }

        clearstatcache(true);
        $real = realpath($path);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            return null;
        }

        foreach ($this->realRoots as $root) {
            if (str_starts_with($real, $root)) {
                return $real;
            }
        }

        return null;
    }

    private function fileResponse(string $path, Response $source): BinaryFileResponse
    {
        $file = new BinaryFileResponse($path, Response::HTTP_OK, [], false, null, false, false);
        $file->headers = clone $source->headers;

        foreach (['Content-Length', 'Content-Range', 'Accept-Ranges', 'Transfer-Encoding'] as $name) {
            $file->headers->remove($name);
        }

        if (!$file->headers->has('Last-Modified')) {
            $file->setAutoLastModified();
        }

        $contentType = $file->headers->get('Content-Type');
        if ($contentType === null || preg_match(self::DEFAULT_CONTENT_TYPE, $contentType) === 1) {
            $extension = strtolower(pathinfo($path, \PATHINFO_EXTENSION));
            $file->headers->set('Content-Type', (new WorkermanResponse())->getMimeType($extension));
        }

        return $file;
    }

    private function notFound(Response $source): Response
    {
        $response = new Response('Not Found', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain; charset=UTF-8']);
        foreach ($source->headers->getCookies() as $cookie) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }
}

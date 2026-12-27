<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http;

use CrazyGoat\WorkermanBundle\PharHelper;
use Symfony\Component\HttpFoundation\Exception\ConflictingHeadersException;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Response;
use Workerman\Worker;

/**
 * @internal
 * @see docs/access-log.md
 */
final class AccessLog
{
    private const MAX_PATH_LENGTH = 2048;

    private int $startedAt = 0;

    private int $status = 500;

    private int $bytes = 0;

    private bool $failureReported = false;

    public function __construct(
        private readonly string $file,
        private readonly string $serverName,
        public readonly bool $logsHealthChecks = true,
    ) {
    }

    public static function fromConfig(mixed $config, string $serverName, string $projectDir): ?self
    {
        $path = \is_array($config) ? ($config['path'] ?? null) : null;
        if (!\is_array($config) || !\is_string($path) || $path === '') {
            return null;
        }

        if (!str_starts_with($path, 'php://')) {
            $path = PharHelper::resolveRuntimePath($path, $projectDir);
            if (!is_dir(\dirname($path))) {
                @mkdir(\dirname($path), 0700, true);
            }
        }

        return new self($path, $serverName, (bool) ($config['health_checks'] ?? true));
    }

    public static function attach(mixed $config, string $serverName, string $projectDir, callable $handler): ?self
    {
        $log = self::fromConfig($config, $serverName, $projectDir);
        if (!$log instanceof self) {
            return null;
        }

        if ($handler instanceof HttpRequestHandler) {
            $handler->withAccessLog($log);
        } else {
            Worker::log(sprintf('[WARN] The server "%s": "access_log" has no effect for the requests of your "workerman.http_request_handler".', $serverName));
        }

        return $log;
    }

    public function begin(TcpConnection $connection): void
    {
        if ($connection->context instanceof \stdClass) {
            unset($connection->context->directStatus, $connection->context->directBytes);
        }

        $this->startedAt = (int) hrtime(true);
        $this->status = 500;
        $this->bytes = 0;
    }

    public function record(Response $response): void
    {
        $this->status = $response->getStatusCode();

        $file = $response->file;
        if ($file === null) {
            $this->bytes = \strlen($response->rawBody());

            return;
        }

        $this->bytes = $file['length'] > 0 ? $file['length'] : max(0, (int) @filesize($file['file']) - $file['offset']);
    }

    public function write(TcpConnection $connection, Request $request): void
    {
        $context = $connection->context instanceof \stdClass ? $connection->context : null;

        $id = RequestId::current();
        $line = sprintf(
            "%s %s \"%s %s\" %d %d %.3f%s\n",
            date(\DATE_ATOM),
            $this->escape($this->clientAddress($connection, $request)),
            $this->escape($request->method()),
            substr($this->escape(explode('?', $request->uri(), 2)[0]), 0, self::MAX_PATH_LENGTH),
            $context->directStatus ?? $this->status,
            $context->directBytes ?? $this->bytes,
            ((int) hrtime(true) - $this->startedAt) / 1_000_000,
            $id === null ? '' : ' ' . $id,
        );

        $umask = umask(0027);
        try {
            $written = @file_put_contents($this->file, $line, \FILE_APPEND);
        } finally {
            umask($umask);
        }

        if ($written !== \strlen($line) && !$this->failureReported) {
            $this->failureReported = true;
            Worker::log(sprintf(
                '[WARN] The server "%s" cannot write its access log "%s": %s. This worker reports it only one time.',
                $this->serverName,
                $this->file,
                error_get_last()['message'] ?? 'unknown error',
            ));
        }
    }

    private function clientAddress(TcpConnection $connection, Request $request): string
    {
        $peer = $connection->getRemoteIp() ?: '127.0.0.1';
        if (SymfonyRequest::getTrustedProxies() === []) {
            return $peer;
        }

        $proxied = new SymfonyRequest(server: ['REMOTE_ADDR' => $peer]);
        foreach (['Forwarded', 'X-Forwarded-For'] as $name) {
            $value = $request->header(strtolower($name));
            if (\is_string($value)) {
                $proxied->headers->set($name, $value);
            }
        }

        try {
            return $proxied->getClientIp() ?? $peer;
        } catch (ConflictingHeadersException) {
            return $peer;
        }
    }

    private function escape(string $value): string
    {
        return (string) preg_replace_callback(
            '/[^\x21-\x7e]|["\\\\]/',
            static fn(array $match): string => sprintf('\x%02X', \ord($match[0])),
            $value,
        );
    }
}

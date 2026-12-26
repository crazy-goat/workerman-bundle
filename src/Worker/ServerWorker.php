<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Exception\InvalidMiddlewareException;
use CrazyGoat\WorkermanBundle\Http\EarlyHints;
use CrazyGoat\WorkermanBundle\Http\HttpRequestHandler;
use CrazyGoat\WorkermanBundle\Http\MiddlewareDispatchInterface;
use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Http\StaticFileHandlerInterface;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
use CrazyGoat\WorkermanBundle\PharHelper;
use CrazyGoat\WorkermanBundle\Reboot\Strategy\MaxJobsRebootStrategy;
use CrazyGoat\WorkermanBundle\Utils;
use Symfony\Component\HttpKernel\KernelInterface;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http;
use Workerman\Timer;
use Workerman\Worker;

/**
 * @phpstan-type ServerConfig array{
 *     name: string,
 *     listen?: string|null,
 *     local_cert?: string|null,
 *     local_pk?: string|null,
 *     processes?: int|null,
 *     reuse_port?: bool,
 *     socket_mode?: mixed,
 *     socket_user?: mixed,
 *     socket_group?: mixed,
 *     body_size_cap?: int|null,
 *     early_hints?: bool,
 *     // @deprecated since 0.9.3, removed in 1.0 — use StaticFilesMiddleware instead
 *     serve_files?: bool,
 *     // @deprecated since 0.9.3, removed in 1.0 — use StaticFilesMiddleware instead
 *     root_dir?: string|null,
 *     middlewares?: list<string>,
 *     // @deprecated since 0.9.3, removed in 1.0 — use StaticFilesMiddleware instead
 *     static_files?: array{allowed_extensions?: list<string>},
 * }
 */
final readonly class ServerWorker
{
    private const PROCESS_TITLE = '[Server]';

    private RestartBackoff $restartBackoff;

    /**
     * @param ServerConfig $serverConfig
     * @param mixed[]      $restartConfig
     * @param array{requests: int, dispersion?: int}|null $maxRequestsOverride
     */
    public function __construct(
        KernelFactory $kernelFactory,
        ?string       $user,
        ?string       $group,
        array         $serverConfig,
        int           $connectionTimeout = 120,
        int           $keepaliveTimeout = 30,
        array         $restartConfig = [],
        string        $runtimeDir = '',
        private ?array $maxRequestsOverride = null,
    ) {
        $this->restartBackoff = RestartBackoff::fromConfig($runtimeDir, $restartConfig);

        $listen = $serverConfig['listen'] ?? '';
        assert(is_string($listen));

        $scheme = ListenScheme::fromListen($listen);
        $worker = $scheme === ListenScheme::HttpUnix
            ? $this->createUnixSocketWorker($kernelFactory, $listen, $serverConfig)
            : $this->createNetworkWorker($scheme, $listen, $serverConfig);
        $worker->name = sprintf('%s %s', self::PROCESS_TITLE, $serverConfig['name']);
        $worker->user = $user ?? '';
        $worker->group = $group ?? '';
        $worker->count = $serverConfig['processes'] ?? Utils::cpuCount() * 2;
        $worker->transport = $scheme->transport();
        $worker->reusePort = (bool) ($serverConfig['reuse_port'] ?? false);

        $worker->onClose = function (TcpConnection $connection): void {
            $connection->context = null;
        };
        $worker->onConnect = $this->connectHandler($serverConfig['body_size_cap'] ?? null);
        $worker->onWorkerReload = $this->workerReloadHandler($serverConfig);
        $worker->onWorkerStart = $this->workerStartHandler($kernelFactory, $serverConfig, $connectionTimeout, $keepaliveTimeout);
    }

    /**
     * @param ServerConfig $serverConfig
     */
    private function createNetworkWorker(ListenScheme $scheme, string $listen, array $serverConfig): Worker
    {
        $listen = str_replace($scheme->value . '://', $scheme->workermanPrefix(), $listen);
        $context = $scheme->requiresSslContext() ? $this->createSslContext($serverConfig) : [];

        return new Worker($listen, $context);
    }

    /**
     * @param ServerConfig $serverConfig
     */
    private function createUnixSocketWorker(KernelFactory $kernelFactory, string $listen, array $serverConfig): UnixSocketWorker
    {
        $path = substr($listen, strlen(ListenScheme::HttpUnix->value . '://'));
        $worker = new UnixSocketWorker(
            PharHelper::resolveRuntimePath($path, $kernelFactory->getProjectDir()),
            $serverConfig,
        );
        $worker->protocol = Http::class;

        return $worker;
    }

    private function connectHandler(?int $bodySizeCap): \Closure
    {
        return function (TcpConnection $connection) use ($bodySizeCap): void {
            if ($bodySizeCap !== null) {
                $connection->maxPackageSize = $bodySizeCap;
            }

            $connection->context ??= new \stdClass();
            $connection->context->lastActivity = time();
            $connection->context->requestCompleted = false;

            $connection->errorHandler = $this->connectionErrorHandler($connection);
        };
    }

    private function connectionErrorHandler(TcpConnection $connection): \Closure
    {
        return function (\Throwable $e) use ($connection): void {
            error_log(sprintf(
                'Unhandled throwable escaped HttpRequestHandler; closing connection: %s in %s:%d',
                $e->getMessage(),
                $e->getFile(),
                $e->getLine(),
            ));

            $connection->close();
        };
    }

    /**
     * @param ServerConfig $serverConfig
     */
    private function workerReloadHandler(array $serverConfig): \Closure
    {
        return function (Worker $worker) use ($serverConfig): void {
            $this->restartBackoff->forget($this->restartBackoffKey($serverConfig, $worker));
        };
    }

    /**
     * @param ServerConfig $serverConfig
     */
    private function workerStartHandler(KernelFactory $kernelFactory, array $serverConfig, int $connectionTimeout, int $keepaliveTimeout): \Closure
    {
        return function (Worker $worker) use ($connectionTimeout, $kernelFactory, $keepaliveTimeout, $serverConfig): void {
            Http::requestClass(Request::class);
            EarlyHints::configure($serverConfig['early_hints'] ?? false);

            $this->armIdleConnectionSweeper($worker, $connectionTimeout, $keepaliveTimeout);

            $serveFiles = $serverConfig['serve_files'] ?? false;
            $rootDir = $serveFiles ? $serverConfig['root_dir'] ?? null : null;

            $this->restartBackoff->beforeStart(
                $this->restartBackoffKey($serverConfig, $worker),
                'HTTP server',
                $serverConfig['name'],
                static fn(string $message) => $worker->log($message),
            );

            $worker->log(sprintf('%s "%s" started', $worker->name, $serverConfig['name']));
            $kernel = $kernelFactory->createKernel();
            $kernel->boot();

            $handler = $this->configureHandler($kernel, $serverConfig, $rootDir);
            $this->applyMaxRequestsOverride($handler, $worker);

            $worker->onMessage = $this->messageHandler($handler);
        };
    }

    /**
     * @param ServerConfig $serverConfig
     */
    private function restartBackoffKey(array $serverConfig, Worker $worker): string
    {
        return sprintf(
            'server:%s:%s:%d',
            $serverConfig['name'],
            (string) ($serverConfig['listen'] ?? ''),
            $worker->id,
        );
    }

    private function messageHandler(callable $handler): \Closure
    {
        return function (TcpConnection $connection, Request $request) use ($handler): void {
            try {
                $handler($connection, $request);
            } finally {
                $request->resetHeaders();
            }

            if ($connection->context instanceof \stdClass) {
                $connection->context->lastActivity = time();
                $connection->context->requestCompleted = true;
            }
        };
    }

    private function armIdleConnectionSweeper(Worker $worker, int $connectionTimeout, int $keepaliveTimeout): void
    {
        $timeouts = array_filter(
            [$connectionTimeout, $keepaliveTimeout],
            static fn(int $timeout): bool => $timeout > 0,
        );
        if ($timeouts === []) {
            return;
        }

        $sweepInterval = max(1, intdiv(min($timeouts), 4));
        Timer::add($sweepInterval, static function () use ($connectionTimeout, $keepaliveTimeout, $worker): void {
            $now = time();
            foreach ($worker->connections as $connection) {
                self::sweepConnection($connection, $now, $connectionTimeout, $keepaliveTimeout);
            }
        }, [], true);
    }

    private static function sweepConnection(TcpConnection $connection, int $now, int $connectionTimeout, int $keepaliveTimeout): void
    {
        if (!$connection->context instanceof \stdClass) {
            return;
        }

        if ($connection->getStatus() === TcpConnection::STATUS_CLOSING) {
            self::sweepClosingConnection($connection, $connection->context, $now, $connectionTimeout, $keepaliveTimeout);

            return;
        }

        $isSending = ($connection->context->streamSending ?? false) === true
            || $connection->getSendBufferQueueSize() > 0;
        if ($isSending && $connection->bytesWritten !== ($connection->context->lastBytesWritten ?? null)) {
            $connection->context->lastBytesWritten = $connection->bytesWritten;
            $connection->context->lastActivity = $now;

            return;
        }

        if (($connection->context->requestCompleted ?? false) === true && $connection->getRecvBufferQueueSize() > 0) {
            $connection->context->requestCompleted = false;
            $connection->context->lastActivity = $now;
        }

        $lastActivity = $connection->context->lastActivity ?? null;
        $requestCompleted = $connection->context->requestCompleted ?? false;
        if (!is_int($lastActivity)) {
            return;
        }

        $timeout = $requestCompleted ? $keepaliveTimeout : $connectionTimeout;
        if ($timeout > 0 && $now - $lastActivity >= $timeout) {
            $connection->close();
        }
    }

    private static function sweepClosingConnection(TcpConnection $connection, \stdClass $context, int $now, int $connectionTimeout, int $keepaliveTimeout): void
    {
        if ($connection->bytesWritten !== ($context->closingBytesWritten ?? null)) {
            $context->closingBytesWritten = $connection->bytesWritten;
            $context->closingProgressAt = $now;

            return;
        }

        $timeout = ($context->requestCompleted ?? false) === true ? $keepaliveTimeout : $connectionTimeout;
        if ($now - $context->closingProgressAt >= ($timeout ?: max($connectionTimeout, $keepaliveTimeout))) {
            $connection->destroy();
        }
    }

    /**
     * @param ServerConfig $serverConfig
     */
    private function configureHandler(
        KernelInterface $kernel,
        array           $serverConfig,
        ?string         $rootDir,
    ): callable {
        $callable = $kernel->getContainer()->get('workerman.http_request_handler');
        assert(is_callable($callable));

        $middlewares = array_map(function (string $middleware) use ($kernel): MiddlewareInterface {
            $service = $kernel->getContainer()->get($middleware);
            if (!$service instanceof MiddlewareInterface) {
                throw new InvalidMiddlewareException(sprintf('Service "%s" must implement "%s"', $middleware, MiddlewareInterface::class));
            }

            return $service;
        }, $serverConfig['middlewares'] ?? []);

        if ($callable instanceof StaticFileHandlerInterface) {
            $callable->withStaticFileConfig($serverConfig['static_files'] ?? []);
            $callable->withRootDirectory($rootDir);
        }

        if ($callable instanceof MiddlewareDispatchInterface && $middlewares !== []) {
            $callable->withMiddlewares(...$middlewares);
        }

        return $callable;
    }

    private function applyMaxRequestsOverride(callable $handler, Worker $worker): void
    {
        if ($this->maxRequestsOverride === null) {
            return;
        }

        if (!$handler instanceof HttpRequestHandler) {
            $worker->log('[WARN] --max-requests has no effect: "workerman.http_request_handler" is not the handler of the bundle.');

            return;
        }

        $handler->overrideRebootStrategy('workerman.max_requests_reboot_strategy', new MaxJobsRebootStrategy(
            $this->maxRequestsOverride['requests'],
            $this->maxRequestsOverride['dispersion'] ?? 0,
        ));
    }

    /**
     * @param ServerConfig $serverConfig
     * @return array{ssl: array{local_cert: string, local_pk: string}}
     */
    private function createSslContext(array $serverConfig): array
    {
        $cert = $serverConfig['local_cert'] ?? null;
        $key = $serverConfig['local_pk'] ?? null;

        if (!is_string($cert) || $cert === '') {
            throw new \InvalidArgumentException(
                'SSL configuration requires "local_cert" option for HTTPS server.',
            );
        }

        if (!is_string($key) || $key === '') {
            throw new \InvalidArgumentException(
                'SSL configuration requires "local_pk" option for HTTPS server.',
            );
        }

        if (is_link($cert)) {
            throw new \InvalidArgumentException(
                sprintf('SSL certificate path must not be a symlink: %s', $cert),
            );
        }

        if (is_link($key)) {
            throw new \InvalidArgumentException(
                sprintf('SSL private key path must not be a symlink: %s', $key),
            );
        }

        if (!is_file($cert)) {
            throw new \InvalidArgumentException(
                sprintf('SSL certificate path must be a regular file: %s', $cert),
            );
        }

        if (!is_file($key)) {
            throw new \InvalidArgumentException(
                sprintf('SSL private key path must be a regular file: %s', $key),
            );
        }

        if (!is_readable($cert)) {
            throw new \InvalidArgumentException(
                sprintf('SSL certificate file is not readable: %s', $cert),
            );
        }

        if (!is_readable($key)) {
            throw new \InvalidArgumentException(
                sprintf('SSL private key file is not readable: %s', $key),
            );
        }

        $certContents = file_get_contents($cert);
        if ($certContents === false) {
            throw new \InvalidArgumentException(
                sprintf('SSL certificate file could not be read: %s', $cert),
            );
        }

        $x509 = @\openssl_x509_read($certContents);
        if ($x509 === false) {
            throw new \InvalidArgumentException(
                sprintf('SSL certificate is not a valid X.509 certificate: %s', $cert),
            );
        }

        $keyContents = file_get_contents($key);
        if ($keyContents === false) {
            throw new \InvalidArgumentException(
                sprintf('SSL private key file could not be read: %s', $key),
            );
        }

        $privateKey = \openssl_pkey_get_private($keyContents);
        if ($privateKey === false) {
            throw new \InvalidArgumentException(
                sprintf('SSL private key is not a valid private key: %s', $key),
            );
        }

        if (!\openssl_x509_check_private_key($x509, $privateKey)) {
            throw new \InvalidArgumentException(
                sprintf('SSL certificate and private key do not match: %s and %s', $cert, $key),
            );
        }

        return [
            'ssl' => [
                'local_cert' => $cert,
                'local_pk' => $key,
            ],
        ];
    }
}

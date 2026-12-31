<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Exception\InvalidMiddlewareException;
use CrazyGoat\WorkermanBundle\Handover\Handover;
use CrazyGoat\WorkermanBundle\Handover\HandoverWorker;
use CrazyGoat\WorkermanBundle\Http\AccessLog;
use CrazyGoat\WorkermanBundle\Http\EarlyHints;
use CrazyGoat\WorkermanBundle\Http\FileStream;
use CrazyGoat\WorkermanBundle\Http\HealthCheck;
use CrazyGoat\WorkermanBundle\Http\HttpRequestHandler;
use CrazyGoat\WorkermanBundle\Http\MiddlewareDispatchInterface;
use CrazyGoat\WorkermanBundle\Http\OutputCapture;
use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Http\RequestId;
use CrazyGoat\WorkermanBundle\Http\StaticFileHandlerInterface;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Metrics\MetricsEndpoint;
use CrazyGoat\WorkermanBundle\Metrics\WorkerMetrics;
use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
use CrazyGoat\WorkermanBundle\Middleware\RootDirectory;
use CrazyGoat\WorkermanBundle\PharHelper;
use CrazyGoat\WorkermanBundle\Reboot\ReloadTurn;
use CrazyGoat\WorkermanBundle\Reboot\Strategy\MaxJobsRebootStrategy;
use CrazyGoat\WorkermanBundle\Reboot\TimedReload;
use CrazyGoat\WorkermanBundle\Util\PathHash;
use CrazyGoat\WorkermanBundle\Utils;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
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
 *     ssl_options?: mixed,
 *     socket?: mixed,
 *     processes?: int|null,
 *     reuse_port?: bool,
 *     socket_mode?: mixed,
 *     socket_user?: mixed,
 *     socket_group?: mixed,
 *     body_size_cap?: int|null,
 *     max_connections?: mixed,
 *     max_execution_time?: mixed,
 *     hard_execution_time?: int,
 *     proxy_protocol?: mixed,
 *     early_hints?: bool,
 *     health_check?: string|null,
 *     access_log?: array{path?: string|null, health_checks?: bool},
 *     request_id?: bool,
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

    private ?ExecutionTimeLimit $executionTimeLimit;

    /**
     * @param ServerConfig $serverConfig
     * @param mixed[]      $restartConfig
     * @param array{requests: int, dispersion?: int}|null $maxRequestsOverride
     */
    public function __construct(
        KernelFactory $kernelFactory,
        ?string       $user,
        ?string       $group,
        #[\SensitiveParameter]
        array         $serverConfig,
        int           $connectionTimeout = 120,
        int           $keepaliveTimeout = 30,
        array         $restartConfig = [],
        string        $runtimeDir = '',
        private ?array $maxRequestsOverride = null,
        ?MetricsEndpoint $metrics = null,
    ) {
        $this->restartBackoff = RestartBackoff::fromConfig($runtimeDir, $restartConfig);

        $listen = $serverConfig['listen'] ?? '';
        assert(is_string($listen));

        $scheme = ListenScheme::fromListen($listen);
        $this->executionTimeLimit = ExecutionTimeLimit::fromConfig($serverConfig['max_execution_time'] ?? null, $serverConfig['name']);
        $proxyProtocol = ProxyProtocol::fromConfig($serverConfig['proxy_protocol'] ?? null, $scheme, $serverConfig['name']);
        $worker = $scheme === ListenScheme::HttpUnix
            ? $this->createUnixSocketWorker($kernelFactory, $listen, $serverConfig)
            : $this->createNetworkWorker($scheme, $listen, $serverConfig, $user, $group);
        unset($serverConfig['ssl_options']);
        $worker->name = sprintf('%s %s', self::PROCESS_TITLE, $serverConfig['name']);
        $worker->user = $user ?? '';
        $worker->group = $group ?? '';
        $worker->count = $serverConfig['processes'] ?? Utils::cpuCount() * 2;
        $worker->transport = $scheme->transport();
        $worker->hardTimeLimit = $serverConfig['hard_execution_time'] ?? 0;
        $worker->reusePort = (bool) ($serverConfig['reuse_port'] ?? false);

        $worker->metricsRecords = $metrics?->recordsFor($serverConfig['name'], $worker->count) ?? [];

        $limit = ConnectionLimit::fromConfig($worker, $serverConfig['max_connections'] ?? null, $serverConfig['name']);

        $worker->onClose = function (TcpConnection $connection) use ($limit): void {
            $connection->context = null;
            WorkerDrain::releaseClosed($connection);
            $limit?->connectionClosed($connection);
        };
        $worker->onConnect = $this->connectHandler($serverConfig['body_size_cap'] ?? null, $limit, $proxyProtocol);
        $worker->onWorkerReload = $this->workerReloadHandler($serverConfig);
        $worker->onWorkerStart = $this->workerStartHandler($kernelFactory, $serverConfig, $connectionTimeout, $keepaliveTimeout, $limit);
    }

    /**
     * @param ServerConfig $serverConfig
     */
    private function createNetworkWorker(
        ListenScheme $scheme,
        string $listen,
        #[\SensitiveParameter]
        array $serverConfig,
        ?string $user,
        ?string $group,
    ): \CrazyGoat\WorkermanBundle\Worker\MasterWorker {
        $scheme->assertValidAddress($listen, $serverConfig['name']);
        $listen = str_replace($scheme->value . '://', $scheme->workermanPrefix(), $listen);

        $context = SocketContext::fromServerConfig($scheme, $serverConfig, $user, $group);

        return Handover::isSuccessor() ? new HandoverWorker($listen, $context) : new MasterWorker($listen, $context);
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
            SocketContext::fromServerConfig(ListenScheme::HttpUnix, $serverConfig),
        );
        $worker->protocol = Http::class;

        return $worker;
    }

    private function connectHandler(?int $bodySizeCap, ?ConnectionLimit $limit, ?ProxyProtocol $proxyProtocol): \Closure
    {
        return function (TcpConnection $connection) use ($bodySizeCap, $limit, $proxyProtocol): void {
            if ($bodySizeCap !== null) {
                $connection->maxPackageSize = $bodySizeCap;
            }

            $connection->context ??= new \stdClass();
            $connection->context->lastActivity = time();
            $connection->context->requestCompleted = false;

            $connection->errorHandler = $this->connectionErrorHandler($connection);
            $this->usePlainPeerAddress($connection);
            $limit?->connectionOpened();
            $proxyProtocol?->accept($connection);
        };
    }

    private function usePlainPeerAddress(TcpConnection $connection): void
    {
        if ($connection->transport === 'unix') {
            $this->setPeerAddress($connection, '');

            return;
        }

        $peer = $connection->getRemoteAddress();
        if (preg_match('/^\[(?:::ffff:(?=[0-9.]+\]))?([^\]%]+)(?:%[^\]]*)?\](:\d+)$/iD', $peer, $matches) !== 1) {
            return;
        }

        $this->setPeerAddress($connection, $matches[1] . $matches[2]);
    }

    private function setPeerAddress(TcpConnection $connection, string $address): void
    {
        (function () use ($address): void {
            $this->remoteAddress = $address;
        })->call($connection);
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
            WorkerMetrics::stopping('reload');
            $this->restartBackoff->forget($this->restartBackoffKey($serverConfig, $worker));
            WorkerDrain::acceptQueuedBeforeReload($worker);
        };
    }

    /**
     * @param ServerConfig $serverConfig
     */
    private function workerStartHandler(KernelFactory $kernelFactory, array $serverConfig, int $connectionTimeout, int $keepaliveTimeout, ?ConnectionLimit $limit): \Closure
    {
        return function (Worker $worker) use ($connectionTimeout, $kernelFactory, $keepaliveTimeout, $serverConfig, $limit): void {
            WorkerAccount::assertApplied($worker);
            OutputCapture::start($serverConfig['name']);
            Http::requestClass(Request::class);
            EarlyHints::configure($serverConfig['early_hints'] ?? false);

            $this->armIdleConnectionSweeper($worker, $connectionTimeout, $keepaliveTimeout);

            $serveFiles = $serverConfig['serve_files'] ?? false;
            $rootDir = $serveFiles ? $serverConfig['root_dir'] ?? null : null;

            $this->restartBackoff->guardStart(
                $worker,
                $this->restartBackoffKey($serverConfig, $worker),
                'HTTP server',
                $serverConfig['name'],
                function () use ($worker, $kernelFactory, $serverConfig, $rootDir): void {
                    RootDirectory::allowMissing(Handover::predecessor()?->isMasterAlive() !== true);
                    try {
                        $this->boot($worker, $kernelFactory, $serverConfig, $rootDir);
                    } catch (\Throwable $e) {
                        OutputCapture::ready();

                        throw $e;
                    }
                },
            );

            ReloadTurn::join($worker, $this->restartBackoff, sprintf('server:%s:%s', $serverConfig['name'], (string) ($serverConfig['listen'] ?? '')));

            $worker->log(sprintf('%s "%s" started', $worker->name, $serverConfig['name']));

            if ($limit instanceof ConnectionLimit) {
                Timer::add(ConnectionLimit::RECHECK_INTERVAL, $limit->recheck(...));
            }
        };
    }

    /**
     * @param ServerConfig $serverConfig
     */
    private function boot(Worker $worker, KernelFactory $kernelFactory, array $serverConfig, ?string $rootDir): void
    {
        $kernel = $kernelFactory->bootKernel('web=1&worker=1');

        $handler = $this->configureHandler($kernel, $serverConfig, $rootDir);
        $this->applyMaxRequestsOverride($handler, $worker);

        $accessLog = AccessLog::attach($serverConfig['access_log'] ?? null, $serverConfig['name'], $kernelFactory->getProjectDir(), $handler);
        $handler = $this->executionTimeLimit?->wrap($handler, $worker) ?? $handler;
        $handler = $worker instanceof MasterWorker ? $worker->requestSlot?->wrap($handler) ?? $handler : $handler;
        $handler = TimedReload::attach($kernel->getContainer(), $worker, $handler);

        $handler = HealthCheck::decorate($handler, $serverConfig['health_check'] ?? null, $accessLog);
        $worker->onMessage = $this->messageHandler(RequestId::decorate($handler, $serverConfig['request_id'] ?? false));
        OutputCapture::debug($kernel->isDebug());
        WorkerLifecycle::start($worker, $kernel, $serverConfig['name']);
        WorkerDrain::attach($worker);
        $record = $worker instanceof MasterWorker ? $worker->metricsRecords[$worker->id] ?? null : null;
        if ($record !== null) {
            WorkerMetrics::attach($record, $worker);
        }
        OutputCapture::ready();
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
            OutputCapture::begin($request);
            try {
                $handler($connection, $request);
            } finally {
                if (OutputCapture::end() && !Handover::isDraining()) {
                    WorkerMetrics::stopping('output');
                    Utils::reload();
                }
                $request->resetHeaders();
            }

            if ($connection->context instanceof \stdClass) {
                $connection->context->lastActivity = time();
                $connection->context->requestCompleted = true;
            }

            if (!$this->isPaused($connection)) {
                self::holdRequestsUntilSent($connection);
            }
        };
    }

    private function isPaused(TcpConnection $connection): bool
    {
        return (fn(): bool => $this->isPaused)->call($connection);
    }

    private static function holdRequestsUntilSent(TcpConnection $connection): void
    {
        if ($connection->getStatus() !== TcpConnection::STATUS_ESTABLISHED || $connection->getSendBufferQueueSize() === 0) {
            return;
        }

        if ($connection->getRecvBufferQueueSize() > $connection->maxPackageSize) {
            if (!FileStream::closeAtTheEnd($connection)) {
                $connection->end();
            }

            return;
        }

        $connection->pauseRecv();
        $previous = $connection->onBufferDrain;
        $connection->onBufferDrain = static function (TcpConnection $connection) use ($previous): void {
            $connection->onBufferDrain = $previous;
            if (is_callable($previous)) {
                $previous($connection);
            }

            if ($connection->getSendBufferQueueSize() > 0) {
                self::holdRequestsUntilSent($connection);

                return;
            }

            $connection->eventLoop?->delay(0, static function () use ($connection): void {
                if ($connection->getStatus() === TcpConnection::STATUS_ESTABLISHED) {
                    $connection->resumeRecv();
                }
            });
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

        if ($connection->getStatus() === TcpConnection::STATUS_CLOSING || ($connection->context->closeAfterStream ?? false) === true) {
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

    private function keyPathHash(KernelInterface $kernel): void
    {
        $container = $kernel->getContainer();

        try {
            PathHash::useSecret($container->hasParameter('kernel.secret') ? $container->getParameter('kernel.secret') : null);
        } catch (EnvNotFoundException) {
            PathHash::useSecret(null);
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
        $this->keyPathHash($kernel);

        $callable = $kernel->getContainer()->get('workerman.http_request_handler');
        assert(is_callable($callable));

        $middlewares = array_map(function (string $middleware) use ($kernel): MiddlewareInterface {
            $service = $kernel->getContainer()->get($middleware);
            if (!$service instanceof MiddlewareInterface) {
                throw new InvalidMiddlewareException(sprintf('Service "%s" must implement "%s"', $middleware, MiddlewareInterface::class));
            }
            MiddlewareCheck::initialize($service);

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
}

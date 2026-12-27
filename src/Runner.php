<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Exception\CacheWarmupException;
use CrazyGoat\WorkermanBundle\Exception\InvalidCacheDirectoryException;
use CrazyGoat\WorkermanBundle\Exception\InvalidCacheWarmupTimeoutException;
use CrazyGoat\WorkermanBundle\Exception\InvalidEventLoopException;
use CrazyGoat\WorkermanBundle\Exception\InvalidMessengerConfigException;
use CrazyGoat\WorkermanBundle\Exception\InvalidMiddlewareException;
use CrazyGoat\WorkermanBundle\Exception\InvalidStaticRootException;
use CrazyGoat\WorkermanBundle\Handover\Handover;
use CrazyGoat\WorkermanBundle\Http\XSendfile;
use CrazyGoat\WorkermanBundle\Messenger\ConsumerConfig;
use CrazyGoat\WorkermanBundle\Reboot\FileMonitorWatcher\FileMonitorWatcher;
use CrazyGoat\WorkermanBundle\Util\LogFileMaxSize;
use CrazyGoat\WorkermanBundle\Util\Wait;
use CrazyGoat\WorkermanBundle\Worker\EventLoop;
use CrazyGoat\WorkermanBundle\Worker\FileMonitorWorker;
use CrazyGoat\WorkermanBundle\Worker\ListenScheme;
use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use CrazyGoat\WorkermanBundle\Worker\MessengerWorker;
use CrazyGoat\WorkermanBundle\Worker\MiddlewareCheck;
use CrazyGoat\WorkermanBundle\Worker\ProxyProtocol;
use CrazyGoat\WorkermanBundle\Worker\RestartBackoff;
use CrazyGoat\WorkermanBundle\Worker\RootFile;
use CrazyGoat\WorkermanBundle\Worker\SchedulerWorker;
use CrazyGoat\WorkermanBundle\Worker\ServerWorker;
use CrazyGoat\WorkermanBundle\Worker\StartReport;
use CrazyGoat\WorkermanBundle\Worker\SupervisorWorker;
use CrazyGoat\WorkermanBundle\Worker\WorkerAccount;
use Psr\Log\LoggerInterface;
use Symfony\Component\Runtime\RunnerInterface;
use Workerman\Connection\TcpConnection;
use Workerman\Worker;

readonly class Runner implements RunnerInterface
{
    private int $cacheWarmupTimeout;

    private MiddlewareCheck $middlewareCheck;

    public function __construct(
        private KernelFactory $kernelFactory,
        ?int $cacheWarmupTimeout = null,
        private ?LoggerInterface $logger = null,
        private ?RunOverrides $overrides = null,
        private bool $checksMiddlewares = true,
    ) {
        $this->middlewareCheck = new MiddlewareCheck();

        if ($cacheWarmupTimeout === null) {
            $cacheWarmupTimeout = CacheWarmupTimeoutConfig::resolve();
        }

        if ($cacheWarmupTimeout < 1) {
            throw new InvalidCacheWarmupTimeoutException(\sprintf(
                '%s must be a positive integer, got "%s"',
                CacheWarmupTimeoutConfig::ENV_VAR,
                $cacheWarmupTimeout,
            ));
        }

        $this->cacheWarmupTimeout = $cacheWarmupTimeout;
    }

    public function run(): int
    {
        $configLoader = $this->loadConfig();

        $config = $configLoader->getWorkermanConfig();

        if ($this->overrides instanceof RunOverrides) {
            $config = $this->overrides->applyTo($config);
        }

        $schedulerConfig = $configLoader->getSchedulerConfig();
        $processConfig = $configLoader->getProcessConfig();

        $refusal = StartCheck::refusal($config, $this->kernelFactory->getProjectDir());
        if ($refusal !== null) {
            \fwrite(\STDERR, $refusal . "\n");

            return 1;
        }

        if (MasterWorker::controlsRunningServer()) {
            return $this->runControlCommand($config);
        }

        if ($this->isStartOrRestart()) {
            WorkerAccount::assertUsable($config['user'] ?? null, $config['group'] ?? null);
        }
        $consumers = $this->messengerConsumers($config);
        $this->checkStaticRoots($config);
        $this->checkXSendfileRoots($config);
        $this->applyEventLoop($config);
        RootFile::configure($config['user'] ?? null, $config['group'] ?? null);
        $this->applyLogFileMaxSize($config['log_file_max_size'] ?? null);
        $this->applyMaxSendBufferSize($config['max_send_buffer_size'] ?? null);
        $this->applyWorkermanConfig($config);
        if ($this->isStartOrRestart()) {
            RootFile::assertUsable(Worker::$pidFile, Worker::$logFile, Worker::$stdoutFile);
        }
        $this->warnAboutGrpcExtension();
        $this->warnAboutDisabledApcu($config);
        $this->logUncheckedStaticRoots($config);
        $this->logIgnoredServerOptions($config);
        $this->logProxyProtocolWarnings($config);
        if ($this->wantsMiddlewareCheck()) {
            $this->assertMiddlewares($config);
        }
        $this->createWorkers($config, $schedulerConfig, $processConfig, $consumers);
        $this->configureMasterWorker($config);
        if (Handover::isSuccessor()) {
            Handover::holdBackgroundWorkers();
        }

        $this->runWorkers();

        return MasterWorker::reportStartFailure() ? 1 : 0;
    }

    /**
     * @param mixed[] $config
     */
    private function runControlCommand(#[\SensitiveParameter] array $config): int
    {
        RootFile::configure($config['user'] ?? null, $config['group'] ?? null);
        $this->applyLogFileMaxSize($config['log_file_max_size'] ?? null);
        $this->applyWorkermanConfig($config);
        $this->runWorkers();

        return 0;
    }

    /**
     * @internal
     * @param mixed[] $config
     * @throws InvalidStaticRootException
     * @throws InvalidMessengerConfigException
     */
    public function assertStartable(#[\SensitiveParameter] array $config): void
    {
        $this->messengerConsumers($config);
        $this->checkStaticRoots($config);
        $this->checkXSendfileRoots($config);
    }

    /**
     * @internal
     * @throws CacheWarmupException
     */
    public function loadConfig(): ConfigLoader
    {
        $configLoader = $this->createConfigLoader();

        try {
            $this->warmUpCache($configLoader, $this->kernelFactory->isDebug() && $this->isStartOrRestart());

            if ($configLoader->hasTrackedEnvChanged()) {
                $this->rewarmCacheAfterEnvDrift($configLoader);
                $configLoader = $this->createConfigLoader();
            }
        } catch (CacheWarmupException $e) {
            StartCheck::assertCachedConfigIsEnough($e, $configLoader);
        }

        return $configLoader;
    }

    /**
     * @internal
     * @param mixed[] $config
     * @throws InvalidMiddlewareException
     */
    public function assertMiddlewares(#[\SensitiveParameter] array $config): void
    {
        try {
            $this->middlewareCheck->assertCreatable($this->kernelFactory, $config, $this->cacheWarmupTimeout);
        } catch (InvalidMiddlewareException $e) {
            $this->logStartupWarning('[ERROR] ' . $e->getMessage());

            throw $e;
        }
    }

    private function wantsMiddlewareCheck(): bool
    {
        return $this->checksMiddlewares && $this->isStartOrRestart() && !Handover::isSuccessor();
    }

    /**
     * @param mixed[] $config
     * @return list<mixed[]>
     */
    private function servers(#[\SensitiveParameter] array $config): array
    {
        return \array_values(\array_filter(\is_array($config['servers'] ?? null) ? $config['servers'] : [], \is_array(...)));
    }

    /**
     * @param mixed[] $server
     */
    private function listenScheme(#[\SensitiveParameter] array $server): ListenScheme
    {
        return ListenScheme::fromListen(\is_string($server['listen'] ?? null) ? $server['listen'] : '');
    }

    /**
     * @param mixed[] $config
     */
    private function logIgnoredServerOptions(#[\SensitiveParameter] array $config): void
    {
        if (!$this->isStartOrRestart()) {
            return;
        }

        foreach ($this->servers($config) as $server) {
            if (($server['ssl_options'] ?? []) !== [] && !$this->listenScheme($server)->requiresSslContext()) {
                $this->logStartupWarning(\sprintf('[WARN] The server "%s" ignores "ssl_options": it does not listen with https://, so it uses no TLS.', $server['name'] ?? ''));
            }

            if (isset($server['socket']['ipv6_v6only']) && $this->listensWithoutIpv6($server)) {
                $this->logStartupWarning(\sprintf('[WARN] The server "%s" ignores "socket.ipv6_v6only": it does not listen on an IPv6 address.', $server['name'] ?? ''));
            }
        }
    }

    /**
     * @param mixed[] $server
     */
    private function listensWithoutIpv6(#[\SensitiveParameter] array $server): bool
    {
        if ($this->listenScheme($server) === ListenScheme::HttpUnix) {
            return true;
        }

        $host = \parse_url(\is_string($server['listen'] ?? null) ? $server['listen'] : '', \PHP_URL_HOST);

        return \filter_var($host, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) !== false;
    }

    /**
     * @param mixed[] $config
     */
    private function logProxyProtocolWarnings(#[\SensitiveParameter] array $config): void
    {
        if (!$this->isStartOrRestart()) {
            return;
        }

        foreach ($this->servers($config) as $server) {
            $name = \is_string($server['name'] ?? null) ? $server['name'] : '';
            foreach (ProxyProtocol::startWarnings($server['proxy_protocol'] ?? null, $config['connection_timeout'] ?? null, $name) as $warning) {
                $this->logStartupWarning($warning);
            }
        }
    }

    protected function runWorkers(): void
    {
        MasterWorker::runAll();
    }

    /**
     * @param mixed[] $config
     */
    private function configureMasterWorker(array $config): void
    {
        $gracefulSigterm = $config['graceful_sigterm'] ?? false;
        assert(is_bool($gracefulSigterm));
        $gracefulStopTimeout = $config['graceful_stop_timeout'] ?? 30;
        assert(is_int($gracefulStopTimeout));

        MasterWorker::configureGracefulSigterm($gracefulSigterm, $gracefulStopTimeout);
        MasterWorker::configureStaticRoots($this->staticRoots($config));
        MasterWorker::configureHandover($config);
    }

    private function createConfigLoader(): ConfigLoader
    {
        return new ConfigLoader(
            projectDir: $this->kernelFactory->getProjectDir(),
            cacheDir: $this->getCacheDir(),
            isDebug: $this->kernelFactory->isDebug(),
            logger: $this->logger,
        );
    }

    /**
     * @throws CacheWarmupException
     */
    private function rewarmCacheAfterEnvDrift(ConfigLoader $configLoader): void
    {
        try {
            $this->warmUpCache($configLoader, true);
        } catch (CacheWarmupException $e) {
            throw new CacheWarmupException(
                'The workerman config uses %env()% values that changed since the cache was warmed up, '
                . 'but re-warming the cache failed. Make sure the cache directory is writable by the '
                . 'user that starts the server, or warm up the cache again as that user '
                . '(e.g. APP_ENV=prod php bin/console cache:warmup).',
                0,
                $e,
            );
        }
    }

    /**
     * @throws CacheWarmupException
     */
    private function warmUpCache(ConfigLoader $configLoader, bool $force = false): void
    {
        if (!$force && $configLoader->isFresh()) {
            return;
        }

        [$report, $channel] = $this->wantsMiddlewareCheck() ? MiddlewareCheck::openChannel() : [null, null];

        $pid = $this->fork();
        if ($pid === -1) {
            throw new CacheWarmupException('Failed to fork process for cache warmup');
        }

        if ($pid === 0) {
            $this->warmUpInChild($channel);
        }

        $timeout = $this->getCacheWarmupTimeout();
        $status = 0;
        $completed = Wait::forChild($pid, $status, $timeout);
        if ($completed === null) {
            throw new CacheWarmupException('Failed to wait for cache warmup process');
        }

        if (!$completed) {
            \posix_kill($pid, \SIGKILL);
            \pcntl_waitpid($pid, $status, 0);
        }

        if ($this->middlewareCheck->collect($report, $completed, $timeout)) {
            return;
        }

        if (!$completed) {
            throw new CacheWarmupException(\sprintf('Cache warmup timed out after %d seconds', $timeout));
        }

        $this->checkWarmupStatus($status);
    }

    /**
     * @param resource|null $channel
     */
    private function warmUpInChild(mixed $channel = null): void
    {
        $success = false;
        try {
            $kernel = $this->kernelFactory->createKernel();
            $kernel->boot();
            $container = $kernel->getContainer();
            $warmer = $container->has('workerman.config_loader')
                ? $container->get('workerman.config_loader')
                : null;
            if ($warmer instanceof ConfigLoader) {
                $warmer->warmUp($kernel->getCacheDir());
                if ($channel !== null) {
                    MiddlewareCheck::reportAfterWarmup($channel, $this->kernelFactory, $warmer->getWorkermanConfig());
                }
            }
            $success = true;
        } catch (\Throwable $e) {
            fwrite(STDERR, StartReport::describe($e) . PHP_EOL);
        }

        \posix_kill(\posix_getpid(), $success ? \SIGKILL : \SIGTERM);
    }

    private function checkWarmupStatus(int $status): void
    {
        if (!\pcntl_wifexited($status)) {
            if (!\pcntl_wifsignaled($status)) {
                throw new CacheWarmupException(\sprintf(
                    'Cache warmup failed in forked process (unexpected status: %d)',
                    $status,
                ));
            }

            $signal = \pcntl_wtermsig($status);
            if ($signal === \SIGTERM) {
                throw new CacheWarmupException('Cache warmup failed in forked process (child signaled failure via SIGTERM)');
            }

            if ($signal !== \SIGKILL) {
                throw new CacheWarmupException(\sprintf(
                    'Cache warmup failed in forked process (killed by unexpected signal %d)',
                    $signal,
                ));
            }
        } elseif (\pcntl_wexitstatus($status) !== 0) {
            throw new CacheWarmupException(\sprintf(
                'Cache warmup failed in forked process (exit code %d)',
                \pcntl_wexitstatus($status),
            ));
        }
    }

    /**
     * @param mixed[] $config
     * @throws InvalidStaticRootException
     */
    private function checkStaticRoots(#[\SensitiveParameter] array $config): void
    {
        $missing = $this->isStartOrRestart() ? MasterWorker::firstMissingPath($this->staticRoots($config)) : null;
        if ($missing !== null) {
            throw new InvalidStaticRootException(\sprintf(
                'The root directory "%s" of the static files middleware does not exist.%s',
                $missing,
                $this->kernelFactory->isDebug() ? '' : ' If you changed the path, run "cache:clear".',
            ));
        }
    }

    /**
     * @param mixed[] $config
     * @throws InvalidStaticRootException
     */
    private function checkXSendfileRoots(array $config): void
    {
        $options = $config['x_sendfile'] ?? null;
        if (!\is_array($options) || !($options['enabled'] ?? false) || !$this->isStartOrRestart()) {
            return;
        }

        clearstatcache(true);
        foreach ((array) ($options['roots'] ?? []) as $root) {
            $error = XSendfile::rootError((string) $root);
            if ($error !== null) {
                throw new InvalidStaticRootException(\sprintf(
                    'The "x_sendfile" root "%s" %s.%s',
                    $root,
                    $error,
                    $this->kernelFactory->isDebug() ? '' : ' If you changed the path, run "cache:clear".',
                ));
            }
        }
    }

    /**
     * @param mixed[] $config
     * @return list<string>
     */
    private function staticRoots(array $config): array
    {
        $roots = \is_array($config['static_roots'] ?? null) ? $config['static_roots'] : [];
        foreach (\is_array($config['servers'] ?? null) ? $config['servers'] : [] as $server) {
            if (\is_array($server) && ($server['serve_files'] ?? false) && \is_string($server['root_dir'] ?? null)) {
                $roots[] = \rtrim($server['root_dir'], '/');
            }
        }

        return \array_values(\array_filter(
            $roots,
            static fn(mixed $root): bool => \is_string($root) && $root !== '' && !\str_starts_with($root, 'phar://'),
        ));
    }

    /**
     * @param mixed[] $config
     */
    private function logUncheckedStaticRoots(array $config): void
    {
        if (!$this->isStartOrRestart()) {
            return;
        }

        $services = $config['unchecked_static_roots'] ?? [];
        foreach (\is_array($services) ? $services : [] as $service) {
            if (\is_string($service)) {
                $this->logStartupWarning(\sprintf('[WARN] The root directory of the static files middleware "%s" uses an env var, so it is not checked before the workers start.', $service));
            }
        }
    }

    private function isStartOrRestart(): bool
    {
        foreach (Worker::getArgv() as $value) {
            if (\in_array($value, ['start', 'restart', 'stop', 'reload', 'status', 'connections'], true)) {
                return $value === 'start' || $value === 'restart';
            }
        }

        return false;
    }

    /**
     * @param mixed[] $config
     * @throws InvalidEventLoopException
     */
    private function applyEventLoop(array $config): void
    {
        if (!$this->isStartOrRestart()) {
            return;
        }

        $eventLoopClass = EventLoop::fromConfig($config['event_loop'] ?? null)->workermanClass();
        if ($eventLoopClass !== null) {
            Worker::$eventLoopClass = $eventLoopClass;
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function applyLogFileMaxSize(mixed $value): void
    {
        try {
            $size = LogFileMaxSize::fromConfig($value);
        } catch (\InvalidArgumentException $e) {
            if ($this->isStartOrRestart()) {
                throw $e;
            }
            $size = 0;
        }

        if ($size !== null) {
            Worker::$logFileMaxSize = $size;
        }
    }

    /**
     * @param mixed[] $config
     * @throws InvalidCacheDirectoryException
     */
    private function applyWorkermanConfig(#[\SensitiveParameter] array $config): void
    {
        $pidFile = $config['pid_file'];
        $logFile = $config['log_file'];
        $stdoutFile = $config['stdout_file'];
        assert(is_string($pidFile) && is_string($logFile) && is_string($stdoutFile));
        StartCheck::assertLogFile($logFile);
        $stopTimeout = $config['stop_timeout'];
        $maxPackageSize = $config['max_package_size'];
        assert(is_int($stopTimeout));
        assert(is_int($maxPackageSize));

        $pidDir = dirname($pidFile);
        if (!is_dir($pidDir) && !mkdir(directory: $pidDir, permissions: 0700, recursive: true) && !is_dir($pidDir)) {
            throw new InvalidCacheDirectoryException(\sprintf('Unable to create directory "%s".', $pidDir));
        }

        foreach ([
            dirname($logFile),
            dirname($stdoutFile),
        ] as $runtimeDir) {
            if (!is_dir($runtimeDir) && !mkdir(directory: $runtimeDir, permissions: 0700, recursive: true) && !is_dir($runtimeDir)) {
                throw new InvalidCacheDirectoryException(\sprintf('Unable to create directory "%s".', $runtimeDir));
            }
        }

        TcpConnection::$defaultMaxPackageSize = $maxPackageSize;
        Worker::$pidFile = $pidFile;
        Worker::$logFile = $logFile;
        Worker::$stdoutFile = $stdoutFile;
        Worker::$stopTimeout = $stopTimeout;
        Worker::$statusFile = StatusFileReader::pathFor($pidFile);
        $clearOpcache = Utils::clearOpcache(...);
        Worker::$onMasterReload = static function () use ($pidDir, $clearOpcache): void {
            RestartBackoff::reset($pidDir);
            $clearOpcache();
        };
    }

    private function applyMaxSendBufferSize(mixed $size): void
    {
        StartCheck::applyMaxSendBufferSize($size);
    }

    private function warnAboutGrpcExtension(): void
    {
        if (!static::grpcLoaded()) {
            return;
        }

        $forkSupport = $_ENV['GRPC_ENABLE_FORK_SUPPORT'] ?? \getenv('GRPC_ENABLE_FORK_SUPPORT');
        if ($forkSupport !== '1' && $forkSupport !== 'true') {
            $this->logStartupWarning('[WARN] grpc extension detected but GRPC_ENABLE_FORK_SUPPORT is not set: forked children (scheduler tasks, supervised processes) can deadlock. Set GRPC_ENABLE_FORK_SUPPORT=1 before starting the server — see docs/troubleshooting.md "gRPC Extension and Fork Safety".');

            return;
        }

        $this->logStartupWarning('[WARN] grpc extension detected: workers and forked task children are terminated with SIGKILL on completion because grpc_shutdown() can hang in forked children — destructors are skipped for them. See docs/troubleshooting.md "gRPC Extension and Fork Safety".');
    }

    protected static function grpcLoaded(): bool
    {
        return \extension_loaded('grpc');
    }

    /**
     * @param mixed[] $config
     */
    private function warnAboutDisabledApcu(#[\SensitiveParameter] array $config): void
    {
        if (($config['apcu_pool_used'] ?? false) === true && $this->isStartOrRestart() && $this->apcuDisabled()) {
            $this->logStartupWarning('[WARN] APCu is loaded but off for CLI, so cache.adapter.apcu does not work. Set apc.enabled=1 and apc.enable_cli=1. See docs/troubleshooting.md "Share Data Between Workers".');
        }
    }

    protected function apcuDisabled(): bool
    {
        return \function_exists('apcu_enabled') && !\apcu_enabled();
    }

    private function logStartupWarning(string $msg): void
    {
        if (Worker::$logFile !== '') {
            RootFile::access(Worker::$logFile, static fn(string $path): int|false => \file_put_contents(
                $path,
                \sprintf("[%s] %s\n", \date('Y-m-d H:i:s'), $msg),
                \FILE_APPEND | \LOCK_EX,
            ));
        }
    }

    protected function isPhar(): bool
    {
        return $this->kernelFactory->isPhar();
    }

    /**
     * @param mixed[] $config
     * @param mixed[] $schedulerConfig
     */
    private function prepareSchedulerDirectory(#[\SensitiveParameter] array $config, array $schedulerConfig, string $runtimeDir): void
    {
        if ($schedulerConfig === [] || !$this->isStartOrRestart()) {
            return;
        }

        $user = $config['user'] ?? null;
        $group = $config['group'] ?? null;
        assert($user === null || is_string($user));
        assert($group === null || is_string($group));
        $unusable = SchedulerWorker::prepareRuntimeDirectory($runtimeDir, $user, $group);
        if ($unusable !== null) {
            $this->logStartupWarning(\sprintf('[WARN] Scheduled tasks cannot run: %s.', $unusable));
        }
    }

    /**
     * @param mixed[] $config
     * @param mixed[] $schedulerConfig
     * @param mixed[] $processConfig
     * @param list<ConsumerConfig> $consumers
     */
    private function createWorkers(#[\SensitiveParameter] array $config, array $schedulerConfig, array $processConfig, array $consumers = []): void
    {
        assert(is_array($config['servers']));
        $pidFile = (string) ($config['pid_file'] ?? '');
        $runtimeDir = $pidFile !== '' ? dirname($pidFile) : '';
        if (!$this->isSectionEnabled($config, 'scheduler', $schedulerConfig !== [])) {
            $schedulerConfig = [];
        }
        if (!$this->isSectionEnabled($config, 'processes', $processConfig !== [])) {
            $processConfig = [];
        }
        if ($this->isStartOrRestart()) {
            RestartBackoff::reset($runtimeDir);
            SchedulerWorker::forgetImmediateRuns($runtimeDir);
        }
        $this->prepareSchedulerDirectory($config, $schedulerConfig, $runtimeDir);
        $restartConfig = $config['restart'] ?? [];
        assert(is_array($restartConfig));
        $needsBackoff = $config['servers'] !== [] || $consumers !== [] || (int) ($restartConfig['delay'] ?? 0) > 0;
        if (!$needsBackoff) {
            foreach ($processConfig as $process) {
                if (is_array($process) && (int) ($process['restart_delay'] ?? 0) > 0) {
                    $needsBackoff = true;

                    break;
                }
            }
        }

        if ($needsBackoff) {
            $restartUser = $config['user'] ?? null;
            $restartGroup = $config['group'] ?? null;
            assert($restartUser === null || is_string($restartUser));
            assert($restartGroup === null || is_string($restartGroup));
            $unsafe = RestartBackoff::prepare($runtimeDir, $restartUser, $restartGroup);
            if ($unsafe !== null && $this->isStartOrRestart()) {
                $this->logStartupWarning(\sprintf('[WARN] The restart delay can be off: %s.', $unsafe));
            }
        }
        $maxRequestsOverride = $this->overrides?->maxRequests !== null ? $config['reload_strategy']['max_requests'] : null;
        foreach ($config['servers'] as $serverConfig) {
            new ServerWorker(
                kernelFactory: $this->kernelFactory,
                user: $config['user'],
                group: $config['group'],
                serverConfig: $serverConfig,
                connectionTimeout: $config['connection_timeout'] ?? 120,
                keepaliveTimeout: $config['keepalive_timeout'] ?? 30,
                restartConfig: $restartConfig,
                runtimeDir: $runtimeDir,
                maxRequestsOverride: $maxRequestsOverride,
            );
        }

        if ($schedulerConfig !== []) {
            new SchedulerWorker(
                kernelFactory: $this->kernelFactory,
                user: $config['user'],
                group: $config['group'],
                schedulerConfig: $schedulerConfig,
                restartConfig: $restartConfig,
                restartStateDir: $runtimeDir,
            );
        }

        if ($config['reload_strategy']['file_monitor']['active'] && $this->kernelFactory->isDebug()) {
            if ($this->isPhar()) {
                MasterWorker::log('File monitor is disabled in PHAR mode. Use restart to apply code changes.');
            } else {
                new FileMonitorWorker(
                    user: $config['user'],
                    group: $config['group'],
                    sourceDir: $config['reload_strategy']['file_monitor']['source_dir'],
                    filePattern: $config['reload_strategy']['file_monitor']['file_pattern'],
                    pollingInterval: $config['reload_strategy']['file_monitor']['polling_interval']
                        ?? FileMonitorWatcher::DEFAULT_POLLING_INTERVAL,
                    maxFilesPerTick: $config['reload_strategy']['file_monitor']['max_files_per_tick']
                        ?? FileMonitorWatcher::DEFAULT_MAX_FILES_PER_TICK,
                );
            }
        }

        if ($processConfig !== []) {
            new SupervisorWorker(
                kernelFactory: $this->kernelFactory,
                user: $config['user'],
                group: $config['group'],
                processConfig: $processConfig,
                restartConfig: $restartConfig,
                runtimeDir: $runtimeDir,
            );
        }

        foreach ($consumers as $consumer) {
            new MessengerWorker(
                kernelFactory: $this->kernelFactory,
                user: $config['user'],
                group: $config['group'],
                consumer: $consumer,
                restartConfig: $restartConfig,
                runtimeDir: $runtimeDir,
            );
        }
    }

    /**
     * @param mixed[] $config
     * @return list<ConsumerConfig>
     * @throws InvalidMessengerConfigException
     */
    private function messengerConsumers(array $config): array
    {
        $entries = $config['messenger'] ?? [];
        if (!\is_array($entries) || $entries === [] || !$this->isStartOrRestart()) {
            return [];
        }

        if (!$this->messengerInstalled()) {
            throw new InvalidMessengerConfigException('The "workerman.messenger" block is set, but symfony/messenger is not installed. Run "composer require symfony/messenger", or remove the block.');
        }

        $receivers = $config['messenger_receivers'] ?? null;
        if (!\is_array($receivers)) {
            throw new InvalidMessengerConfigException('The "workerman.messenger" block is set, but Messenger is not enabled in the framework. Configure "framework.messenger" with its transports, then run "cache:clear".');
        }

        return ConsumerConfig::listFromConfig($entries, array_values(array_filter($receivers, \is_string(...))));
    }

    protected function messengerInstalled(): bool
    {
        return class_exists(\Symfony\Component\Messenger\Worker::class);
    }

    /**
     * @param mixed[] $config
     */
    private function isSectionEnabled(array $config, string $section, bool $inUse): bool
    {
        $options = $config[$section] ?? [];
        $enabled = !\is_array($options) || ($options['enabled'] ?? true) !== false;
        if (!$enabled && $inUse && $this->isStartOrRestart()) {
            $this->logStartupWarning(\sprintf('[INFO] Not started: "workerman.%s.enabled" is false.', $section));
        }

        return $enabled;
    }

    protected function fork(): int
    {
        return \pcntl_fork();
    }

    private function getCacheWarmupTimeout(): int
    {
        return $this->cacheWarmupTimeout;
    }

    private function getCacheDir(): string
    {
        $environment = $this->kernelFactory->getEnvironment();

        if (isset($_SERVER['APP_CACHE_DIR']) && $_SERVER['APP_CACHE_DIR'] !== '') {
            return $_SERVER['APP_CACHE_DIR'] . '/' . $environment;
        }

        return $this->kernelFactory->getCacheDir();
    }
}

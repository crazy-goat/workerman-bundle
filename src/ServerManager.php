<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Command\ServerAction;
use CrazyGoat\WorkermanBundle\Exception\CacheWarmupException;
use CrazyGoat\WorkermanBundle\Exception\InvalidEventLoopException;
use CrazyGoat\WorkermanBundle\Exception\InvalidMiddlewareException;
use CrazyGoat\WorkermanBundle\Exception\InvalidRunOverrideException;
use CrazyGoat\WorkermanBundle\Exception\ServerAlreadyRunningException;
use CrazyGoat\WorkermanBundle\Exception\ServerNotRunningException;
use CrazyGoat\WorkermanBundle\Exception\ServerPermissionException;
use CrazyGoat\WorkermanBundle\Exception\ServerStopFailedException;
use CrazyGoat\WorkermanBundle\Exception\UnixSocketException;
use CrazyGoat\WorkermanBundle\Exception\UnsupportedListenSchemeException;
use CrazyGoat\WorkermanBundle\Exception\UnusableRuntimePathException;
use CrazyGoat\WorkermanBundle\Exception\WorkermanExceptionInterface;
use CrazyGoat\WorkermanBundle\Exception\ZeroDowntimeRestartException;
use CrazyGoat\WorkermanBundle\Handover\HandoverState;
use CrazyGoat\WorkermanBundle\Handover\Predecessor;
use CrazyGoat\WorkermanBundle\Handover\ZeroDowntimeRestart;
use CrazyGoat\WorkermanBundle\Http\HttpRequestHandler;
use CrazyGoat\WorkermanBundle\Status\StatusCollector;
use CrazyGoat\WorkermanBundle\Status\StatusReport;
use CrazyGoat\WorkermanBundle\Status\StatusText;
use CrazyGoat\WorkermanBundle\Util\LogFileMaxSize;
use CrazyGoat\WorkermanBundle\Util\PidFilePath;
use CrazyGoat\WorkermanBundle\Util\ServerProcess;
use CrazyGoat\WorkermanBundle\Worker\EventLoop;
use CrazyGoat\WorkermanBundle\Worker\ListenScheme;
use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use CrazyGoat\WorkermanBundle\Worker\RootFile;
use CrazyGoat\WorkermanBundle\Worker\SslContext;
use CrazyGoat\WorkermanBundle\Worker\UnixSocketWorker;
use CrazyGoat\WorkermanBundle\Worker\WorkerAccount;
use CrazyGoat\WorkermanBundle\Worker\WorkerLogFile;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\HttpKernel\KernelInterface;
use Workerman\Worker;

final readonly class ServerManager
{
    public function __construct(
        private KernelInterface $kernel,
        private ConfigLoader $configLoader,
        private ProcessInspector $processInspector,
        private StatusFileReader $statusFileReader,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @throws ServerAlreadyRunningException
     * @throws InvalidRunOverrideException
     */
    public function start(bool $daemon = false, bool $graceful = false, ?RunOverrides $overrides = null, ?Application $console = null): int
    {
        $this->assertNoSwitchRuns();
        $this->configLoader->assertLoaded();
        if ($this->isRunning()) {
            throw new ServerAlreadyRunningException();
        }

        if ($overrides instanceof RunOverrides) {
            $this->assertValidOverrides($overrides);
        }

        return $this->runServer(ServerAction::START, $daemon, $graceful, $overrides, true, $console);
    }

    /**
     * @throws ServerNotRunningException
     */
    public function stop(bool $graceful = false): bool
    {
        $this->assertNoSwitchRuns();
        $masterPid = $this->getRunningMasterPid();
        $parentPid = $this->processInspector->getParentPid($masterPid);
        $fingerprint = $this->loadMasterFingerprint();
        $filesAreTrusted = !HandoverState::otherUsersCanChange($this->getConfiguredPidFile());

        posix_kill($masterPid, $graceful ? \SIGQUIT : \SIGINT);

        if ($graceful) {
            $stopped = $this->processInspector->waitForProcessToStopWithin($masterPid, $this->getGracefulStopTimeout());
        } else {
            $stopped = $this->processInspector->waitForProcessToStop($masterPid, $this->getStopTimeout(), false);
        }

        if (!$stopped) {
            return false;
        }

        $this->processInspector->killOrphanedIntermediateFork($parentPid, $filesAreTrusted ? $fingerprint : null, $parentPid);
        $this->cleanupMasterFingerprint();

        return true;
    }

    /**
     * @throws ServerStopFailedException
     * @throws InvalidRunOverrideException
     * @throws InvalidEventLoopException
     * @throws InvalidMiddlewareException
     * @throws \InvalidArgumentException
     * @throws Exception\WorkermanException
     */
    public function restart(bool $daemon = false, bool $graceful = false, ?RunOverrides $overrides = null, ?Application $console = null): int
    {
        $this->assertNoSwitchRuns();
        $this->configLoader->assertLoaded();
        if ($overrides instanceof RunOverrides) {
            $this->assertValidOverrides($overrides);
        }

        $middlewaresChecked = false;
        if ($this->isRunning()) {
            try {
                $checker = $this->createRunner($overrides, true);
                $config = $this->assertCanStart($overrides, $checker);
                $checker->assertStartable($config);
                $checker->assertMiddlewares($config);
                $middlewaresChecked = true;
            } catch (InvalidEventLoopException $e) {
                throw new InvalidEventLoopException($e->getMessage() . ' The running server was not stopped.', 0, $e);
            } catch (InvalidMiddlewareException $e) {
                throw new InvalidMiddlewareException($e->getMessage() . ' The running server was not stopped.', 0, $e);
            } catch (\InvalidArgumentException $e) {
                throw new \InvalidArgumentException($e->getMessage() . ' The running server was not stopped.', 0, $e);
            } catch (WorkermanExceptionInterface $e) {
                $type = $e::class;

                throw new $type($e->getMessage() . ' The running server was not stopped.', 0, $e);
            }

            try {
                if (!$this->stop($graceful)) {
                    throw new ServerStopFailedException();
                }
            } catch (ServerNotRunningException) {
            }
        }

        return $this->runServer(ServerAction::RESTART, $daemon, $graceful, $overrides, !$middlewaresChecked, $console);
    }

    /**
     * @param \Closure(string): void $warn
     * @throws ZeroDowntimeRestartException
     */
    public function restartWithoutDowntime(bool $daemon, ?RunOverrides $overrides, int $readyTimeout, \Closure $warn): void
    {
        $this->configLoader->assertLoaded();
        $restart = $this->prepareZeroDowntimeRestart($daemon, $overrides, $readyTimeout);

        if (trim((string) @file_get_contents('/proc/sys/net/ipv4/tcp_migrate_req')) !== '1') {
            $warn('net.ipv4.tcp_migrate_req is not 1: a connection that arrives at the moment an old worker closes its port can be reset. See docs/deployment.md.');
        }

        if ($this->kernel->isDebug() && $this->needsCleanProcess()) {
            $this->warnAboutInheritedState('"--zero-downtime" starts the new server from the console process');
        }

        $restart->run(function () use ($overrides): void {
            self::prepareWorkerStart(ServerAction::START, true, false);
            $this->createRunner($overrides, true)->run();
        });
    }

    /**
     * @throws ZeroDowntimeRestartException
     */
    private function prepareZeroDowntimeRestart(bool $daemon, ?RunOverrides $overrides, int $readyTimeout): ZeroDowntimeRestart
    {
        $kept = ' The running server was not changed.';
        if (PHP_OS_FAMILY !== 'Linux') {
            throw new ZeroDowntimeRestartException('"--zero-downtime" works on Linux only.' . $kept);
        }

        if (!$daemon) {
            throw new ZeroDowntimeRestartException('"--zero-downtime" needs "-d": both the old and the new server must run as daemons.' . $kept);
        }

        try {
            $pidFile = $this->getConfiguredPidFile();
            if (HandoverState::otherUsersCanChange($pidFile)) {
                throw new ZeroDowntimeRestartException(sprintf('"--zero-downtime" is not possible: root runs the command, and another user can change the directory of the pid file "%s". Start the server as that user, or put "pid_file" into a directory that only root can change, for example /run/my-app/.', $pidFile));
            }

            $pid = $this->getRunningMasterPid();
            if ($overrides instanceof RunOverrides) {
                $this->assertValidOverrides($overrides);
            }
            $this->assertCanStart($overrides);
            $config = $this->configLoader->getWorkermanConfig();
            $config = $overrides instanceof RunOverrides ? $overrides->applyTo($config) : $config;
            $blocker = HandoverState::serverBlocker($config);
        } catch (ServerNotRunningException $e) {
            throw new ZeroDowntimeRestartException($e->getMessage() . ' "--zero-downtime" needs a running server: use "start".', 0, $e);
        } catch (\Exception $e) {
            throw new ZeroDowntimeRestartException($e->getMessage() . $kept, 0, $e);
        }

        if ($blocker !== null) {
            throw new ZeroDowntimeRestartException(sprintf('"--zero-downtime" is not possible with the new config: %s.', $blocker) . $kept);
        }

        $state = HandoverState::of($pidFile, $pid);
        if (!$state instanceof HandoverState) {
            throw new ZeroDowntimeRestartException('The running server was started by a version without "--zero-downtime". Restart it once without this option.' . $kept);
        }

        if (!Predecessor::isMasterProcess($pid)) {
            throw new ZeroDowntimeRestartException(sprintf('The process %d is not a WorkerMan master of this user.', $pid) . $kept);
        }

        $blocker = $state->blocker ?? HandoverState::systemdBlocker($pid);
        if ($blocker !== null) {
            throw new ZeroDowntimeRestartException(sprintf('"--zero-downtime" is not possible with the running server: %s.', $blocker) . $kept);
        }

        $listens = HandoverState::listens($config);
        if ($listens !== $state->listens) {
            throw new ZeroDowntimeRestartException(sprintf(
                '"--zero-downtime" needs the same listen addresses as the running server (running: %s, new: %s).',
                implode(', ', $state->listens),
                implode(', ', $listens),
            ) . $kept);
        }

        return new ZeroDowntimeRestart($this->processInspector, $pidFile, new Predecessor($state), $readyTimeout);
    }

    /**
     * @return mixed[]
     * @throws InvalidEventLoopException
     * @throws \InvalidArgumentException
     * @throws CacheWarmupException
     */
    private function assertCanStart(?RunOverrides $overrides, ?Runner $checker = null): array
    {
        $loaded = $checker?->loadConfig();
        $configLoader = $this->configLoader->hasTrackedEnvChanged() || ($loaded instanceof ConfigLoader && $this->kernel->isDebug())
            ? $loaded ?? $this->createRunner(null, false)->loadConfig()
            : $this->configLoader;
        $config = $configLoader->getWorkermanConfig();
        if ($overrides instanceof RunOverrides) {
            $config = $overrides->applyTo($config);
        }

        EventLoop::fromConfig($config['event_loop'] ?? null)->workermanClass();
        LogFileMaxSize::fromConfig($config['log_file_max_size'] ?? null);
        WorkerAccount::assertUsable($config['user'] ?? null, $config['group'] ?? null);
        PidFilePath::assertUsable(\is_string($config['pid_file'] ?? null) ? $config['pid_file'] : '');
        $this->assertRuntimeFilesUsable($config);

        foreach (\is_array($config['servers'] ?? null) ? $config['servers'] : [] as $server) {
            $listen = \is_array($server) && \is_string($server['listen'] ?? null) ? $server['listen'] : null;
            if ($listen !== null && ListenScheme::fromListen($listen)->requiresSslContext()) {
                SslContext::fromServerConfig($server, $config['user'] ?? null, $config['group'] ?? null);
            }
        }
        StartCheck::assertServers($config, $this->kernel->getProjectDir());

        return $config;
    }

    /**
     * @param mixed[] $config
     * @throws UnusableRuntimePathException
     */
    private function assertRuntimeFilesUsable(array $config): void
    {
        RootFile::configure($config['user'] ?? null, $config['group'] ?? null);
        foreach (['pid_file', 'log_file', 'stdout_file'] as $key) {
            $path = \is_string($config[$key] ?? null) ? $config[$key] : '';
            if ($path !== '' && is_dir(\dirname($path))) {
                RootFile::assertUsable($path);
            }
        }
    }

    public function missingStaticRoot(): ?string
    {
        return MasterWorker::firstMissingPath(StaticRoots::fromConfig($this->configLoader->getWorkermanConfig()));
    }

    /**
     * @throws ServerNotRunningException
     */
    public function reload(bool $graceful = false): void
    {
        $this->assertNoSwitchRuns();
        posix_kill($this->getRunningMasterPid(), $graceful ? \SIGUSR2 : \SIGUSR1);
    }

    /**
     * @throws ZeroDowntimeRestartException
     */
    private function assertNoSwitchRuns(): void
    {
        if (ZeroDowntimeRestart::isRunning($this->getConfiguredPidFile())) {
            throw new ZeroDowntimeRestartException('A zero-downtime restart is running. Try again when it ends.');
        }
    }

    /**
     * @throws ServerNotRunningException
     */
    public function getStatus(): ?string
    {
        $masterPid = $this->getRunningMasterPid();
        $statusFile = $this->statusFileReader->getStatusFilePath();

        $this->configureRootFiles();
        RootFile::access($statusFile, static fn(string $path): bool => @unlink($path));
        posix_kill($masterPid, \SIGIOT);

        if (!$this->statusFileReader->waitForFile($statusFile, $this->statusFileReader->getStatusTimeout())) {
            return null;
        }

        if (!is_readable($statusFile)) {
            return null;
        }

        StatusText::awaitAnswers($statusFile, $masterPid, $this->statusFileReader->getStatusTimeout());
        $content = RootFile::access($statusFile, $this->consumeFile(...));
        if (!\is_string($content) || $content === '') {
            return null;
        }

        $output = StatusText::format($content, $masterPid);

        return $output !== '' ? $output : null;
    }

    public function getStatusReport(): StatusReport
    {
        return (new StatusCollector($this->configLoader, $this->statusFileReader, $this->processInspector))
            ->collect($this->getRunningMasterPid(...));
    }

    /**
     * @throws ServerNotRunningException
     */
    public function getConnections(): ?string
    {
        $masterPid = $this->getRunningMasterPid();
        $connectionsFile = $this->statusFileReader->getStatusFilePath() . '.connection';

        $this->configureRootFiles();
        RootFile::access($connectionsFile, static fn(string $path): bool => @unlink($path));
        posix_kill($masterPid, \SIGIO);

        if (!$this->statusFileReader->waitForFile($connectionsFile, $this->statusFileReader->getStatusTimeout())) {
            return null;
        }

        if (!is_readable($connectionsFile)) {
            return null;
        }

        $content = RootFile::access($connectionsFile, $this->consumeFile(...));

        return \is_string($content) && $content !== '' ? $content : null;
    }

    /**
     * @throws InvalidRunOverrideException
     * @throws InvalidConfigurationException
     * @throws UnsupportedListenSchemeException
     * @throws UnixSocketException
     * @throws \InvalidArgumentException
     */
    public function assertValidOverrides(RunOverrides $overrides): void
    {
        $overrides->applyTo($this->configLoader->getWorkermanConfig());

        if ($overrides->maxRequests !== null && !$this->usesBundleRequestHandler()) {
            throw new InvalidRunOverrideException('"--max-requests" has no effect in this application, because the service "workerman.http_request_handler" is replaced or decorated. Set "reload_strategy.max_requests" in the YAML config.');
        }

        $unixPrefix = ListenScheme::HttpUnix->value . '://';
        if ($overrides->listen !== null && str_starts_with($overrides->listen, $unixPrefix) && $this->isRunning()) {
            UnixSocketWorker::assertSocketLocation(PharHelper::resolveRuntimePath(
                substr($overrides->listen, \strlen($unixPrefix)),
                $this->kernel->getProjectDir(),
            ));
        }
    }

    private function usesBundleRequestHandler(): bool
    {
        $kernel = clone $this->kernel;
        $kernel->boot();

        return $kernel->getContainer()->get('workerman.http_request_handler') instanceof HttpRequestHandler;
    }

    public function isRunning(): bool
    {
        $masterPid = $this->getMasterPid(true);
        $fingerprint = $this->loadMasterFingerprint();

        return $this->isVerifiedMaster($masterPid, $fingerprint);
    }

    /**
     * @internal
     */
    public static function prepareWorkerStart(ServerAction $action, bool $daemon, bool $graceful): void
    {
        Worker::$daemonize = $daemon;

        $command = $action->value;
        if ($daemon) {
            $command .= ' -d';
        }
        if ($graceful) {
            $command .= ' -g';
        }

        Worker::$command = $command;

        $signals = [\SIGINT, \SIGTERM, \SIGHUP, \SIGTSTP, \SIGQUIT, \SIGUSR1, \SIGUSR2, \SIGIOT, \SIGIO, \SIGPIPE];
        foreach ($signals as $signal) {
            pcntl_signal($signal, \SIG_DFL);
        }
    }

    private function runServer(ServerAction $action, bool $daemon, bool $graceful, ?RunOverrides $overrides, bool $checksMiddlewares, ?Application $console): int
    {
        if ($this->needsCleanProcess()) {
            $this->warnAboutInheritedState(CleanStart::replaceProcess($console, $this->kernel, [
                'action' => $action->value,
                'daemon' => $daemon,
                'graceful' => $graceful,
                'overrides' => $overrides instanceof RunOverrides ? get_object_vars($overrides) : null,
                'checksMiddlewares' => $checksMiddlewares,
                'cacheWarmupTimeout' => $this->resolveCacheWarmupTimeout(),
            ]));
        }

        self::prepareWorkerStart($action, $daemon, $graceful);

        return $this->createRunner($overrides, $checksMiddlewares)->run();
    }

    private function needsCleanProcess(): bool
    {
        return !PharHelper::isPhar();
    }

    private function warnAboutInheritedState(string $reason): void
    {
        $config = $this->configLoader->getWorkermanConfig();
        $logFile = \is_string($config['log_file'] ?? null) ? $config['log_file'] : '';
        if ($logFile === '') {
            return;
        }

        $line = \sprintf("[%s] [WARN] The master keeps the code of the console command, so a reload can keep old code, configuration and env values: %s. Restart the server after a change.\n", \date('Y-m-d H:i:s'), $reason);
        $this->configureRootFiles();
        WorkerLogFile::prepare($logFile, \dirname($this->getConfiguredPidFile()));
        RootFile::createDirectory(\dirname($logFile));
        RootFile::access($logFile, static fn(string $path): int|false => @\file_put_contents($path, $line, \FILE_APPEND | \LOCK_EX));
    }

    /**
     * @throws ServerNotRunningException
     */
    private function getRunningMasterPid(): int
    {
        $masterPid = $this->getMasterPid();
        $fingerprint = $this->loadMasterFingerprint();

        if (!$this->isVerifiedMaster($masterPid, $fingerprint)) {
            throw $this->notRunningException($masterPid, $fingerprint);
        }

        return $masterPid;
    }

    private function isVerifiedMaster(int $masterPid, ?MasterFingerprint $fingerprint): bool
    {
        return $this->processInspector->isMasterRunning($masterPid, $fingerprint)
            && (!HandoverState::otherUsersCanChange($this->getConfiguredPidFile()) || ServerProcess::isMaster($masterPid));
    }

    private function notRunningException(int $masterPid, ?MasterFingerprint $fingerprint): ServerNotRunningException
    {
        if ($masterPid <= 0) {
            return ServerNotRunningException::noPidFile();
        }

        if (!$this->processInspector->isProcessAlive($masterPid)) {
            return ServerNotRunningException::processDead($masterPid);
        }

        return ServerNotRunningException::unverifiable($masterPid, $fingerprint instanceof MasterFingerprint);
    }

    private function getMasterPid(bool $starts = false): int
    {
        $pidFile = $this->getConfiguredPidFile();
        $denial = MasterAccess::denial($pidFile, $starts);
        if ($denial !== null) {
            throw new ServerPermissionException($denial);
        }

        if ($pidFile === '' || !is_file($pidFile)) {
            return 0;
        }

        $content = file_get_contents($pidFile);

        return \is_string($content) ? (int) $content : 0;
    }

    private function getStopTimeout(): int
    {
        $config = $this->configLoader->getWorkermanConfig();
        $timeout = $config['stop_timeout'] ?? 2;

        return \is_int($timeout) ? $timeout : 2;
    }

    private function getGracefulStopTimeout(): int
    {
        $config = $this->configLoader->getWorkermanConfig();
        $timeout = $config['graceful_stop_timeout'] ?? 30;

        return \is_int($timeout) && $timeout >= 1 ? $timeout : 30;
    }

    private function createRunner(?RunOverrides $overrides, bool $checksMiddlewares): Runner
    {
        return new Runner($this->createKernelFactory(), $this->resolveCacheWarmupTimeout(), $this->logger, $overrides, $checksMiddlewares);
    }

    private function createKernelFactory(): KernelFactory
    {
        return new KernelFactory(
            fn(): KernelInterface => $this->kernel,
            [],
        );
    }

    private function resolveCacheWarmupTimeout(): int
    {
        return CacheWarmupTimeoutConfig::resolve();
    }

    private function consumeFile(string $path): ?string
    {
        $directory = \dirname($path);
        $tempPath = $directory . '/.' . \basename($path) . '.' . \bin2hex(\random_bytes(8)) . '.tmp';

        if (!@\rename($path, $tempPath)) {
            return null;
        }

        $content = @\file_get_contents($tempPath);

        $this->unlinkSafely($tempPath, $path);

        if (!\is_string($content) || $content === '') {
            if (!\is_string($content)) {
                $this->logger->warning('Failed to read renamed status file', [
                    'path' => $path,
                    'temp_path' => $tempPath,
                    'error' => error_get_last()['message'] ?? 'Unknown error',
                ]);
            }
            return null;
        }

        return $content;
    }

    private function unlinkSafely(string $tempPath, string $originalPath): void
    {
        if (!@\unlink($tempPath)) {
            $this->logger->warning('Failed to unlink renamed status file', [
                'path' => $originalPath,
                'temp_path' => $tempPath,
                'error' => error_get_last()['message'] ?? 'Unknown error',
            ]);
        }
    }

    private function cleanupMasterFingerprint(): void
    {
        $pidFile = $this->getConfiguredPidFile();
        if ($pidFile === '') {
            return;
        }

        $fingerprintPath = $pidFile . '.fingerprint';
        $this->configureRootFiles();
        RootFile::access($fingerprintPath, function (string $path) use ($fingerprintPath): void {
            if (\is_file($path) && !@\unlink($path)) {
                $this->logger->warning('Failed to remove master fingerprint file', [
                    'path' => $fingerprintPath,
                    'error' => error_get_last()['message'] ?? 'Unknown error',
                ]);
            }
        });
    }

    private function configureRootFiles(): void
    {
        $config = $this->configLoader->getWorkermanConfig();
        RootFile::configure($config['user'] ?? null, $config['group'] ?? null);
    }

    private function loadMasterFingerprint(): ?MasterFingerprint
    {
        $pidFile = $this->getConfiguredPidFile();
        if ($pidFile === '') {
            return null;
        }

        return MasterFingerprint::readFrom($pidFile . '.fingerprint');
    }

    private function getConfiguredPidFile(): string
    {
        $config = $this->configLoader->getWorkermanConfig();
        $pidFile = $config['pid_file'] ?? '';

        return \is_string($pidFile) ? $pidFile : '';
    }
}

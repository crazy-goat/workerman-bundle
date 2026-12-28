<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Handover\Handover;
use CrazyGoat\WorkermanBundle\Handover\HandoverState;
use CrazyGoat\WorkermanBundle\Handover\HandoverWorker;
use CrazyGoat\WorkermanBundle\Handover\Predecessor;
use CrazyGoat\WorkermanBundle\MasterFingerprint;
use CrazyGoat\WorkermanBundle\Metrics\MetricsEndpoint;
use CrazyGoat\WorkermanBundle\Util\ProcessTerminator;
use CrazyGoat\WorkermanBundle\Util\SharedRecord;
use Workerman\Events\EventInterface;
use Workerman\Events\Select;
use Workerman\Timer;
use Workerman\Worker;

class MasterWorker extends Worker
{
    private const SIGNAL_CHECK_SECONDS = 1.0;

    private const FOREGROUND_SIGINT_DELAY = 1;

    /** @internal */
    public ?bool $hardExit = null;

    /** @internal */
    public int $hardTimeLimit = 0;

    /** @internal */
    public ?RequestSlot $requestSlot = null;

    /**
     * @internal
     * @var array<int, SharedRecord>
     */
    public array $metricsRecords = [];

    private static bool $gracefulSigterm = false;

    private static int $gracefulStopTimeout = 30;

    /** @var list<string> */
    private static array $staticRoots = [];

    /** @var mixed[] */
    private static array $handoverConfig = [];

    private static ?int $handoverTimer = null;

    private static ?float $retireDeadline = null;

    private static ?\Throwable $startFailure = null;

    /** @var resource|null */
    private static $startChannel;

    private static bool $parsingStartCommand = false;

    /**
     * @param mixed[] $config
     */
    public static function configureHandover(#[\SensitiveParameter] array $config): void
    {
        self::$handoverConfig = ['servers' => $config['servers'] ?? []];
    }

    public static function configureGracefulSigterm(bool $enabled, int $timeout): void
    {
        self::$gracefulSigterm = $enabled;
        self::$gracefulStopTimeout = max(1, $timeout);
    }

    public static function stopGracefully(): void
    {
        self::$gracefulStop = true;
    }

    public static function stopAtOnce(): void
    {
        self::$gracefulStop = false;
    }

    public static function stopTimeout(): float
    {
        return self::$stopTimeout;
    }

    /**
     * @param list<string> $roots
     */
    public static function configureStaticRoots(array $roots): void
    {
        self::$staticRoots = $roots;
    }

    /**
     * @param list<string> $paths
     */
    public static function firstMissingPath(array $paths): ?string
    {
        clearstatcache(true);
        foreach ($paths as $path) {
            if (!file_exists($path)) {
                return $path;
            }
        }

        return null;
    }

    public static function useStartFile(string $startFile): void
    {
        self::$startFile = $startFile;
    }

    public function run(): void
    {
        HardTimeLimit::forgetInChild($this->requestSlot);
        MetricsEndpoint::closeInChild($this);
        ProcessTerminator::terminateAfterShutdown($this->hardExit);

        parent::run();
    }

    public static function masterPid(): int
    {
        return self::$masterPid;
    }

    public static function log(\Stringable|string $msg, bool $decorated = false): void
    {
        if ($msg instanceof \Throwable && static::$status === static::STATUS_STARTING) {
            self::$startFailure = $msg;
        }

        $write = WorkerLogFile::write(...);
        $written = self::onFile(static::$logFile, static function () use ($msg, $decorated, $write): bool {
            $write(static::$logFile, static function () use ($msg, $decorated): void {
                parent::log($msg, $decorated);
            });

            return true;
        });

        if ($written !== true && !is_dir(\dirname(static::$logFile))) {
            WorkerLogFile::report(static::$logFile, 'its directory does not exist');
        }

        if ($written !== true && !static::$daemonize) {
            static::safeEcho(trim((string) $msg) . "\n", $decorated);
        }
    }

    public static function signalHandler(int $signal, mixed ...$args): void
    {
        if ($signal === \SIGURG) {
            self::handOver();

            return;
        }

        if (self::isRepeatedStop($signal) || self::refusesReload($signal)) {
            return;
        }

        self::limitTheDrain($signal);

        $gracefulTerm = $signal === \SIGTERM && self::$gracefulSigterm;
        if (($signal !== \SIGQUIT && !$gracefulTerm) || self::$masterPid !== \posix_getpid()) {
            parent::signalHandler($signal, ...$args);

            return;
        }

        self::$gracefulStop = true;
        self::stopAll(0, $signal === \SIGQUIT ? 'received signal SIGQUIT' : 'received signal SIGTERM (graceful)');
        self::killWorkersAfterGracefulTimeout();
    }

    private static function handOver(): void
    {
        if (HandoverState::otherUsersCanChange(self::$pidFile)) {
            return;
        }

        if (self::$masterPid !== \posix_getpid()) {
            if (self::pidInFile() === \posix_getppid()) {
                return;
            }

            WorkerDrain::endBeforeKill(self::$gracefulStopTimeout);
            Handover::drain(self::$workers);
            self::$gracefulStop = true;
            self::stopAll();

            return;
        }

        if (self::$status === self::STATUS_SHUTDOWN) {
            return;
        }

        $successor = self::pidInFile();
        if ($successor <= 0 || $successor === self::$masterPid || !\posix_kill($successor, 0) || !HandoverState::of(self::$pidFile, $successor) instanceof HandoverState) {
            self::log('Ignored SIGURG: no new master took over');

            return;
        }

        self::log('Workerman hands over to the new master');
        self::stopHandoverTimer();
        self::$gracefulStop = true;
        self::$status = self::STATUS_SHUTDOWN;
        foreach (self::$pidMap as $workerId => $pids) {
            $signal = self::$workers[$workerId]->getSocketName() === 'none' ? \SIGQUIT : \SIGURG;
            foreach ($pids as $pid) {
                \posix_kill($pid, $signal);
            }
        }

        self::killWorkersAfterGracefulTimeout();
        Timer::add(1, self::checkIfChildRunning(...));
    }

    private static function killWorkersAfterGracefulTimeout(): void
    {
        Timer::add(self::$gracefulStopTimeout, static function (): void {
            foreach (self::getAllWorkerPids() as $pid) {
                @\posix_kill($pid, \SIGKILL);
            }
        }, [], false);
    }

    protected static function parseCommand(): void
    {
        if (Handover::isSuccessor()) {
            return;
        }

        self::refuseRestartWithoutDowntime();
        self::refuseCommandWithoutServer();

        if (self::isStartCommand()) {
            \register_shutdown_function(static function (): void {
                if (self::$parsingStartCommand) {
                    exit(1);
                }
            });
            self::$parsingStartCommand = true;
        }

        try {
            parent::parseCommand();
        } finally {
            self::$parsingStartCommand = false;
        }
    }

    private static function isStartCommand(): bool
    {
        return \in_array(self::commandWord(), ['start', 'restart'], true);
    }

    /**
     * @internal
     */
    public static function controlsRunningServer(): bool
    {
        return !\in_array(self::commandWord(), ['', 'start', 'restart'], true);
    }

    /**
     * @internal
     */
    public static function commandWord(): string
    {
        foreach (static::getArgv() as $value) {
            if (\in_array($value, ['start', 'restart', 'stop', 'reload', 'status', 'connections'], true)) {
                return $value;
            }
        }

        return '';
    }

    private static function refuseCommandWithoutServer(): void
    {
        if (!self::controlsRunningServer()) {
            return;
        }

        $pid = self::pidInFile();
        if ($pid > 0 && static::checkMasterIsAlive($pid)) {
            return;
        }

        static::log(\sprintf('Workerman[%s] not run', \basename(static::$startFile)));
        exit(1);
    }

    private static function refuseRestartWithoutDowntime(): void
    {
        $arguments = static::getArgv();
        if (self::commandWord() !== 'restart' || !\in_array('--zero-downtime', $arguments, true)) {
            return;
        }

        $pid = self::pidInFile();
        $reason = match (true) {
            !\in_array('-d', $arguments, true) => '"--zero-downtime" needs "-d": both the old and the new server must run as daemons. The running server was not changed.',
            $pid <= 0 || !static::checkMasterIsAlive($pid) => '"--zero-downtime" needs a running server: use "start".',
            default => '"--zero-downtime" does not work through the front controller. Run "bin/console workerman:server restart -d --zero-downtime". The running server was not changed.',
        };

        \fwrite(\STDERR, $reason . "\n");
        exit(1);
    }

    protected static function daemonize(): void
    {
        if (!static::$daemonize || \DIRECTORY_SEPARATOR !== '/') {
            return;
        }

        \umask(0);
        if (Handover::isSuccessor()) {
            self::continueInChild();
        } else {
            self::leaveLauncher();
        }

        if (\posix_setsid() === -1) {
            throw new \RuntimeException('Setsid fail');
        }
        self::continueInChild();
    }

    private static function leaveLauncher(): void
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        if ($pair === false) {
            throw new \RuntimeException('Cannot create a socket pair');
        }
        [$report, $channel] = $pair;

        $pid = \pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('Fork fail');
        }
        if ($pid > 0) {
            \fclose($channel);
            exit(StartReport::exitCode($report, StartReport::TIMEOUT, static::$logFile));
        }
        \fclose($report);
        self::$startChannel = $channel;
    }

    private static function continueInChild(): void
    {
        $pid = \pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('Fork fail');
        }
        if ($pid > 0) {
            ProcessTerminator::terminate(0, true);
        }
    }

    public static function reportStartFailure(): bool
    {
        $failure = self::$startFailure;
        if (!$failure instanceof \Throwable) {
            return false;
        }

        foreach (self::getAllWorkerPids() as $pid) {
            @\posix_kill($pid, \SIGKILL);
        }

        $reason = StartReport::describe($failure);
        if (Handover::isSuccessor()) {
            Handover::report('fail ' . $reason);
        } elseif (self::$startChannel !== null) {
            self::closeStartChannel($reason);
        } else {
            \fwrite(\STDERR, sprintf("Workerman did not start: %s\n", $reason));
        }

        return true;
    }

    private static function closeStartChannel(?string $report): void
    {
        if (self::$startChannel === null) {
            return;
        }

        if ($report !== null) {
            StartReport::send(self::$startChannel, $report);
        }
        \fclose(self::$startChannel);
        self::$startChannel = null;
    }

    protected static function installSignal(): void
    {
        parent::installSignal();

        if (self::$daemonize) {
            \pcntl_signal(\SIGURG, self::signalHandler(...), false);
        }
    }

    public static function wakeForSignals(EventInterface $loop): void
    {
        if ($loop instanceof Select) {
            $loop->repeat(self::SIGNAL_CHECK_SECONDS, static function (): void {
            });
        }
    }

    protected static function reinstallSignal(): void
    {
        parent::reinstallSignal();

        if (self::$globalEvent instanceof EventInterface) {
            self::wakeForSignals(self::$globalEvent);
        }

        if (self::$daemonize) {
            self::$globalEvent?->onSignal(\SIGURG, self::signalHandler(...));
        }
    }

    protected static function exitAndClearAll(): void
    {
        if (self::$pidFile !== '') {
            $keepState = HandoverState::otherUsersCanChange(self::$pidFile);
            RootFile::access(self::$pidFile, static function (string $path) use ($keepState): void {
                \clearstatcache(true);
                if (\is_file($path) && (int) \file_get_contents($path) === self::$masterPid) {
                    if (!$keepState) {
                        @\unlink(HandoverState::path($path));
                    }
                    @\unlink($path . '.fingerprint');
                    @\unlink($path);
                }
            });
            self::$pidFile = '';
        }

        foreach (self::$workers as $worker) {
            if ($worker instanceof UnixSocketWorker) {
                $worker->keepSocketOfAnotherServer();
            }
        }

        parent::exitAndClearAll();
    }

    protected static function checkPortAvailable(): void
    {
        if (Handover::isSuccessor()) {
            return;
        }

        $workers = self::$workers;
        $withIpv6Only = \array_filter($workers, static fn(Worker $worker): bool => self::ipv6Only($worker) !== null);

        self::$workers = \array_diff_key($workers, $withIpv6Only);
        try {
            parent::checkPortAvailable();
        } finally {
            self::$workers = $workers;
        }
        $unchecked = \array_filter($workers, static fn(Worker $worker): bool => $worker->transport === 'ssl');
        \array_map(self::assertPortAvailable(...), $withIpv6Only + $unchecked);

        foreach (self::$workers as $worker) {
            if ($worker instanceof UnixSocketWorker) {
                $worker->assertSocketAvailable();
            }
        }
    }

    private static function ipv6Only(Worker $worker): ?bool
    {
        $options = \is_resource($worker->socketContext) ? \stream_context_get_options($worker->socketContext) : [];

        return $options['socket']['ipv6_v6only'] ?? null;
    }

    private static function assertPortAvailable(Worker $worker): void
    {
        $address = \parse_url($worker->getSocketName());
        if (\DIRECTORY_SEPARATOR !== '/' || self::$status !== self::STATUS_STARTING || !\in_array($worker->transport, ['tcp', 'ssl'], true) || !isset($address['host'], $address['port'])) {
            return;
        }

        $errorCode = 0;
        $error = '';
        $probe = \sprintf('tcp://%s:%d', $address['host'], $address['port']);
        $server = @\stream_socket_server(
            $probe,
            $errorCode,
            $error,
            \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN,
            \stream_context_create(['socket' => \array_filter(['ipv6_v6only' => self::ipv6Only($worker)], \is_bool(...))]),
        );
        if ($server === false) {
            throw new \RuntimeException(\sprintf('Cannot listen on %s: %s', $probe, $error));
        }
        \fclose($server);
    }

    private static function isRepeatedStop(int $signal): bool
    {
        return self::isFastStop($signal) && WorkerDrain::isFinishing();
    }

    private static function isFastStop(int $signal): bool
    {
        return \in_array($signal, [\SIGINT, \SIGTERM, \SIGHUP, \SIGTSTP], true);
    }

    private static function limitTheDrain(int $signal): void
    {
        if (self::$masterPid === \posix_getpid()) {
            return;
        }

        if ($signal === \SIGQUIT) {
            WorkerDrain::endBeforeKill(self::$gracefulStopTimeout);
        } elseif (self::isFastStop($signal)) {
            $signalledLate = $signal === \SIGINT && !self::$daemonize ? self::FOREGROUND_SIGINT_DELAY : 0;
            WorkerDrain::endBeforeKill(self::$stopTimeout - $signalledLate);
        }
    }

    private static function refusesReload(int $signal): bool
    {
        if (($signal !== \SIGUSR1 && $signal !== \SIGUSR2) || self::$masterPid !== \posix_getpid()) {
            return false;
        }

        $missing = self::firstMissingPath(self::$staticRoots);
        if ($missing === null) {
            return false;
        }

        self::log(\sprintf('Reload cancelled, the old workers keep running: the root directory "%s" of the static files middleware does not exist. Create it and reload again, or restart the server if you changed the path.', $missing));

        return true;
    }

    public static function resetStd(): void
    {
        self::closeStartChannel(self::$masterPid === \getmypid() ? StartReport::STARTED : null);

        StandardStreams::close();

        $configured = static::$stdoutFile;
        $open = static function () use ($configured): bool {
            parent::resetStd();
            if (self::$daemonize && DIRECTORY_SEPARATOR === '/') {
                StandardStreams::open(self::$stdoutFile, self::$outputStream, static::$stdoutFile === $configured);
            }
            if (self::$daemonize) {
                RootFile::shareWithWorkers(static::$stdoutFile);
            }

            return true;
        };

        if (self::onFile(static::$stdoutFile, $open) === true) {
            return;
        }

        static::$stdoutFile = '/dev/null';
        try {
            $open();
        } finally {
            static::$stdoutFile = $configured;
        }
    }

    public function setUserAndGroup(): void
    {
        parent::setUserAndGroup();

        StandardStreams::followUser(self::$stdoutFile);
    }

    protected static function init(): void
    {
        $logFile = static::$logFile;
        if ($logFile === '' || $logFile === '/dev/null' || str_contains($logFile, '://')) {
            parent::init();

            return;
        }

        RootFile::access($logFile, static function (string $path): void {
            if (!is_file($path) && @touch($path)) {
                @chmod($path, 0644);
            }
        });

        static::$logFile = '/dev/null';
        try {
            parent::init();
        } finally {
            static::$logFile = $logFile;
        }
    }

    protected static function lock(int $flag = \LOCK_EX): void
    {
        self::onFile(static::$pidFile, static function () use ($flag): void {
            parent::lock($flag);
        }, '.lock');
    }

    public static function runAll(): void
    {
        pcntl_async_signals(false);
        self::$startFailure = null;

        parent::runAll();
    }

    protected static function saveMasterPid(): void
    {
        self::forgetStateOfTheOldServer();
        HardTimeLimit::start(self::$workers, self::getAllWorkerPids(...), self::log(...));

        if (Handover::isSuccessor()) {
            self::announceAsSuccessor();

            return;
        }

        if (DIRECTORY_SEPARATOR !== '/') {
            return;
        }

        $saved = self::onFile(static::$pidFile, static function (): bool {
            parent::saveMasterPid();

            return true;
        });
        if ($saved !== true) {
            throw new \RuntimeException('can not save pid to ' . static::$pidFile);
        }

        $pid = self::$masterPid;
        $pidFile = self::$pidFile;

        if ($pid <= 0 || $pidFile === '') {
            return;
        }

        try {
            $fingerprint = MasterFingerprint::capture();
            RootFile::access($pidFile . '.fingerprint', $fingerprint->writeTo(...));
        } catch (\Throwable $e) {
            self::log('Unable to write master fingerprint: ' . $e->getMessage());
        }

        self::handoverState()->writeTo($pidFile);
    }

    protected static function forkOneWorkerForLinux(Worker $worker): void
    {
        HardTimeLimit::fork(
            $worker,
            static function () use ($worker): void {
                parent::forkOneWorkerForLinux($worker);
            },
            self::getAllWorkerPids(...),
            self::$pidFile,
        );
    }

    private static function forgetStateOfTheOldServer(): void
    {
        if (self::$pidFile !== '') {
            RestartBackoff::reset(\dirname(self::$pidFile));
            SchedulerWorker::forgetImmediateRuns(\dirname(self::$pidFile));
        }
    }

    private static function announceAsSuccessor(): void
    {
        self::$masterPid = \posix_getpid();
        self::$handoverTimer = Timer::add(1, self::superviseHandover(...));
        Handover::report('master ' . self::handoverState()->toJson());
    }

    private static function superviseHandover(): void
    {
        $predecessor = Handover::predecessor();
        if (self::pidInFile() !== self::$masterPid) {
            if (!\posix_kill(Handover::coordinatorPid(), 0)) {
                \posix_kill(-\posix_getpgrp(), \SIGKILL);
            }
        } elseif (!$predecessor instanceof Predecessor || $predecessor->isGone()) {
            self::stopHandoverTimer();
        } elseif (self::$retireDeadline === null) {
            self::$retireDeadline = \microtime(true) + $predecessor->state->gracefulStopTimeout + 5;
            if ($predecessor->isMasterAlive()) {
                \posix_kill($predecessor->state->pid, \SIGURG);
            }
        } elseif (\microtime(true) > self::$retireDeadline) {
            $predecessor->kill();
        }
    }

    private static function pidInFile(): int
    {
        \clearstatcache(true);

        return (int) @\file_get_contents(self::$pidFile);
    }

    private static function stopHandoverTimer(): void
    {
        if (self::$handoverTimer !== null) {
            Timer::del(self::$handoverTimer);
            self::$handoverTimer = null;
        }
    }

    private static function handoverState(): HandoverState
    {
        $slots = 0;
        foreach (self::$workers as $worker) {
            $slots += $worker instanceof HandoverWorker ? $worker->count : 0;
        }

        return new HandoverState(
            self::$masterPid,
            MasterFingerprint::readStartTimeForPid(self::$masterPid),
            \posix_getpgrp(),
            self::$gracefulStopTimeout,
            $slots,
            HandoverState::blocker(self::$handoverConfig, self::$daemonize),
            HandoverState::listens(self::$handoverConfig),
        );
    }

    protected static function writeStatisticsToStatusFile(): void
    {
        self::writeReport(static::$statisticsFile, \SIGIOT, static function (): void {
            parent::writeStatisticsToStatusFile();
        });
    }

    protected static function writeConnectionsStatisticsToStatusFile(): void
    {
        self::writeReport(static::$connectionsFile, \SIGIO, static function (): void {
            parent::writeConnectionsStatisticsToStatusFile();
        });
    }

    protected static function formatProcessStatusData(): string
    {
        $report = self::onFile(static::$statisticsFile, static fn(): string => parent::formatProcessStatusData());

        return is_string($report) ? $report : '';
    }

    protected static function formatConnectionStatusData(): string
    {
        $report = self::onFile(static::$connectionsFile, static fn(): string => parent::formatConnectionStatusData());

        return is_string($report) ? $report : '';
    }

    /**
     * @param \Closure(): void $write
     */
    private static function writeReport(string &$file, int $signal, \Closure $write): void
    {
        $isMaster = self::$masterPid === \posix_getpid();
        $unreached = self::onFile($file, static function () use (&$file, $isMaster, $write): array {
            $write();
            if ($isMaster) {
                RootFile::shareWithWorkers($file);
            }

            return $isMaster
                ? \array_filter(self::getAllWorkerPids(), static fn(int $pid): bool => !@\posix_kill($pid, 0))
                : [];
        });

        foreach (is_array($unreached) ? $unreached : [] as $pid) {
            @\posix_kill($pid, $signal);
        }
    }

    /**
     * @template T
     * @param \Closure(): T $action
     * @return T|null
     */
    private static function onFile(string &$file, \Closure $action, string $suffix = ''): mixed
    {
        $configured = $file;

        return RootFile::access($configured . $suffix, static function (string $path) use (&$file, $configured, $action, $suffix): mixed {
            $file = substr($path, 0, strlen($path) - strlen($suffix));
            set_error_handler(static fn(): bool => false);
            try {
                return $action();
            } finally {
                restore_error_handler();
                $file = $configured;
            }
        });
    }
}

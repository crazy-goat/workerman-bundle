<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Handover\Handover;
use CrazyGoat\WorkermanBundle\Handover\HandoverState;
use CrazyGoat\WorkermanBundle\Handover\HandoverWorker;
use CrazyGoat\WorkermanBundle\Handover\Predecessor;
use CrazyGoat\WorkermanBundle\MasterFingerprint;
use CrazyGoat\WorkermanBundle\Util\ProcessTerminator;
use Workerman\Timer;
use Workerman\Worker;

class MasterWorker extends Worker
{
    private const OPEN_STDERR = '/dev/fd/2';

    /** @internal */
    public ?bool $hardExit = null;

    /** @var list<resource> */
    private static array $stdioStreams = [];

    private static bool $gracefulSigterm = false;

    private static int $gracefulStopTimeout = 30;

    /** @var list<string> */
    private static array $staticRoots = [];

    /** @var mixed[] */
    private static array $handoverConfig = [];

    private static ?int $handoverTimer = null;

    private static ?float $retireDeadline = null;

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

    public function run(): void
    {
        ProcessTerminator::terminateAfterShutdown($this->hardExit);

        parent::run();
    }

    public static function masterPid(): int
    {
        return self::$masterPid;
    }

    public static function log(\Stringable|string $msg, bool $decorated = false): void
    {
        $written = self::onFile(static::$logFile, static function () use ($msg, $decorated): bool {
            parent::log($msg, $decorated);

            return true;
        });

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

        if (self::refusesReload($signal)) {
            return;
        }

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
        if (!Handover::isSuccessor()) {
            parent::parseCommand();
        }
    }

    protected static function installSignal(): void
    {
        parent::installSignal();

        if (self::$daemonize) {
            \pcntl_signal(\SIGURG, self::signalHandler(...), false);
        }
    }

    protected static function reinstallSignal(): void
    {
        parent::reinstallSignal();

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
                    @\unlink($path);
                }
            });
            self::$pidFile = '';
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
        \array_map(self::assertPortAvailable(...), $withIpv6Only);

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
        if (\DIRECTORY_SEPARATOR !== '/' || self::$status !== self::STATUS_STARTING || $worker->transport !== 'tcp' || !isset($address['host'], $address['port'])) {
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
            \stream_context_create(['socket' => ['ipv6_v6only' => self::ipv6Only($worker)]]),
        );
        if ($server === false) {
            throw new \RuntimeException(\sprintf('Cannot listen on %s: %s', $probe, $error));
        }
        \fclose($server);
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
        foreach (self::$stdioStreams as $stream) {
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }
        self::$stdioStreams = [];

        $configured = static::$stdoutFile;
        $open = static function () use ($configured): bool {
            parent::resetStd();
            self::openStandardStreams(static::$stdoutFile === $configured);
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

    private static function openStandardStreams(bool $errorLogByPath): void
    {
        if (!self::$daemonize || DIRECTORY_SEPARATOR !== '/') {
            return;
        }

        if (!is_resource(self::$outputStream)) {
            $sink = @fopen('/dev/null', 'w');
            if ($sink !== false) {
                self::$stdioStreams[] = $sink;
            }
        }

        $stream = @fopen(self::$stdoutFile, 'a');
        $stderrTarget = self::$stdoutFile;
        if ($stream === false) {
            $stream = @fopen('/dev/null', 'w');
            $stderrTarget = '/dev/null';
        }

        if ($stream !== false) {
            self::$stdioStreams[] = $stream;
        }

        if (ini_get('error_log') === '') {
            @ini_set('error_log', $errorLogByPath || $stderrTarget === '/dev/null' ? $stderrTarget : self::OPEN_STDERR);
        }
    }

    public function setUserAndGroup(): void
    {
        parent::setUserAndGroup();

        if (ini_get('error_log') === self::OPEN_STDERR && \posix_geteuid() !== 0) {
            @ini_set('error_log', self::$stdoutFile);
        }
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

        parent::runAll();
    }

    protected static function saveMasterPid(): void
    {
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
            try {
                return $action();
            } finally {
                $file = $configured;
            }
        });
    }
}

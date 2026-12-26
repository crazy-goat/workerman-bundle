<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\MasterFingerprint;
use Workerman\Timer;
use Workerman\Worker;

final class MasterWorker extends Worker
{
    /** @var list<resource> */
    private static array $stdioStreams = [];

    private static bool $gracefulSigterm = false;

    private static int $gracefulStopTimeout = 30;

    /** @var list<string> */
    private static array $staticRoots = [];

    public static function configureGracefulSigterm(bool $enabled, int $timeout): void
    {
        self::$gracefulSigterm = $enabled;
        self::$gracefulStopTimeout = max(1, $timeout);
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

    public static function masterPid(): int
    {
        return self::$masterPid;
    }

    public static function signalHandler(int $signal, mixed ...$args): void
    {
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

        Timer::add(self::$gracefulStopTimeout, static function (): void {
            foreach (self::getAllWorkerPids() as $pid) {
                @\posix_kill($pid, \SIGKILL);
            }
        }, [], false);
    }

    protected static function checkPortAvailable(): void
    {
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

        parent::resetStd();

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
            @ini_set('error_log', $stderrTarget);
        }
    }

    public static function runAll(): void
    {
        pcntl_async_signals(false);

        parent::runAll();
    }

    protected static function saveMasterPid(): void
    {
        parent::saveMasterPid();

        $pid = self::$masterPid;
        $pidFile = self::$pidFile;

        if ($pid <= 0 || $pidFile === '') {
            return;
        }

        try {
            MasterFingerprint::capture()->writeTo($pidFile . '.fingerprint');
        } catch (\Throwable $e) {
            self::log('Unable to write master fingerprint: ' . $e->getMessage());
        }
    }
}

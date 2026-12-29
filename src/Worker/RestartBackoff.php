<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Exception\WorkerStartException;
use CrazyGoat\WorkermanBundle\Util\ProcessTerminator;
use Workerman\Worker;

final readonly class RestartBackoff
{
    public const UNSAVED_WAIT = 5;

    private const SLEEP_SLICE_MICROSECONDS = 100_000;

    /** @var \Closure(int, \Closure(): mixed): void */
    private \Closure $sleep;

    /** @var \Closure(): int */
    private \Closure $now;

    private int $maxDelay;

    /**
     * @param \Closure(int, \Closure(): mixed): void|null $sleep
     * @param \Closure(): int|null     $now
     */
    public function __construct(
        private string $runtimeDir,
        private int $delay = 0,
        int $maxDelay = 60,
        private int $maxFailures = 10,
        private int $healthyAfter = 30,
        ?\Closure $sleep = null,
        ?\Closure $now = null,
        private bool $delaysFailedStartsOnly = false,
    ) {
        $this->maxDelay = max($maxDelay, $delay);
        $this->sleep = $sleep ?? $this->interruptibleSleep(...);
        $this->now = $now ?? time(...);
    }

    /**
     * @param mixed[] $restartConfig
     */
    public static function fromConfig(
        string $runtimeDir,
        array $restartConfig,
        ?int $delay = null,
        ?int $maxDelay = null,
    ): self {
        $delay ??= self::intValue($restartConfig['delay'] ?? 0);

        return new self(
            runtimeDir: $runtimeDir,
            delay: max(1, $delay),
            maxDelay: $maxDelay ?? self::intValue($restartConfig['max_delay'] ?? 60),
            maxFailures: self::intValue($restartConfig['max_failures'] ?? 10),
            healthyAfter: self::intValue($restartConfig['healthy_after'] ?? 30),
            delaysFailedStartsOnly: $delay <= 0,
        );
    }

    /**
     * @template T
     * @param \Closure(): T $boot
     * @return T
     * @throws WorkerStartException
     */
    public function guardStart(Worker $worker, string $key, string $kind, string $label, \Closure $boot): mixed
    {
        $log = static fn(string $message) => $worker->log($message);
        $saved = $this->beforeStart($key, $kind, $label, $log);

        try {
            $booted = $boot();
        } catch (\Throwable $failure) {
            throw $this->startFailure($kind, $label, $failure, $saved, $log);
        }

        if ($this->delaysFailedStartsOnly) {
            $this->forget($key);
        }

        return $booted;
    }

    /**
     * @param \Closure(string): void $log
     */
    public function beforeStart(string $key, string $kind, string $label, \Closure $log): bool
    {
        if ($this->delay <= 0) {
            return true;
        }

        $now = ($this->now)();
        $state = $this->read($key);
        $failures = $state['failures'];

        if ($state['startedAt'] > 0 && $now - $state['startedAt'] >= $this->healthyAfter) {
            $failures = 0;
            $state['unhealthyLogged'] = false;
        }

        $wait = $this->delayForFailures($failures);
        if ($wait > 0) {
            $this->write($key, [
                'failures' => $failures + 1,
                'startedAt' => 0,
                'unhealthyLogged' => $state['unhealthyLogged'],
            ]);
            ($this->sleep)($wait, fn() => $this->forget($key));
            if ($this->read($key)['failures'] === 0) {
                $failures = 0;
                $state['unhealthyLogged'] = false;
            }
        }

        $unhealthyLogged = $state['unhealthyLogged'];
        if ($this->maxFailures > 0 && $failures >= $this->maxFailures && !$unhealthyLogged) {
            $log(sprintf('%s "%s" is unhealthy: %d fast restarts', $kind, $label, $failures));
            $unhealthyLogged = true;
        }

        return $this->write($key, [
            'failures' => $failures + 1,
            'startedAt' => ($this->now)(),
            'unhealthyLogged' => $unhealthyLogged,
        ]);
    }

    public function waitWithoutState(): void
    {
        ($this->sleep)(self::UNSAVED_WAIT, static fn(): null => null);
    }

    public function forget(string $key): void
    {
        $name = $this->stateName($key);
        $this->inStateDirectory(false, static function (string $prefix) use ($name): void {
            @unlink($prefix . $name);
            foreach (glob($prefix . $name . '.*.tmp') ?: [] as $temporary) {
                @unlink($temporary);
            }
        });
    }

    /**
     * @param \Closure(resource): mixed $action
     */
    public function withLockedFile(string $key, \Closure $action): mixed
    {
        $name = hash('sha256', $key) . '.lock';

        return $this->inStateDirectory(true, static function (string $prefix) use ($name, $action): mixed {
            $file = self::openOwnFile($prefix . $name);
            if ($file === null) {
                return null;
            }

            try {
                return flock($file, \LOCK_EX) ? $action($file) : null;
            } finally {
                fclose($file);
            }
        });
    }

    /**
     * @return resource|null
     */
    private static function openOwnFile(string $path): mixed
    {
        clearstatcache(true, $path);
        $entry = @lstat($path);
        if ($entry !== false && !self::isOwnFile($entry)) {
            return null;
        }

        $file = @fopen($path, 'c+');
        if ($file === false) {
            return null;
        }

        clearstatcache(true, $path);
        $named = @lstat($path);
        $opened = fstat($file);
        if ($named !== false && $opened !== false && self::isOwnFile($named)
            && [$named['dev'], $named['ino']] === [$opened['dev'], $opened['ino']]
        ) {
            return $file;
        }

        fclose($file);

        return null;
    }

    /**
     * @param array<int|string, int> $entry
     */
    private static function isOwnFile(array $entry): bool
    {
        return ($entry['mode'] & 0170000) === 0100000 && $entry['nlink'] === 1 && $entry['uid'] === posix_geteuid();
    }

    public static function prepare(string $runtimeDir, ?string $user, ?string $group): ?string
    {
        if ($runtimeDir === '') {
            return null;
        }

        if (posix_geteuid() === 0) {
            return RootStateDirectory::prepare(rtrim($runtimeDir, '/'), $user, $group);
        }

        $directory = self::stateDirectory($runtimeDir);
        if ($directory === null) {
            return sprintf('cannot create the directory "%s/restart"', rtrim($runtimeDir, '/'));
        }

        if ($user !== null && $user !== '') {
            @chown($directory, $user);
        }

        if ($group !== null && $group !== '') {
            @chgrp($directory, $group);
        }

        if (($user !== null && $user !== '') || ($group !== null && $group !== '')) {
            RootStateDirectory::addSearchPermission(dirname($directory));
        }

        clearstatcache(true);

        return is_writable($directory) && is_executable($directory)
            ? null
            : sprintf('this user cannot write to "%s"', $directory);
    }

    public static function reset(string $runtimeDir): void
    {
        self::deleteStateFiles($runtimeDir, '*');
    }

    public static function resetFailures(string $runtimeDir): void
    {
        self::deleteStateFiles($runtimeDir, '*.json*');
    }

    private static function deleteStateFiles(string $runtimeDir, string $pattern): void
    {
        if ($runtimeDir === '') {
            return;
        }

        $delete = static function (string $prefix) use ($pattern): void {
            foreach (glob($prefix . $pattern) ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        };

        if (posix_geteuid() === 0) {
            RootStateDirectory::run(rtrim($runtimeDir, '/'), false, static fn() => $delete(''));

            return;
        }

        $directory = self::stateDirectory($runtimeDir, false);
        if ($directory !== null) {
            $delete($directory . '/');
        }
    }

    public function delayForFailures(int $failures): int
    {
        if ($failures <= 0 || $this->delay <= 0) {
            return 0;
        }

        $delay = $this->delay;
        for ($i = 1; $i < $failures && $delay < $this->maxDelay; $i++) {
            if ($delay > intdiv($this->maxDelay, 2)) {
                return $this->maxDelay;
            }

            $delay *= 2;
        }

        return min($delay, $this->maxDelay);
    }

    /**
     * @param \Closure(string): void $log
     */
    private function startFailure(string $kind, string $label, \Throwable $failure, bool $saved, \Closure $log): WorkerStartException
    {
        $reason = StartReport::describe($failure);
        $log(sprintf(
            '[ERROR] %s "%s" cannot start, the worker tries again later%s. %s',
            $kind,
            $label,
            $saved ? '' : sprintf(' (the restart state cannot be saved, so the wait is fixed at %d seconds)', self::UNSAVED_WAIT),
            $reason,
        ));
        if (!$saved) {
            $this->waitWithoutState();
        }

        return new WorkerStartException($reason);
    }

    /**
     * @param \Closure(): mixed $onReload
     */
    private function interruptibleSleep(int $seconds, \Closure $onReload): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_signal_dispatch')) {
            usleep($seconds * 1_000_000);

            return;
        }

        $signals = [SIGINT, SIGTERM, SIGHUP, SIGTSTP, SIGQUIT, SIGUSR1, SIGUSR2];
        $previous = [];
        foreach ($signals as $signal) {
            $previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, static function (int $signal) use ($onReload): never {
                if ($signal === SIGUSR1 || $signal === SIGUSR2) {
                    $onReload();
                }

                ProcessTerminator::terminate(0);
            }, false);
        }

        try {
            $deadline = microtime(true) + $seconds;

            while (($remaining = $deadline - microtime(true)) > 0) {
                pcntl_signal_dispatch();

                $microseconds = max(1, (int) ($remaining * 1_000_000));
                usleep(min(self::SLEEP_SLICE_MICROSECONDS, $microseconds));
            }
        } finally {
            $this->restoreSignalHandlers($signals, $previous);
        }
    }

    /**
     * @param list<int>                $signals
     * @param array<int, callable|int> $previous
     */
    private function restoreSignalHandlers(array $signals, array $previous): void
    {
        $event = Worker::$globalEvent;
        if ($event instanceof \Workerman\Events\EventInterface) {
            foreach ($signals as $signal) {
                $event->offSignal($signal);
                $event->onSignal($signal, Worker::signalHandler(...));
            }

            return;
        }

        foreach ($previous as $signal => $handler) {
            pcntl_signal($signal, $handler, false);
        }
    }

    /**
     * @return array{failures: int, startedAt: int, unhealthyLogged: bool}
     */
    private function read(string $key): array
    {
        $name = $this->stateName($key);
        $contents = $this->inStateDirectory(true, static fn(string $prefix): string|false => @file_get_contents($prefix . $name));
        $decoded = is_string($contents) ? json_decode($contents, true) : null;
        if (!is_array($decoded)) {
            return ['failures' => 0, 'startedAt' => 0, 'unhealthyLogged' => false];
        }

        return [
            'failures' => max(0, self::intValue($decoded['failures'] ?? 0)),
            'startedAt' => max(0, self::intValue($decoded['startedAt'] ?? 0)),
            'unhealthyLogged' => ($decoded['unhealthyLogged'] ?? false) === true,
        ];
    }

    /**
     * @param array{failures: int, startedAt: int, unhealthyLogged: bool} $state
     */
    private function write(string $key, array $state): bool
    {
        $name = $this->stateName($key);

        return $this->inStateDirectory(true, static function (string $prefix) use ($name, $state): bool {
            $path = $prefix . $name;
            $temporary = $path . '.' . (int) getmypid() . '.tmp';
            if (@file_put_contents($temporary, json_encode($state, \JSON_THROW_ON_ERROR), \LOCK_EX) === false) {
                return false;
            }

            if (!@rename($temporary, $path)) {
                @unlink($temporary);

                return false;
            }

            return true;
        }) === true;
    }

    private function stateName(string $key): string
    {
        return hash('sha256', $key) . '.json';
    }

    /**
     * @param \Closure(string): mixed $action
     */
    private function inStateDirectory(bool $create, \Closure $action): mixed
    {
        if ($this->runtimeDir !== '' && posix_geteuid() === 0) {
            return RootStateDirectory::run(rtrim($this->runtimeDir, '/'), true, static fn() => $action(''));
        }

        $directory = self::stateDirectory($this->runtimeDir, $create);

        return $directory === null ? null : $action($directory . '/');
    }

    private static function stateDirectory(string $runtimeDir, bool $create = true): ?string
    {
        if ($runtimeDir === '') {
            return null;
        }

        $directory = rtrim($runtimeDir, '/') . '/restart';
        if (!is_dir($directory) && !$create) {
            return null;
        }

        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            return null;
        }

        return $directory;
    }

    private static function intValue(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }
}

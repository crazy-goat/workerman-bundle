<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Integration\TelemetryFlusher;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Scheduler\ForeignTaskFile;
use CrazyGoat\WorkermanBundle\Scheduler\IntervalTimers;
use CrazyGoat\WorkermanBundle\Scheduler\SharedTaskLocks;
use CrazyGoat\WorkermanBundle\Scheduler\TaskHandler;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\JitterTrigger;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\PeriodicalTrigger;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\TriggerFactory;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\TriggerInterface;
use CrazyGoat\WorkermanBundle\Util\ProcessTerminator;
use CrazyGoat\WorkermanBundle\Util\ServiceMethod;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Workerman\Worker;

final class SchedulerWorker
{
    private const PROCESS_TITLE = '[Scheduler]';

    private const PID_FILE_ATTEMPTS = 3;

    private const SHARED_LOCK_MARGIN_SECONDS = 0.1;

    private const EARLY_TIMER_SECONDS = 60;

    private const RESTART_STATE_KEY = 'scheduler';

    private readonly Worker $worker;

    /** @var array<string, resource> */
    private array $pidFileHandles = [];

    /** @var array<string, \DateTimeImmutable> */
    private array $nextRunDates = [];

    /** @var array<string, true> */
    private array $immediateTasks = [];

    /** @var array<string, true> */
    private array $sharedTasks = [];

    private ?SharedTaskLocks $sharedLocks = null;

    private ?TelemetryFlusher $telemetry = null;

    private ?IntervalTimers $intervalTimers = null;

    private ?string $runtimeDir = null;

    /** @var array<string, true> */
    private array $heldAtPreviousPath = [];

    /** @var array<string, string> */
    private array $foreignTaskFiles = [];

    /**
     * @param mixed[] $schedulerConfig
     * @param mixed[] $restartConfig
     */
    public function __construct(
        KernelFactory $kernelFactory,
        ?string $user,
        ?string $group,
        array $schedulerConfig,
        array $restartConfig = [],
        string $restartStateDir = '',
    ) {
        $backoff = RestartBackoff::fromConfig($restartStateDir, $restartConfig);
        $this->worker = new MasterWorker();
        $this->worker->name = self::PROCESS_TITLE;
        $this->worker->user = $user ?? '';
        $this->worker->group = $group ?? '';
        $this->worker->count = 1;
        $this->worker->reloadable = true;
        $this->worker->onWorkerStart = function () use ($kernelFactory, $schedulerConfig, $backoff): void {
            WorkerAccount::assertApplied($this->worker);

            $this->installSigchldHandler();

            $worker = $this->worker;
            [$kernel, $handler] = $backoff->guardStart(
                $worker,
                self::RESTART_STATE_KEY,
                'Worker',
                'scheduler',
                function () use ($kernelFactory, $worker): array {
                    $worker->log($worker->name . ' started');
                    $kernel = $kernelFactory->bootKernel();
                    $handler = $kernel->getContainer()->get('workerman.task_handler');
                    assert($handler instanceof TaskHandler);
                    $this->telemetry = TelemetryFlusher::fromContainer($kernel->getContainer());

                    return [$kernel, $handler];
                },
            );

            $this->sharedLocks = new SharedTaskLocks(
                static function () use ($kernel): LockFactory {
                    $lockKernel = clone $kernel;
                    $lockKernel->boot();
                    $factory = $lockKernel->getContainer()->get('workerman.scheduler_lock_factory');
                    assert($factory instanceof LockFactory);

                    return $factory;
                },
                $this->worker::$globalEvent,
                fn(string $message) => $this->worker->log($this->worker->name . ' ' . $message),
            );

            $this->scheduleTasks($schedulerConfig, $handler);
            $this->intervalTimers()->watch($this->worker::$globalEvent, fn() => $this->rearmOvertakenIntervals(new \DateTimeImmutable()));
        };
        $this->worker->onWorkerStop = function (): void {
            $this->intervalTimers()->stopWatching();
            $this->telemetry?->shutdown();
        };
        $this->worker->onWorkerReload = function () use ($backoff): void {
            $backoff->forget(self::RESTART_STATE_KEY);
            self::forgetImmediateRuns($this->runtimeDir());
        };
    }

    /**
     * @internal
     */
    public static function prepareRuntimeDirectory(string $runtimeDir, ?string $user, ?string $group): ?string
    {
        if ($runtimeDir === '' || !\function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return null;
        }

        return RootStateDirectory::prepareForScheduler(rtrim($runtimeDir, '/'), (string) $user, (string) $group);
    }

    /**
     * @internal
     */
    public static function forgetImmediateRuns(string $runtimeDir): void
    {
        if ($runtimeDir === '') {
            return;
        }

        $delete = static function (string $path): void {
            foreach (glob(dirname($path) . '/workerman.task.*.immediate') ?: [] as $file) {
                @unlink($file);
            }
        };
        RootFile::access(rtrim($runtimeDir, '/') . '/workerman.task', $delete);

        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            RootStateDirectory::runForScheduler(rtrim($runtimeDir, '/'), static fn() => $delete('./workerman.task'));
        }
    }

    private function intervalTimers(): IntervalTimers
    {
        return $this->intervalTimers ??= new IntervalTimers();
    }

    private function runtimeDir(): string
    {
        if ($this->runtimeDir === null) {
            $pidDir = dirname(Worker::$pidFile);
            $own = $pidDir . '/' . RootStateDirectory::SCHEDULER;
            clearstatcache(true);
            $this->runtimeDir = !is_writable($pidDir) && !is_link($own) && is_dir($own) && is_writable($own) ? $own : $pidDir;
        }

        return $this->runtimeDir;
    }

    private function runsUnderPreviousPath(ServiceMethod $service, string $taskName): bool
    {
        if ($this->runtimeDir() === dirname(Worker::$pidFile)) {
            return false;
        }

        $path = $this->taskPidPathIn(dirname(Worker::$pidFile), $service);
        clearstatcache(true, $path);
        $handle = !is_link($path) && is_file($path) ? @fopen($path, 'rn') : false;
        if ($handle === false) {
            return false;
        }

        $free = flock($handle, LOCK_SH | LOCK_NB);
        fclose($handle);
        $key = $service->toString();
        if ($free) {
            unset($this->heldAtPreviousPath[$key]);
        } elseif (!isset($this->heldAtPreviousPath[$key])) {
            $this->heldAtPreviousPath[$key] = true;
            $this->worker->log(sprintf('%s [warning] Task "%s" does not start: a process of an earlier start still holds %s', $this->worker->name, $taskName, $path));
        }

        return !$free;
    }

    /**
     * @param mixed[] $schedulerConfig
     */
    private function scheduleTasks(array $schedulerConfig, TaskHandler $handler): void
    {
        foreach ($schedulerConfig as $serviceId => $serviceConfig) {
            assert(is_array($serviceConfig));
            $taskName = empty($serviceConfig['name']) ? $serviceId : $serviceConfig['name'];

            try {
                $this->scheduleTask((string) $serviceId, $serviceConfig, (string) $taskName, $handler);
            } catch (\Throwable $e) {
                $this->worker->log(sprintf('%s Task "%s" skipped. %s: %s', $this->worker->name, $taskName, $e::class, $e->getMessage()));
            }
        }
    }

    /**
     * @param mixed[] $serviceConfig
     */
    private function scheduleTask(string $serviceId, array $serviceConfig, string $taskName, TaskHandler $handler): void
    {
        if (empty($serviceConfig['schedule'])) {
            $this->worker->log(sprintf('%s Task "%s" skipped. Trigger has not been set', $this->worker->name, $taskName));

            return;
        }

        try {
            $trigger = TriggerFactory::create($serviceConfig['schedule'], $serviceConfig['jitter'] ?? 0);
        } catch (\InvalidArgumentException $e) {
            $this->worker->log(sprintf('%s Task "%s" skipped. Trigger "%s" is incorrect: %s', $this->worker->name, $taskName, $serviceConfig['schedule'], $e->getMessage()));

            return;
        }

        $this->worker->log(sprintf('%s Task "%s" scheduled. Trigger: "%s"', $this->worker->name, $taskName, $trigger));
        $method = empty($serviceConfig['method']) ? '__invoke' : $serviceConfig['method'];
        $service = new ServiceMethod($serviceId, $method);
        $this->deleteTaskPidSymlink($service);
        if (($serviceConfig['immediate'] ?? false) === true) {
            $this->immediateTasks[$service->toString()] = true;
        }
        if (($serviceConfig['lock'] ?? null) === 'shared') {
            $this->sharedTasks[$service->toString()] = true;
        }
        $this->scheduleCallback($trigger, $service, $taskName, $handler);
    }

    private function installSigchldHandler(): void
    {
        $this->worker::$globalEvent?->onSignal(SIGCHLD, $this->handleSigchld(...));
    }

    private function handleSigchld(): void
    {
        while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
            $this->sharedLocks?->finished($pid);

            if (pcntl_wifexited($status)) {
                $exitCode = pcntl_wexitstatus($status);
                if ($exitCode !== 0) {
                    $this->worker->log(
                        sprintf('%s [warning] Child process %d exited with code %d', $this->worker->name, $pid, $exitCode),
                    );
                }
            } elseif (pcntl_wifsignaled($status)) {
                $signal = pcntl_wtermsig($status);
                if ($signal === \SIGKILL && self::sigkillIsNormalCompletion()) {
                    continue;
                }
                if ($signal === \SIGALRM && @unlink($this->spansMarker($pid))) {
                    $this->worker->log(
                        sprintf('%s [warning] Child process %d: sending the telemetry data took longer than stop_timeout, so the process was stopped', $this->worker->name, $pid),
                    );

                    continue;
                }
                $this->worker->log(
                    sprintf('%s [warning] Child process %d was killed by signal %d', $this->worker->name, $pid, $signal),
                );
            }
        }
    }

    private function spansMarker(int $pid): string
    {
        return sprintf('%s/workerman.task.spans.%d', $this->runtimeDir(), $pid);
    }

    protected static function sigkillIsNormalCompletion(): bool
    {
        return self::$sigkillNormalCompletion ?? (\extension_loaded('grpc') || !\function_exists('pcntl_exec'));
    }

    private static bool|null $sigkillNormalCompletion = null;

    /**
     * @internal
     */
    public static function setSigkillNormalCompletion(?bool $value): void
    {
        self::$sigkillNormalCompletion = $value;
    }

    private function scheduleCallback(TriggerInterface $trigger, ServiceMethod $service, string $taskName, TaskHandler $handler, ?\DateTimeImmutable $now = null, bool $started = false): void
    {
        static $tickCallbacks = [];

        $currentDate = $now ?? new \DateTimeImmutable();
        $key = $service->toString();

        $jitterTriggers = [];
        $scheduleTrigger = $trigger;
        while ($scheduleTrigger instanceof JitterTrigger) {
            $jitterTriggers[] = $scheduleTrigger;
            $scheduleTrigger = $scheduleTrigger->innerTrigger();
        }

        if ($scheduleTrigger instanceof PeriodicalTrigger) {
            $nextRunDate = $this->nextPeriodicalRunDate($scheduleTrigger, $service, $key, $currentDate);
        } else {
            $first = !isset($this->nextRunDates[$key]);
            if ($first) {
                $recorded = $this->readTime($this->getPlannedRunPath($service));
                $this->nextRunDates[$key] = $recorded === false ? $currentDate : $recorded->setTimezone($currentDate->getTimezone());
            }
            $base = $started || $first ? $this->endOfStartedRun($key, $currentDate) : $currentDate;
            $nextRunDate = $scheduleTrigger->getNextRunDate($base);
        }
        if (!($nextRunDate instanceof \DateTimeImmutable)) {
            return;
        }
        $this->nextRunDates[$key] = $nextRunDate;
        foreach ($jitterTriggers as $jitterTrigger) {
            $nextRunDate = $jitterTrigger->applyJitter($nextRunDate);
        }

        $interval = (float) $nextRunDate->format('U.u') - (float) $currentDate->format('U.u');
        if (!isset($tickCallbacks[$key])) {
            $tickCallbacks[$key] = [
                $this->onTickTimer(...),
                [$trigger, $service, $taskName, $handler],
            ];
        }
        $timerId = $this->worker::$globalEvent?->delay(max(0.001, $interval), $tickCallbacks[$key][0], $tickCallbacks[$key][1]);
        if ($scheduleTrigger instanceof PeriodicalTrigger && $timerId !== null) {
            $this->intervalTimers()->armed($key, $scheduleTrigger, $currentDate, $timerId, [$trigger, $service, $taskName, $handler]);
        }
    }

    private function rearmOvertakenIntervals(\DateTimeImmutable $now): void
    {
        foreach ($this->intervalTimers()->overtaken($this->nextRunDates, $now) as $key => $timer) {
            $this->worker::$globalEvent?->offDelay($timer['id']);
            $this->scheduleCallback(...[...$timer['arguments'], $now]);
            if (isset($this->nextRunDates[$key])) {
                $this->sharedLocks?->rebase($key, (float) $this->nextRunDates[$key]->format('U.u') - self::SHARED_LOCK_MARGIN_SECONDS);
            }
        }
    }

    private function nextPeriodicalRunDate(PeriodicalTrigger $trigger, ServiceMethod $service, string $key, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if ($this->intervalTimers()->isOvertaken($key, $this->nextRunDates[$key] ?? null, $now)) {
            unset($this->nextRunDates[$key]);
        }
        if (!isset($this->nextRunDates[$key]) && isset($this->immediateTasks[$key])) {
            return $this->firstImmediateRunDate($trigger, $service, $now);
        }

        $nextRunDate = $trigger->getNextRunDate($this->nextRunDates[$key] ?? $now);
        while ($nextRunDate instanceof \DateTimeImmutable && $nextRunDate <= $now) {
            $nextRunDate = $trigger->getNextRunDate($nextRunDate);
        }

        return $nextRunDate;
    }

    private function endOfStartedRun(string $key, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $planned = $this->nextRunDates[$key] ?? $now;

        return $planned > $now && $planned->getTimestamp() - $now->getTimestamp() < self::EARLY_TIMER_SECONDS ? $planned : $now;
    }

    private function firstImmediateRunDate(PeriodicalTrigger $trigger, ServiceMethod $service, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $lastRun = $this->readTime($this->getImmediateRunPath($service));
        if ($lastRun === false) {
            return $now;
        }

        $due = $trigger->getNextRunDate(min($lastRun, $now));

        return $due instanceof \DateTimeImmutable && $due > $now ? $due : $now;
    }

    private function readTime(string $path): \DateTimeImmutable|false
    {
        $recorded = is_file($path) && !is_link($path) ? @file_get_contents($path) : false;

        return $recorded === false ? false : \DateTimeImmutable::createFromFormat('U.u', $recorded);
    }

    private function writeTime(string $path, \DateTimeImmutable $time): void
    {
        $temporary = sprintf('%s.%s.tmp', $path, bin2hex(random_bytes(6)));
        if (@file_put_contents($temporary, $time->format('U.u')) === false || !@rename($temporary, $path)) {
            @unlink($temporary);
        }
    }

    private function getPlannedRunPath(ServiceMethod $service): string
    {
        return sprintf('%s/workerman.task.%s.planned', $this->runtimeDir(), hash('xxh64', $service->toString()));
    }

    private function getImmediateRunPath(ServiceMethod $service): string
    {
        return sprintf('%s/workerman.task.%s.immediate', $this->runtimeDir(), hash('xxh64', $service->toString()));
    }

    private function onTickTimer(TriggerInterface $trigger, ServiceMethod $service, string $taskName, TaskHandler $handler): void
    {
        $this->runCallback($trigger, $service, $taskName, $handler);
    }

    private function runCallback(TriggerInterface $trigger, ServiceMethod $service, string $taskName, TaskHandler $handler): void
    {
        $pidFile = $this->getTaskPidPath($service);
        $fp = $this->openPidFile($pidFile, $taskName);
        if ($fp === null) {
            $this->scheduleCallback($trigger, $service, $taskName, $handler);
            return;
        }

        if (!$this->acquireLock($fp)) {
            $this->scheduleCallback($trigger, $service, $taskName, $handler);
            return;
        }

        $this->releaseLock($fp);

        if ($this->runsUnderPreviousPath($service, $taskName)) {
            $this->scheduleCallback($trigger, $service, $taskName, $handler);

            return;
        }

        $key = $service->toString();
        $lock = null;
        $holdUntil = null;
        if (isset($this->sharedTasks[$key])) {
            $holdUntil = $this->holdSharedLockUntil($trigger, $key);
            $lock = $this->acquireSharedLock($service, $taskName);
            if (!$lock instanceof LockInterface) {
                $this->scheduleCallback($trigger, $service, $taskName, $handler);

                return;
            }
        }

        if (isset($this->immediateTasks[$key])) {
            $this->writeTime($this->getImmediateRunPath($service), new \DateTimeImmutable());
        }

        $pid = \pcntl_fork();
        if ($pid === -1) {
            if ($lock instanceof LockInterface) {
                $this->sharedLocks?->release($lock, $taskName);
            }
            $this->handleForkError($trigger, $service, $taskName, $handler);
        } elseif ($pid > 0) {
            if ($lock instanceof LockInterface) {
                $this->sharedLocks?->watch($pid, $lock, $holdUntil, $taskName, $service->toString());
            }
            $this->handleParent($trigger, $service, $taskName, $handler);
        } else {
            $this->handleChild($pidFile, $service, $taskName, $handler);
        }
    }

    private function acquireSharedLock(ServiceMethod $service, string $taskName): ?LockInterface
    {
        assert($this->sharedLocks instanceof SharedTaskLocks);

        try {
            $lock = $this->sharedLocks->acquire('workerman.task.' . hash('xxh64', $service->toString()));
        } catch (\Throwable $e) {
            $this->worker->log(sprintf('%s Task "%s" skipped. Shared lock is not available: %s', $this->worker->name, $taskName, $e->getMessage()));

            return null;
        }

        if (!$lock instanceof LockInterface) {
            $this->worker->log(sprintf('%s Task "%s" skipped. Another scheduler holds its shared lock', $this->worker->name, $taskName));
        }

        return $lock;
    }

    private function holdSharedLockUntil(TriggerInterface $trigger, string $key): ?float
    {
        while ($trigger instanceof JitterTrigger) {
            $trigger = $trigger->innerTrigger();
        }

        $now = new \DateTimeImmutable();
        $planned = $this->intervalTimers()->isOvertaken($key, $this->nextRunDates[$key] ?? null, $now) ? null : $this->nextRunDates[$key] ?? null;
        $next = $trigger instanceof PeriodicalTrigger
            ? $trigger->getNextRunDate($planned ?? $now)
            : $trigger->getNextRunDate($this->endOfStartedRun($key, $now));
        if (!$next instanceof \DateTimeImmutable) {
            return null;
        }

        return (float) $next->format('U.u') - self::SHARED_LOCK_MARGIN_SECONDS;
    }

    /**
     * @return resource|null
     */
    private function openPidFile(string $pidFile, string $taskName): mixed
    {
        if (isset($this->pidFileHandles[$pidFile]) && is_resource($this->pidFileHandles[$pidFile])) {
            return $this->pidFileHandles[$pidFile];
        }

        if ($this->isPidFileSymlink($pidFile)) {
            $this->worker->log(sprintf('%s Task "%s" PID file is a symlink, rejecting: %s', $this->worker->name, $taskName, $pidFile));
            return null;
        }

        if ($this->isBlockedByForeignFile($pidFile, $taskName)) {
            return null;
        }

        $fp = $this->tryOpenPidFile($pidFile, $taskName);
        if ($fp === null) {
            return null;
        }

        if ($this->isPidFileInodeMismatch($fp, $pidFile)) {
            fclose($fp);
            $this->worker->log(sprintf('%s Task "%s" PID file inode mismatch, rejecting: %s', $this->worker->name, $taskName, $pidFile));
            return null;
        }

        $this->pidFileHandles[$pidFile] = $fp;

        return $fp;
    }

    private function isBlockedByForeignFile(string $pidFile, string $taskName): bool
    {
        $problem = ForeignTaskFile::remove($pidFile);
        if ($problem === null) {
            unset($this->foreignTaskFiles[$pidFile]);

            return false;
        }

        if (($this->foreignTaskFiles[$pidFile] ?? null) !== $problem) {
            $this->foreignTaskFiles[$pidFile] = $problem;
            $this->worker->log(sprintf('%s [warning] Task "%s" does not start: %s', $this->worker->name, $taskName, $problem));
        }

        return true;
    }

    /**
     * @return resource|null
     */
    private function tryOpenPidFile(string $pidFile, string $taskName): mixed
    {
        $fp = @fopen($pidFile, 'c');
        if ($fp === false) {
            $this->worker->log(sprintf('%s Task "%s" cannot open PID file: %s', $this->worker->name, $taskName, $pidFile));

            return null;
        }

        return $fp;
    }

    private function isPidFileSymlink(string $pidFile): bool
    {
        clearstatcache(true, $pidFile);

        return is_link($pidFile);
    }

    private function isPidFileInodeMismatch(mixed $fp, string $pidFile): bool
    {
        clearstatcache(true, $pidFile);
        $statFd = @fstat($fp);
        $statPath = @lstat($pidFile);
        if ($statFd === false || $statPath === false) {
            return true;
        }

        if ($statFd['ino'] !== $statPath['ino'] || $statFd['dev'] !== $statPath['dev']) {
            return true;
        }

        return $statFd['uid'] !== posix_getuid();
    }

    private function acquireLock(mixed $fp): bool
    {
        return flock($fp, LOCK_EX | LOCK_NB);
    }

    private function releaseLock(mixed $fp): void
    {
        flock($fp, LOCK_UN);
    }

    private function releaseLockAndClose(mixed $fp): void
    {
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    private function handleForkError(TriggerInterface $trigger, ServiceMethod $service, string $taskName, TaskHandler $handler): void
    {
        $this->worker->log(sprintf('%s Task "%s" call error!', $this->worker->name, $taskName));
        $this->scheduleCallback($trigger, $service, $taskName, $handler);
    }

    private function handleParent(TriggerInterface $trigger, ServiceMethod $service, string $taskName, TaskHandler $handler): void
    {
        $this->worker->log(sprintf('%s Task "%s" called', $this->worker->name, $taskName));
        $planned = $this->nextRunDates[$service->toString()] ?? null;
        if ($planned > new \DateTimeImmutable()) {
            $this->writeTime($this->getPlannedRunPath($service), $planned);
        }
        $this->scheduleCallback($trigger, $service, $taskName, $handler, started: true);
    }

    private function handleChild(string $pidFile, ServiceMethod $service, string $taskName, TaskHandler $handler): void
    {
        $this->telemetry?->discardInherited();

        $fp = $this->openChildPidFile($pidFile);
        if ($fp === null) {
            $this->terminateTaskChild(0);
        }

        $this->worker::$globalEvent?->deleteAllTimer();
        $this->intervalTimers()->stopWatching();
        $title = str_replace(self::PROCESS_TITLE, sprintf('%s %s', self::PROCESS_TITLE, $taskName), strval(cli_get_process_title()));
        cli_set_process_title($title);

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, strval(posix_getpid()));
        fflush($fp);

        $childExitCode = 0;
        register_shutdown_function(function () use (&$childExitCode, $taskName, $service): void {
            $error = error_get_last();
            if ($error !== null && \in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                $childExitCode = 1;
                $this->worker->log(sprintf(
                    '%s Task "%s" failed with a fatal error: %s in %s:%d',
                    $this->worker->name,
                    $taskName,
                    StartReport::hidePasswords($error['message']),
                    $error['file'],
                    $error['line'],
                ));
            }

            $this->deleteTaskPid($service);
            $this->terminateTaskChild($childExitCode);
        });

        try {
            $handler($service, $taskName);
        } catch (\Throwable $e) {
            $this->worker->log(sprintf(
                '%s Task "%s" failed: [%s] %s in %s:%d\nStack trace:\n%s',
                $this->worker->name,
                $taskName,
                $e::class,
                StartReport::hidePasswords($e->getMessage()),
                $e->getFile(),
                $e->getLine(),
                StartReport::hidePasswordsInTrace($e->getTraceAsString()),
            ));
            $childExitCode = 1;
        } finally {
            $this->deleteTaskPid($service);
            $this->releaseLockAndClose($fp);
            $this->terminateTaskChild($childExitCode);
        }
    }

    private function terminateTaskChild(int $childExitCode): never
    {
        $level = ob_get_level();
        while ($level-- > 0) {
            if (!@ob_end_flush()) {
                break;
            }
        }

        if (is_resource(Worker::$outputStream)) {
            @fflush(Worker::$outputStream);
        }
        if (defined('STDOUT') && is_resource(STDOUT)) {
            @fflush(STDOUT);
        }
        if (defined('STDERR') && is_resource(STDERR)) {
            @fflush(STDERR);
        }

        $telemetry = $this->telemetry;
        $this->telemetry = null;
        $telemetry?->shutdown($this->spansMarker(posix_getpid()));

        if (function_exists('pcntl_exec') && DIRECTORY_SEPARATOR === '/') {
            @pcntl_exec(PHP_BINARY, ['-n', '-r', sprintf('exit(%d);', $childExitCode)]);
            $error = error_get_last();
            $this->worker->log(sprintf(
                '%s [warning] Could not exec the task-child hand-off (%s); using SIGKILL',
                $this->worker->name,
                $error['message'] ?? 'unknown error',
            ));
        }

        ProcessTerminator::terminate($childExitCode, hardExit: true);
    }

    /**
     * @return resource|null
     */
    private function openChildPidFile(string $pidFile): mixed
    {
        for ($attempt = 0; $attempt < self::PID_FILE_ATTEMPTS; ++$attempt) {
            if ($this->isPidFileSymlink($pidFile)) {
                return null;
            }

            $fp = @fopen($pidFile, 'c');
            if ($fp === false) {
                return null;
            }

            if (!flock($fp, LOCK_EX | LOCK_NB)) {
                fclose($fp);
                return null;
            }

            if (!$this->isPidFileInodeMismatch($fp, $pidFile)) {
                return $fp;
            }

            fclose($fp);
        }

        return null;
    }

    private function getTaskPidPath(ServiceMethod $service): string
    {
        return $this->taskPidPathIn($this->runtimeDir(), $service);
    }

    private function taskPidPathIn(string $directory, ServiceMethod $service): string
    {
        return sprintf('%s/workerman.task.%s.pid', $directory, hash('xxh64', $service->toString()));
    }

    private function deleteTaskPid(ServiceMethod $service): void
    {
        @unlink($this->getTaskPidPath($service));
    }

    private function deleteTaskPidSymlink(ServiceMethod $service): void
    {
        $pidFile = $this->getTaskPidPath($service);
        clearstatcache(true, $pidFile);
        if (is_link($pidFile)) {
            @unlink($pidFile);
        }
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Scheduler\SharedTaskLocks;
use CrazyGoat\WorkermanBundle\Scheduler\TaskHandler;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\CronExpressionTrigger;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\DateTimeTrigger;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\JitterTrigger;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\PeriodicalTrigger;
use CrazyGoat\WorkermanBundle\Scheduler\Trigger\TriggerInterface;
use CrazyGoat\WorkermanBundle\Util\ServiceMethod;
use CrazyGoat\WorkermanBundle\Util\Wait;
use CrazyGoat\WorkermanBundle\Worker\SchedulerWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Lock\Store\PdoStore;
use Workerman\Events\EventInterface;
use Workerman\Events\Select;
use Workerman\Worker;

final class SchedulerWorkerImmediateAndLockTest extends TestCase
{
    private string $tmpDir;
    private string $savedLogFile;
    private string $savedPidFile;
    private mixed $savedOutputStream;
    private ?EventInterface $savedEventLoop = null;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/workerman_scheduler_lock_test_' . uniqid();
        mkdir($this->tmpDir . '/a', 0700, true);
        mkdir($this->tmpDir . '/b', 0700, true);
        $this->savedLogFile = Worker::$logFile;
        $this->savedPidFile = Worker::$pidFile;
        $this->savedOutputStream = (new \ReflectionProperty(Worker::class, 'outputStream'))->getValue();
        $this->savedEventLoop = Worker::$globalEvent;
        Worker::$logFile = $this->tmpDir . '/workerman.log';
        Worker::$pidFile = $this->tmpDir . '/a/workerman.pid';
        $stream = fopen('php://memory', 'w');
        if ($stream === false) {
            throw new \RuntimeException('Failed to open memory stream');
        }
        Worker::$outputStream = $stream;
    }

    protected function tearDown(): void
    {
        Worker::$logFile = $this->savedLogFile;
        Worker::$pidFile = $this->savedPidFile;
        Worker::$globalEvent = $this->savedEventLoop;
        (new \ReflectionProperty(Worker::class, 'outputStream'))->setValue(null, $this->savedOutputStream);
        chmod($this->tmpDir . '/a', 0700);
        foreach (['/a/workerman.scheduler', '/a', '/b', ''] as $dir) {
            if (!is_dir($this->tmpDir . $dir)) {
                continue;
            }
            array_map(unlink(...), array_filter(glob($this->tmpDir . $dir . '/*') ?: [], is_file(...)));
            rmdir($this->tmpDir . $dir);
        }
    }

    public function testImmediateTaskRunsAtStartAndThenOnTheInterval(): void
    {
        $delays = $this->start('test.immediate.first', ['schedule' => '1 hour', 'immediate' => true]);

        $this->assertCount(1, $delays);
        $this->assertLessThan(1.0, $delays[0]);
    }

    public function testImmediateTaskRunsThroughTheEventLoopAndSchedulesTheNextInterval(): void
    {
        $loop = new Select();
        Worker::$globalEvent = $loop;
        $runs = 0;
        $handler = $this->handler(fn(): int|false => file_put_contents($this->tmpDir . '/runs', 'x', FILE_APPEND));
        $worker = $this->worker();
        $this->invoke($worker, 'scheduleTasks', ['test.immediate.loop' => ['schedule' => '2 seconds', 'immediate' => true]], $handler);
        $started = microtime(true);
        $loop->repeat(0.05, function () use ($loop, &$runs, $started): void {
            clearstatcache();
            $runs = (int) @filesize($this->tmpDir . '/runs');
            if ($runs >= 2 || microtime(true) - $started > 30) {
                $loop->stop();
            }
        });
        $loop->run();
        while (pcntl_waitpid(-1, $status) > 0) {
        }

        $this->assertGreaterThanOrEqual(2, $runs);
        $this->assertGreaterThanOrEqual(1.5, microtime(true) - $started);
        $this->assertGreaterThanOrEqual(2, $runs, 'The loop stops after 30 seconds at the latest');
    }

    public function testSlowSchedulerDoesNotBlockTheRunThatItStarted(): void
    {
        $this->requireLock();
        $service = new ServiceMethod('test.shared.once', '__invoke');
        $factory = new LockFactory(new InMemoryStore());
        $slowLoop = $this->createMock(EventInterface::class);
        $slowLoop->method('repeat')->willReturnCallback(static function (): int {
            usleep(700_000);

            return 1;
        });
        $worker = $this->worker();
        (new \ReflectionProperty($worker, 'sharedTasks'))->setValue($worker, [$service->toString() => true]);
        (new \ReflectionProperty($worker, 'sharedLocks'))->setValue($worker, new SharedTaskLocks(static fn(): LockFactory => $factory, $slowLoop, static fn(): null => null));
        $handler = $this->handler(fn(): int|false => file_put_contents($this->tmpDir . '/runs', 'x', FILE_APPEND));

        $this->invoke($worker, 'runCallback', new PeriodicalTrigger(3600), $service, 'task', $handler);
        pcntl_waitpid(-1, $status);

        $this->assertStringEqualsFile($this->tmpDir . '/runs', 'x');
    }

    public function testWithoutImmediateTheFirstRunIsOneIntervalLater(): void
    {
        $delays = $this->start('test.immediate.off', ['schedule' => '1 hour', 'immediate' => false]);

        $this->assertEqualsWithDelta(3600.0, $delays[0], 2.0);
    }

    public function testImmediateTaskAfterACrashWaitsForTheRestOfTheInterval(): void
    {
        $this->writeLastRun('test.immediate.crash', '-10 minutes');

        $delays = $this->start('test.immediate.crash', ['schedule' => '1 hour', 'immediate' => true]);

        $this->assertGreaterThan(1800.0, $delays[0]);
        $this->assertLessThanOrEqual(3000.0, $delays[0]);
    }

    public function testImmediateTaskRunsAtOnceWhenTheLastRunIsOlderThanTheInterval(): void
    {
        $this->writeLastRun('test.immediate.old', '-2 hours');

        $delays = $this->start('test.immediate.old', ['schedule' => '1 hour', 'immediate' => true]);

        $this->assertLessThan(1.0, $delays[0]);
    }

    public function testForgettingImmediateRunsMakesTheTaskRunAtOnceAgain(): void
    {
        $this->writeLastRun('test.immediate.reload', '-1 minute');

        SchedulerWorker::forgetImmediateRuns(dirname(Worker::$pidFile));
        $delays = $this->start('test.immediate.reload', ['schedule' => '1 hour', 'immediate' => true]);

        $this->assertLessThan(1.0, $delays[0]);
    }

    public function testARealImmediateRunIsRecordedSoThatTheNextSchedulerWaits(): void
    {
        $callbacks = [];
        $loop = $this->createMock(EventInterface::class);
        $loop->method('delay')->willReturnCallback(static function (float $delay, callable $callback, array $args = []) use (&$callbacks): int {
            $callbacks[] = [$callback, $args];

            return count($callbacks);
        });
        Worker::$globalEvent = $loop;
        $config = ['schedule' => '1 hour', 'immediate' => true];
        $this->invoke($this->worker(), 'scheduleTasks', ['test.immediate.record' => $config], $this->handler(static fn(): null => null));
        [$callback, $args] = $callbacks[0];
        $callback(...$args);
        $this->reapChildren();

        $this->assertFileExists($this->lastRunPath('test.immediate.record'));
        $delays = $this->start('test.immediate.record', $config);
        $this->assertGreaterThan(1800.0, $delays[0]);
    }

    public function testReloadForgetsTheImmediateRuns(): void
    {
        $this->writeLastRun('test.immediate.onreload', '-1 minute');
        $worker = $this->worker();
        $inner = (new \ReflectionProperty($worker, 'worker'))->getValue($worker);
        $this->assertInstanceOf(Worker::class, $inner);
        $this->assertNotNull($inner->onWorkerReload);

        ($inner->onWorkerReload)($inner);

        $this->assertFileDoesNotExist($this->lastRunPath('test.immediate.onreload'));
    }

    public function testExitOfTheTaskChildEndsTheSharedRun(): void
    {
        $this->requireLock();
        $factory = new LockFactory(new InMemoryStore());
        $locks = new SharedTaskLocks(static fn(): LockFactory => $factory, null, static fn(): null => null);
        $worker = $this->worker();
        (new \ReflectionProperty($worker, 'sharedLocks'))->setValue($worker, $locks);
        $lock = $locks->acquire('resource');
        $this->assertNotNull($lock);
        $pid = pcntl_fork();
        if ($pid === 0) {
            posix_kill(posix_getpid(), SIGKILL);
        }
        $locks->watch($pid, $lock, microtime(true), 'task');
        $this->assertFalse($factory->createLock('resource')->acquire());

        $released = Wait::until(function () use ($worker, $factory): bool {
            $this->invoke($worker, 'handleSigchld');

            return $factory->createLock('resource')->acquire();
        }, 10);

        $this->assertTrue($released, 'The lock must be released after the task child exits');
    }

    public function testSharedLockIsHeldUntilJustBeforeTheNextPlannedTime(): void
    {
        $planned = new \DateTimeImmutable('+100 seconds');
        $worker = $this->worker();
        (new \ReflectionProperty($worker, 'nextRunDates'))->setValue($worker, ['task' => $planned]);

        $until = (new \ReflectionMethod($worker, 'holdSharedLockUntil'))->invoke($worker, new JitterTrigger(new PeriodicalTrigger(10), 5), 'task');

        $this->assertEqualsWithDelta((float) $planned->format('U.u') + 9.9, $until, 0.01);
        $this->assertNull((new \ReflectionMethod($worker, 'holdSharedLockUntil'))->invoke($worker, new DateTimeTrigger(new \DateTimeImmutable('-1 second')), 'once'));
    }

    /**
     * @return iterable<string, array{string, string, bool, float}>
     */
    public static function cronTimers(): iterable
    {
        yield 'fired a little early' => ['* * * * *', '11:59:59.999000', true, 60.001];
        yield 'fired almost a minute early' => ['* * * * *', '11:59:01.500000', true, 118.5];
        yield 'fired on time' => ['* * * * *', '12:00:00.000000', true, 60.0];
        yield 'fired late skips the missed runs' => ['* * * * *', '12:05:30.000000', true, 30.0];
        yield 'clock set back by an hour repeats the minutes' => ['* * * * *', '11:00:00.000000', true, 60.0];
        yield 'run that did not start is tried again' => ['* * * * *', '11:59:59.999000', false, 0.001];
    }

    #[DataProvider('cronTimers')]
    public function testTheNextCronRunIsCountedFromTheRunThatStarted(string $expression, string $firedAt, bool $started, float $expected): void
    {
        $delays = $this->scheduleAgain(new CronExpressionTrigger($expression), '2026-06-01 11:59:00.000000', '2026-06-01 ' . $firedAt, $started);

        $this->assertCount(2, $delays);
        $this->assertEqualsWithDelta($expected, $delays[1], 0.0001);
    }

    public function testAnEarlyTimerBehavesAsOnTimeAtTheEndOfDaylightSavingTime(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Europe/Warsaw');

        try {
            $delays = $this->scheduleAgain(new CronExpressionTrigger('30 2 * * *'), '2026-10-25 00:00:00.000000+02:00', '2026-10-25 02:29:59.999000+02:00', true);
        } finally {
            date_default_timezone_set($previous);
        }

        $this->assertEqualsWithDelta(3600.001, $delays[1], 0.0001);
    }

    public function testAnEarlyTimerWithJitterGoesToTheNextPeriod(): void
    {
        $trigger = new JitterTrigger(new CronExpressionTrigger('* * * * *'), 5);

        $delays = $this->scheduleAgain($trigger, '2026-06-01 11:59:00.000000', '2026-06-01 11:59:59.999000', true);

        $this->assertGreaterThan(60.0, $delays[1]);
        $this->assertLessThan(65.1, $delays[1]);
    }

    public function testADateRunThatStartedEarlyDoesNotRunAgain(): void
    {
        $trigger = new DateTimeTrigger('2026-06-01T12:00:00+00:00');

        $delays = $this->scheduleAgain($trigger, '2026-06-01 11:59:00.000000+00:00', '2026-06-01 11:59:59.999000+00:00', true);

        $this->assertCount(1, $delays);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function timeZones(): iterable
    {
        yield 'UTC' => ['UTC'];
        yield 'not a whole hour from UTC' => ['Asia/Kathmandu'];
    }

    #[DataProvider('timeZones')]
    public function testARestartAfterAnEarlyStartDoesNotRepeatTheRun(string $timeZone): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set($timeZone);

        try {
            $planned = $this->nextFullMinute();
            $config = ['schedule' => '* * * * *'];
            $service = new ServiceMethod('test.cron', '__invoke');
            $worker = $this->worker();
            (new \ReflectionProperty($worker, 'nextRunDates'))->setValue($worker, [$service->toString() => $planned]);
            $loop = $this->createMock(EventInterface::class);
            Worker::$globalEvent = $loop;
            $this->invoke($worker, 'handleParent', new CronExpressionTrigger('* * * * *'), $service, 'task', $this->handler(static fn(): null => null));

            $delays = $this->start('test.cron', $config);

            $this->assertEqualsWithDelta($planned->getTimestamp() + 60 - microtime(true), $delays[0], 1.0);
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function testAnIntervalTaskWaitsOneIntervalAfterTheClockIsSetBack(): void
    {
        [$delays, $removed] = $this->rearmAfter(new PeriodicalTrigger(60), '-1 hour');

        $this->assertSame([60.0, 60.0], $delays);
        $this->assertSame([1], $removed);
    }

    public function testAnImmediateTaskWaitsOneIntervalAfterTheClockIsSetBack(): void
    {
        $this->writeLastRun('test.cron', 'now');
        [$delays] = $this->rearmAfter(new PeriodicalTrigger(60), '-1 hour', immediate: true);

        $this->assertEqualsWithDelta(60.0, $delays[1], 2.0);
    }

    /**
     * @return iterable<string, array{TriggerInterface, string}>
     */
    public static function timersThatStay(): iterable
    {
        yield 'cron' => [new CronExpressionTrigger('* * * * *'), '-1 hour'];
        yield 'date' => [new DateTimeTrigger('2030-01-01T00:00:00+00:00'), '-1 hour'];
        yield 'interval, clock set forward' => [new PeriodicalTrigger(60), '+1 hour'];
        yield 'interval, clock unchanged' => [new PeriodicalTrigger(60), '+0 seconds'];
        yield 'interval, small correction' => [new PeriodicalTrigger(60), '-4 seconds'];
    }

    #[DataProvider('timersThatStay')]
    public function testAClockCheckKeepsTheTimer(TriggerInterface $trigger, string $jump): void
    {
        [$delays, $removed] = $this->rearmAfter($trigger, $jump);

        $this->assertCount(1, $delays);
        $this->assertSame([], $removed);
    }

    public function testAnIntervalTimerThatFiresAfterTheClockIsSetBackCountsFromNow(): void
    {
        $delays = $this->scheduleAgain(new PeriodicalTrigger(60), '2030-05-01 12:00:00', '2030-05-01 11:00:00', true);

        $this->assertSame([60.0, 60.0], $delays);
    }

    /**
     * @return array{list<float>, list<int>}
     */
    private function rearmAfter(TriggerInterface $trigger, string $jump, bool $immediate = false): array
    {
        $delays = $removed = [];
        $loop = $this->createMock(EventInterface::class);
        $loop->method('delay')->willReturnCallback(static function (float $delay) use (&$delays): int {
            $delays[] = $delay;

            return count($delays);
        });
        $loop->method('offDelay')->willReturnCallback(static function (int $id) use (&$removed): bool {
            $removed[] = $id;

            return true;
        });
        Worker::$globalEvent = $loop;
        $worker = $this->worker();
        $service = new ServiceMethod('test.cron', '__invoke');
        $now = new \DateTimeImmutable('2029-05-01 12:00:30');
        if ($immediate) {
            $now = new \DateTimeImmutable();
            (new \ReflectionProperty($worker, 'immediateTasks'))->setValue($worker, [$service->toString() => true]);
        }

        $this->invoke($worker, 'scheduleCallback', $trigger, $service, 'task', $this->handler(static fn(): null => null), $now);
        $this->invoke($worker, 'rearmOvertakenIntervals', $now->modify($jump));
        $this->invoke($worker, 'rearmOvertakenIntervals', $now->modify($jump));

        return [$delays, $removed];
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function runStates(): iterable
    {
        yield 'after the run' => [false];
        yield 'during the run' => [true];
    }

    #[DataProvider('runStates')]
    public function testTheHoldOfASharedLockEndsOneIntervalAfterTheClockIsSetBack(bool $running): void
    {
        $this->requireLock();
        $delays = $repeats = $removed = [];
        $loop = $this->createMock(EventInterface::class);
        $loop->method('delay')->willReturnCallback(static function (float $delay, callable $callback) use (&$delays): int {
            $delays[] = [$delay, $callback];

            return count($delays);
        });
        $loop->method('repeat')->willReturnCallback(static function (float $every) use (&$repeats): int {
            $repeats[] = $every;

            return count($repeats);
        });
        $loop->method('offDelay')->willReturnCallback(static function (int $id) use (&$removed): bool {
            $removed[] = $id;

            return true;
        });
        Worker::$globalEvent = $loop;
        $service = new ServiceMethod('test.shared', '__invoke');
        $factory = new LockFactory(new InMemoryStore());
        $worker = $this->worker();
        $locks = new SharedTaskLocks(static fn(): LockFactory => $factory, $loop, static fn(): null => null);
        (new \ReflectionProperty($worker, 'sharedTasks'))->setValue($worker, [$service->toString() => true]);
        (new \ReflectionProperty($worker, 'sharedLocks'))->setValue($worker, $locks);

        $beforeTheSetBack = new \DateTimeImmutable('+1 hour');
        $this->invoke($worker, 'scheduleCallback', new PeriodicalTrigger(60), $service, 'task', $this->handler(static fn(): null => null), $beforeTheSetBack);
        $lock = $locks->acquire('workerman.task.test');
        $this->assertNotNull($lock);
        $locks->watch(1, $lock, (float) $beforeTheSetBack->format('U.u') + 60, 'task', $service->toString());
        if (!$running) {
            $locks->finished(1);
        }

        $this->invoke($worker, 'rearmOvertakenIntervals', new \DateTimeImmutable());
        if ($running) {
            $this->assertCount(2, $repeats);
            $locks->finished(1);
        }

        $last = end($delays);
        $this->assertNotFalse($last);
        [$delay, $release] = $last;
        $this->assertEqualsWithDelta(59.9, $delay, 2.0);
        $this->assertFalse($factory->createLock('workerman.task.test')->acquire(), 'The run that is done must not repeat before the next planned time.');
        if (!$running) {
            $this->assertContains(2, $removed);
        }

        $release();

        $this->assertTrue($factory->createLock('workerman.task.test')->acquire());
    }

    private function nextFullMinute(): \DateTimeImmutable
    {
        while (time() % 60 >= 55 || time() % 60 === 0) {
            usleep(100_000);
        }

        return (new \DateTimeImmutable())->setTimestamp((intdiv(time(), 60) + 1) * 60);
    }

    public function testATaskThatFailsInItsChildHidesPasswordsInTheLog(): void
    {
        $locator = new ContainerBuilder();
        $locator->register('test.cron', \stdClass::class)->setFactory([self::class, 'failToConnect'])->setArguments(['redis://app:topsecret@cache:6379'])->setPublic(true);
        $handler = new TaskHandler($locator, new EventDispatcher());
        $ignored = ini_set('zend.exception_ignore_args', '0');

        try {
            $this->invoke($this->worker(), 'runCallback', new PeriodicalTrigger(3600), new ServiceMethod('test.cron', '__invoke'), 'task', $handler);
            pcntl_waitpid(-1, $status);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
        }

        $this->assertStringContainsString('Cannot connect to redis://***@cache:6379', $this->log());
        $this->assertStringContainsString("failToConnect('...')", $this->log());
        $this->assertStringNotContainsString('topsec', $this->log());
    }

    public static function failToConnect(string $dsn): never
    {
        throw new \RuntimeException('Cannot connect to ' . $dsn);
    }

    public function testSharedLockOfAnEarlyCronRunIsHeldUntilTheRunAfterIt(): void
    {
        $planned = $this->nextFullMinute();
        $worker = $this->worker();
        (new \ReflectionProperty($worker, 'nextRunDates'))->setValue($worker, ['task' => $planned]);

        $until = (new \ReflectionMethod($worker, 'holdSharedLockUntil'))->invoke($worker, new CronExpressionTrigger('* * * * *'), 'task');

        $this->assertEqualsWithDelta($planned->getTimestamp() + 59.9, $until, 0.01);
    }

    public function testSharedLockIsRefreshedMoreOftenThanItExpires(): void
    {
        $this->requireLock();
        $factory = new LockFactory(new InMemoryStore());
        $interval = null;
        $loop = $this->createMock(EventInterface::class);
        $loop->expects($this->once())->method('repeat')->willReturnCallback(static function (float $every) use (&$interval): int {
            $interval = $every;

            return 1;
        });
        $locks = new SharedTaskLocks(static fn(): LockFactory => $factory, $loop, static fn(): null => null, 90.0);
        $lock = $locks->acquire('resource');
        $this->assertNotNull($lock);

        $locks->watch(1, $lock, null, 'task');

        $this->assertLessThanOrEqual(45.0, $interval);
    }

    public function testADeniedSharedLockFreesThePidFile(): void
    {
        $this->requireLock();
        $factory = new LockFactory(new InMemoryStore());
        $service = new ServiceMethod('test.shared.denied', '__invoke');
        $other = $factory->createLock('workerman.task.' . hash('xxh64', $service->toString()));
        $this->assertTrue($other->acquire());
        $worker = $this->sharedWorker($service, $factory);

        $this->invoke($worker, 'runCallback', new PeriodicalTrigger(3600), $service, 'task', $this->handler(static fn(): null => null));

        $pidFile = fopen(sprintf('%s/workerman.task.%s.pid', dirname(Worker::$pidFile), hash('xxh64', $service->toString())), 'c');
        $this->assertIsResource($pidFile);
        $this->assertTrue(flock($pidFile, LOCK_EX | LOCK_NB), 'The scheduler must not keep the PID file locked');
        fclose($pidFile);
    }

    public function testAStoreThatFailsKeepsItsFactoryForAWhile(): void
    {
        $this->requireLock();
        $store = $this->createMock(PersistingStoreInterface::class);
        $store->method('save')->willThrowException(new \RuntimeException('down'));

        foreach ([[3600.0, 1], [0.0, 2]] as [$rebuildAfter, $expected]) {
            $built = 0;
            $locks = new SharedTaskLocks(static function () use (&$built, $store): LockFactory {
                ++$built;

                return new LockFactory($store);
            }, null, static fn(): null => null, 60.0, $rebuildAfter);
            foreach ([1, 2] as $attempt) {
                try {
                    $locks->acquire('resource');
                    $this->fail('The store error must reach the caller, attempt ' . $attempt);
                } catch (\Symfony\Component\Lock\Exception\LockAcquiringException) {
                }
            }

            $this->assertSame($expected, $built);
        }
    }

    public function testSchedulersInTwoProcessesShareALockStore(): void
    {
        $this->requireLock();
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is not loaded');
        }
        $dsn = 'sqlite:' . $this->tmpDir . '/locks.sqlite';
        (new PdoStore($dsn))->createTable();
        $service = new ServiceMethod('test.shared.processes', '__invoke');
        $marker = $this->tmpDir . '/marker';
        $handler = $this->handler(static fn(): int|false => file_put_contents($marker, 'x', FILE_APPEND));

        foreach (['a', 'b'] as $host) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                Worker::$pidFile = $this->tmpDir . '/' . $host . '/workerman.pid';
                $worker = $this->sharedWorker($service, new LockFactory(new PdoStore($dsn)));
                $this->invoke($worker, 'runCallback', new PeriodicalTrigger(3600), $service, 'task', $handler);
                $this->reapChildren();
                posix_kill(posix_getpid(), SIGKILL);
            }
            pcntl_waitpid($pid, $status);
        }

        $this->assertTrue(Wait::until(static fn(): bool => is_file($marker), 10));
        $this->assertSame('x', file_get_contents($marker));
    }

    public function testTwoSchedulersWithTheSameSharedLockRunATaskOnlyOneTime(): void
    {
        $this->requireLock();
        $factory = new LockFactory(new InMemoryStore());
        $service = new ServiceMethod('test.shared.once', '__invoke');
        $marker = $this->tmpDir . '/marker';
        $handler = $this->handler(static fn(): int|false => file_put_contents($marker, 'x', FILE_APPEND));

        foreach (['a', 'b'] as $host) {
            Worker::$pidFile = $this->tmpDir . '/' . $host . '/workerman.pid';
            $worker = $this->sharedWorker($service, $factory);
            $this->invoke($worker, 'runCallback', new PeriodicalTrigger(3600), $service, 'task', $handler);
            while (pcntl_waitpid(-1, $status) > 0) {
            }
        }

        $this->assertTrue(Wait::until(static fn(): bool => is_file($marker), 5));
        $this->assertSame('x', file_get_contents($marker));
        $this->assertStringContainsString('Another scheduler holds its shared lock', $this->log());
    }

    public function testUnreachableLockStoreSkipsTheRunAndTheFactoryIsBuiltAgain(): void
    {
        $service = new ServiceMethod('test.shared.down', '__invoke');
        $marker = $this->tmpDir . '/marker';
        $built = 0;
        $worker = $this->worker();
        (new \ReflectionProperty($worker, 'sharedTasks'))->setValue($worker, [$service->toString() => true]);
        (new \ReflectionProperty($worker, 'sharedLocks'))->setValue($worker, new SharedTaskLocks(
            static function () use (&$built): LockFactory {
                ++$built;

                throw new \RuntimeException('store down');
            },
            null,
            static fn(): null => null,
        ));
        $handler = $this->handler(static fn(): int|false => file_put_contents($marker, 'x'));

        $this->invoke($worker, 'runCallback', new PeriodicalTrigger(3600), $service, 'task', $handler);
        $this->invoke($worker, 'runCallback', new PeriodicalTrigger(3600), $service, 'task', $handler);

        $this->assertSame(2, $built);
        $this->assertFileDoesNotExist($marker);
        $this->assertStringContainsString('Shared lock is not available: store down', $this->log());
    }

    public function testLockIsHeldAfterTheRunUntilTheReleaseTimer(): void
    {
        $this->requireLock();
        $factory = new LockFactory(new InMemoryStore());
        $release = null;
        $loop = $this->createMock(EventInterface::class);
        $loop->method('delay')->willReturnCallback(static function (float $delay, callable $callback) use (&$release): int {
            $release = $callback;

            return 1;
        });
        $locks = new SharedTaskLocks(static fn(): LockFactory => $factory, $loop, static fn(): null => null);
        $lock = $locks->acquire('resource');
        $this->assertNotNull($lock);
        $locks->watch(1, $lock, microtime(true) + 3600, 'task');

        $locks->finished(1);

        $this->assertFalse($factory->createLock('resource')->acquire());
        $this->assertNotNull($release);
        $release();
        $this->assertTrue($factory->createLock('resource')->acquire());
    }

    public function testLostLockIsLoggedOnce(): void
    {
        $this->requireLock();
        $store = $this->createMock(PersistingStoreInterface::class);
        $calls = 0;
        $store->method('putOffExpiration')->willReturnCallback(static function () use (&$calls): void {
            if (++$calls > 1) {
                throw new LockConflictedException();
            }
        });
        $factory = new LockFactory($store);
        $messages = [];
        $locks = new SharedTaskLocks(static fn(): LockFactory => $factory, null, static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });
        $lock = $locks->acquire('resource');
        $this->assertNotNull($lock);
        $locks->watch(1, $lock, null, 'task');
        $locks->refresh(1);
        $locks->refresh(1);

        $this->assertCount(1, $messages);
        $this->assertStringContainsString('lost its shared lock', $messages[0]);
    }

    public function testATaskThatStillRunsUnderThePreviousPathIsNotStartedAgain(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('Root can write to every directory.');
        }
        $pidDir = dirname(Worker::$pidFile);
        $name = sprintf('workerman.task.%s.pid', hash('xxh64', 'test.shared.once::__invoke'));
        $previous = fopen($pidDir . '/' . $name, 'c');
        $this->assertIsResource($previous);
        $this->assertTrue(flock($previous, LOCK_EX));
        mkdir($pidDir . '/workerman.scheduler', 0700);
        chmod($pidDir, 0500);
        $service = new ServiceMethod('test.shared.once', '__invoke');
        $handler = $this->handler(fn(): int|false => file_put_contents(
            $this->tmpDir . '/runs',
            is_file($pidDir . '/workerman.scheduler/' . $name) ? 'x' : 'previous path',
            FILE_APPEND,
        ));
        $worker = $this->worker();

        $this->invoke($worker, 'runCallback', new PeriodicalTrigger(3600), $service, 'task', $handler);
        $this->invoke($worker, 'runCallback', new PeriodicalTrigger(3600), $service, 'task', $handler);
        $this->reapChildren();
        $this->assertSame(1, substr_count($this->log(), 'still holds'), 'One line, not one for each tick');
        $this->assertFileDoesNotExist($this->tmpDir . '/runs');

        fclose($previous);
        $this->invoke($worker, 'runCallback', new PeriodicalTrigger(3600), $service, 'task', $handler);
        $this->reapChildren();

        $this->assertStringEqualsFile($this->tmpDir . '/runs', 'x');
        $this->assertStringNotContainsString('cannot open PID file', $this->log());
    }

    private function requireLock(): void
    {
        if (!class_exists(LockFactory::class)) {
            self::markTestSkipped('symfony/lock is not installed');
        }
    }

    private function reapChildren(): void
    {
        while (pcntl_waitpid(-1, $status) > 0) {
        }
    }

    private function lastRunPath(string $serviceId): string
    {
        return sprintf('%s/workerman.task.%s.immediate', dirname(Worker::$pidFile), hash('xxh64', $serviceId . '::__invoke'));
    }

    private function writeLastRun(string $serviceId, string $when): void
    {
        file_put_contents($this->lastRunPath($serviceId), (new \DateTimeImmutable($when))->format('U.u'));
    }

    /**
     * @param array<string, mixed> $config
     * @return list<float>
     */
    private function start(string $serviceId, array $config): array
    {
        $delays = [];
        $loop = $this->createMock(EventInterface::class);
        $loop->method('delay')->willReturnCallback(static function (float $delay) use (&$delays): int {
            $delays[] = $delay;

            return count($delays);
        });
        Worker::$globalEvent = $loop;

        $this->invoke($this->worker(), 'scheduleTasks', [$serviceId => $config], $this->handler(static fn(): null => null));

        return $delays;
    }

    /**
     * @return list<float>
     */
    private function scheduleAgain(TriggerInterface $trigger, string $plannedAt, string $firedAt, bool $started): array
    {
        $delays = [];
        $loop = $this->createMock(EventInterface::class);
        $loop->method('delay')->willReturnCallback(static function (float $delay) use (&$delays): int {
            $delays[] = $delay;

            return count($delays);
        });
        Worker::$globalEvent = $loop;
        $zone = new \DateTimeZone(date_default_timezone_get());
        $worker = $this->worker();
        $service = new ServiceMethod('test.cron', '__invoke');
        $handler = $this->handler(static fn(): null => null);

        $this->invoke($worker, 'scheduleCallback', $trigger, $service, 'task', $handler, (new \DateTimeImmutable($plannedAt))->setTimezone($zone));
        $this->invoke($worker, 'scheduleCallback', $trigger, $service, 'task', $handler, (new \DateTimeImmutable($firedAt))->setTimezone($zone), $started);

        return $delays;
    }

    private function worker(): SchedulerWorker
    {
        $kernel = $this->createMock(KernelInterface::class);

        return new SchedulerWorker(new KernelFactory(static fn(): KernelInterface => $kernel, []), null, null, []);
    }

    private function sharedWorker(ServiceMethod $service, LockFactory $factory): SchedulerWorker
    {
        $worker = $this->worker();
        (new \ReflectionProperty($worker, 'sharedTasks'))->setValue($worker, [$service->toString() => true]);
        (new \ReflectionProperty($worker, 'sharedLocks'))->setValue($worker, new SharedTaskLocks(
            static fn(): LockFactory => $factory,
            null,
            static fn(): null => null,
        ));

        return $worker;
    }

    private function handler(\Closure $task): TaskHandler
    {
        $locator = new ContainerBuilder();
        $service = new class ($task) {
            public function __construct(private readonly \Closure $task)
            {
            }

            public function __invoke(): void
            {
                ($this->task)();
            }
        };
        foreach (['test.immediate.loop', 'test.immediate.record', 'test.shared.once', 'test.shared.down', 'test.shared.denied', 'test.shared.processes'] as $id) {
            $locator->set($id, $service);
        }

        return new TaskHandler($locator, new EventDispatcher());
    }

    private function invoke(SchedulerWorker $worker, string $method, mixed ...$args): void
    {
        (new \ReflectionMethod($worker, $method))->invoke($worker, ...$args);
    }

    private function log(): string
    {
        return (string) file_get_contents($this->tmpDir . '/workerman.log');
    }
}

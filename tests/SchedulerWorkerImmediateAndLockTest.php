<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Scheduler\TaskHandler;
use CrazyGoat\WorkermanBundle\Worker\SchedulerWorker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\KernelInterface;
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
        foreach (['/a', '/b', ''] as $dir) {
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
            if ($runs >= 2 || microtime(true) - $started > 6) {
                $loop->stop();
            }
        });
        $loop->run();
        while (pcntl_waitpid(-1, $status) > 0) {
        }

        $this->assertGreaterThanOrEqual(2, $runs);
        $this->assertGreaterThanOrEqual(1.5, microtime(true) - $started);
        $this->assertLessThan(4.0, microtime(true) - $started);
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

        $this->assertEqualsWithDelta(3000.0, $delays[0], 5.0);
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

    private function writeLastRun(string $serviceId, string $when): void
    {
        file_put_contents(
            sprintf('%s/workerman.task.%s.immediate', dirname(Worker::$pidFile), hash('xxh64', $serviceId . '::__invoke')),
            (new \DateTimeImmutable($when))->format('U.u'),
        );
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

    private function worker(): SchedulerWorker
    {
        $kernel = $this->createMock(KernelInterface::class);

        return new SchedulerWorker(new KernelFactory(static fn(): KernelInterface => $kernel, []), null, null, []);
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
        $locator->set('test.immediate.loop', $service);

        return new TaskHandler($locator, new EventDispatcher());
    }

    private function invoke(SchedulerWorker $worker, string $method, mixed ...$args): void
    {
        (new \ReflectionMethod($worker, $method))->invoke($worker, ...$args);
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1003
 */
#[Group('e2e')]
final class AsyncProcessE2ETest extends TestCase
{
    use CleansUpOnSignal;

    private const CONSOLE = __DIR__ . '/Fixtures/AsyncProcess/console.php';

    private string $directory = '';

    /** @var resource|null */
    private $process;

    /** @var array<string, string> */
    private array $env = [];

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->directory = \dirname(__DIR__) . '/var/async-process-e2e-' . \bin2hex(\random_bytes(4));
        \mkdir($this->directory, 0700, true);
        $this->cleanUpOnSignal();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->restoreSignalHandlers();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function eventLoops(): iterable
    {
        yield 'select' => ['select'];
        yield 'ext-event' => ['event'];
    }

    public function testProcessWithTheAttributeKeepsRunningAfterItsMethodReturns(): void
    {
        $this->start('attribute', 'select');

        $this->waitForEvents('tick', 20);

        $this->assertCount(1, $this->events('start'), $this->logs());
        $this->assertStringStartsWith('[Process] ', $this->events('start')[0]['text']);
        $this->assertStringNotContainsString('finished unexpectedly', $this->workermanLog());
    }

    #[DataProvider('eventLoops')]
    public function testExceptionInATimerIsReportedAndTheProcessStartsAgain(string $eventLoop): void
    {
        $this->start('timerError', $eventLoop);

        $this->waitForEvents('start', 2);

        $this->assertSame(['timerError: from a timer'], $this->errorsOfTheFirstProcess(), $this->logs());
        $this->assertStringContainsString('exit with status 64000', $this->workermanLog());
        $this->assertNotSame($this->events('start')[0]['pid'], $this->events('start')[1]['pid']);
    }

    #[DataProvider('eventLoops')]
    public function testExceptionInAConnectionIsReportedAndTheProcessStartsAgain(string $eventLoop): void
    {
        $this->start('connectionError', $eventLoop);

        $this->waitForEvents('start', 2);

        $this->assertSame(['connectionError: from a connection'], $this->errorsOfTheFirstProcess(), $this->logs());
    }

    public function testListenerThatThrowsDoesNotSkipTheStopOfTheProcess(): void
    {
        $this->start('failingListener', 'select');

        $this->waitForEvents('start', 2);

        $first = $this->events('start')[0]['pid'];
        $stops = \array_filter($this->events('stop'), static fn(array $event): bool => $event['pid'] === $first);
        $this->assertCount(1, $stops, $this->logs());
        $this->assertStringContainsString('from the listener', $this->workermanLog());
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function stopForms(): iterable
    {
        yield 'stop' => [[]];
        yield 'graceful stop' => [['--grace']];
    }

    /**
     * @param list<string> $options
     */
    #[DataProvider('stopForms')]
    public function testStopWhileTheMethodStillRunsEndsTheProcessAfterItReturns(array $options): void
    {
        $this->start('slowStart', 'select', ['stop_timeout' => 20]);
        $this->waitForEvents('start', 1);

        $this->console('stop', ...$options);

        $this->assertTrue($this->waitForExit(10), $this->logs());
        $this->assertCount(1, $this->events('returned'), $this->logs());
        $this->assertCount(1, $this->events('stop'), $this->logs());
        $this->assertCount(1, $this->events('start'), $this->logs());
    }

    /**
     * @param list<string> $options
     */
    #[DataProvider('stopForms')]
    public function testMethodThatBlocksIsKilledAfterTheStopTimeout(array $options): void
    {
        $timeouts = $options === []
            ? ['stop_timeout' => 1, 'graceful_stop_timeout' => 60]
            : ['stop_timeout' => 60, 'graceful_stop_timeout' => 2];
        $this->start('blocks', 'select', $timeouts);
        $this->waitForEvents('start', 1);

        $this->console('stop', ...$options);

        $this->assertTrue($this->waitForExit(15), $this->logs());
        $this->assertCount(1, $this->events('start'), $this->logs());
    }

    public function testRestartAfterAnExceptionInACallbackWaitsForTheRestartDelay(): void
    {
        $this->start('timerError', 'select', ['restart' => ['delay' => 30]]);
        $this->waitForEvents('error', 1);

        \usleep(3_000_000);

        $this->assertCount(1, $this->events('start'), 'The second start waits for the delay. ' . $this->logs());
        $this->console('stop');
        $this->assertTrue($this->waitForExit(5), 'A stop ends the waiting process. ' . $this->logs());
    }

    public function testMethodThatThrowsBeforeItReturnsEndsTheProcess(): void
    {
        $this->start('errorBeforeReturn', 'select');

        $this->waitForEvents('start', 3);

        $this->assertSame('errorBeforeReturn: before return', $this->events('error')[0]['text']);
        $this->assertStringContainsString('finished unexpectedly', $this->workermanLog());
        $this->assertSame([], $this->events('tick'), 'The event loop does not run');
    }

    public function testExceptionInTheStopCallbackOfTheProcessIsReported(): void
    {
        $this->start('stopError', 'select', ['stop_timeout' => 20]);
        $this->waitForEvents('connected', 1);

        $this->console('stop');

        $this->assertTrue($this->waitForExit(10), $this->logs());
        $this->assertSame(['stopError: from the stop callback'], \array_column($this->events('error'), 'text'));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function stops(): iterable
    {
        foreach (self::eventLoops() as $name => [$eventLoop]) {
            yield $name . ' stop' => [$eventLoop, []];
            yield $name . ' graceful stop' => [$eventLoop, ['--grace']];
        }
    }

    /**
     * @param list<string> $options
     */
    #[DataProvider('stops')]
    public function testStopClosesTheConnectionsAndEndsTheProcessOnceAndFast(string $eventLoop, array $options): void
    {
        $this->start('connected', $eventLoop, ['stop_timeout' => 20]);
        $this->waitForEvents('connected', 1);
        $this->waitForEvents('tick', 1);

        $this->console('stop', ...$options);

        $this->assertTrue($this->waitForExit(10), 'Faster than both kill timeouts. ' . $this->logs());
        $this->assertCount(1, $this->events('stop'), $this->logs());
        $this->assertCount(1, $this->events('closed'), $this->logs());
        $this->assertCount(1, $this->events('start'), $this->logs());
        $this->assertSame([], $this->events('error'), $this->logs());
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function reloads(): iterable
    {
        foreach (self::eventLoops() as $name => [$eventLoop]) {
            yield $name . ' reload' => [$eventLoop, []];
            yield $name . ' graceful reload' => [$eventLoop, ['--grace']];
        }
    }

    /**
     * @param list<string> $options
     */
    #[DataProvider('reloads')]
    public function testReloadEndsTheProcessOnceAndStartsANewOne(string $eventLoop, array $options): void
    {
        $this->start('connected', $eventLoop, ['stop_timeout' => 20]);
        $this->waitForEvents('connected', 1);

        $this->console('reload', ...$options);

        $this->waitForEvents('connected', 2);
        $this->assertCount(1, $this->events('stop'), $this->logs());
        $this->assertSame($this->events('start')[0]['pid'], $this->events('stop')[0]['pid']);
        $this->assertStringNotContainsString('SIGKILL', $this->workermanLog());
    }

    /**
     * @param array<string, mixed> $workerman
     */
    private function start(string $scenario, string $eventLoop, array $workerman = []): void
    {
        if ($eventLoop === 'event' && !\extension_loaded('event')) {
            self::markTestSkipped('The PHP extension "event" is not loaded.');
        }

        $this->env = [
            'WMB_ASYNC_DIR' => $this->directory,
            'WMB_ASYNC_SCENARIO' => $scenario,
            'WMB_ASYNC_CONFIG' => \json_encode(['event_loop' => $eventLoop] + $workerman, \JSON_THROW_ON_ERROR),
        ];
        $log = ['file', $this->directory . '/server.out', 'a'];
        $process = \proc_open(
            [PHP_BINARY, self::CONSOLE, 'workerman:server', 'start'],
            [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log],
            $pipes,
            null,
            $this->env + \getenv(),
        );
        $this->assertIsResource($process);
        $this->process = $process;
        $this->assertTrue(Wait::until(fn(): bool => $this->masterPid() > 0, 15), $this->logs());
    }

    private function console(string $action, string ...$options): void
    {
        $output = ['file', $this->directory . '/console.out', 'a'];
        $process = \proc_open(
            [PHP_BINARY, self::CONSOLE, 'workerman:server', $action, ...\array_values($options)],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
            null,
            $this->env + \getenv(),
        );
        $this->assertIsResource($process);
        $finished = Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 45);
        \proc_terminate($process, \SIGKILL);
        \proc_close($process);
        $this->assertTrue($finished, $action . ' did not end. ' . $this->logs());
    }

    private function cleanUp(): void
    {
        if ($this->directory === '' || !\is_dir($this->directory)) {
            return;
        }

        $master = $this->masterPid();
        $process = $this->process;
        if ($process !== null) {
            if ($master > 0 && \proc_get_status($process)['running']) {
                \posix_kill($master, \SIGINT);
            }
            if (!Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 5)) {
                foreach ([$master, ...\array_column($this->events('start'), 'pid')] as $pid) {
                    if ($pid > 0) {
                        \posix_kill($pid, \SIGKILL);
                    }
                }
            }
            \proc_close($process);
            $this->process = null;
        }
        \exec('rm -rf ' . \escapeshellarg($this->directory));
    }

    /**
     * @return list<string>
     */
    private function errorsOfTheFirstProcess(): array
    {
        $first = $this->events('start')[0]['pid'];

        return \array_column(\array_filter($this->events('error'), static fn(array $event): bool => $event['pid'] === $first), 'text');
    }

    private function waitForExit(int $seconds): bool
    {
        $process = $this->process;
        $this->assertIsResource($process);

        return Wait::until(static fn(): bool => !\proc_get_status($process)['running'], $seconds);
    }

    private function masterPid(): int
    {
        return (int) @\file_get_contents($this->directory . '/var/run/workerman.pid');
    }

    /**
     * @return list<array{event: string, text: string, pid: int}>
     */
    private function events(string $name): array
    {
        $events = [];
        foreach (\explode("\n", (string) @\file_get_contents($this->directory . '/journal')) as $line) {
            /** @var array{event: string, text: string, pid: int}|null $event */
            $event = \json_decode($line, true);
            if ($event !== null && $event['event'] === $name) {
                $events[] = $event;
            }
        }

        return $events;
    }

    private function waitForEvents(string $name, int $count): void
    {
        $this->assertTrue(
            Wait::until(fn(): bool => \count($this->events($name)) >= $count, 20),
            \sprintf('Expected %d "%s" events. %s', $count, $name, $this->logs()),
        );
    }

    private function workermanLog(): string
    {
        return (string) @\file_get_contents($this->directory . '/var/log/workerman.log');
    }

    private function logs(): string
    {
        $logs = '';
        foreach (['var/log/workerman.log', 'server.out', 'var/log/stdout.log', 'console.out', 'journal'] as $file) {
            $logs .= \sprintf("\n--- %s\n%s", $file, \substr((string) @\file_get_contents($this->directory . '/' . $file), -3000));
        }

        return $logs;
    }
}

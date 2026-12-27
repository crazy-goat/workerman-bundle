<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\Fixtures\Messenger\FileTransport;
use CrazyGoat\WorkermanBundle\Test\Fixtures\Messenger\TestMessage;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/995
 */
#[Group('e2e')]
final class MessengerConsumerE2ETest extends TestCase
{
    use CleansUpOnSignal;

    private const CONSOLE = __DIR__ . '/Fixtures/Messenger/console.php';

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

        $this->directory = \dirname(__DIR__) . '/var/messenger-e2e-' . \bin2hex(\random_bytes(4));
        foreach (['async', 'other', 'failed'] as $queue) {
            \mkdir($this->directory . '/queue/' . $queue, 0700, true);
        }
        $this->env = [];
        $this->cleanUpOnSignal();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->restoreSignalHandlers();
    }

    public function testConsumerProcessHandlesAMessageLikeMessengerConsume(): void
    {
        $this->send(new TestMessage('first'));
        $this->send(new TestMessage('second'));
        $master = $this->start([['transports' => ['async'], 'processes' => 1]]);

        $this->waitForEvents('listener', 2);

        foreach ($this->events('start') as $event) {
            $this->assertSame($master, $event['parent'], 'A child of the Workerman master handles the message');
        }
        $this->assertSame(
            ['web=0 since_reset=1', 'web=0 since_reset=1'],
            \array_column($this->events('state'), 'text'),
            'CLI runtime mode, and the services are reset between messages',
        );
        $status = '';
        $named = Wait::until(function () use (&$status): bool {
            $status = $this->console('status');

            return \str_contains($status, '[Messenger] async');
        }, 15);
        $this->assertTrue($named, $status);
    }

    public function testFailedMessageIsRetriedAndGoesToTheFailureTransport(): void
    {
        $this->send(new TestMessage('broken', fail: true));
        $this->start([['transports' => ['async']]]);

        $this->assertTrue(
            Wait::until(fn(): bool => $this->messages('failed') === 1, 15),
            'The message must reach the failure transport. ' . $this->logs(),
        );
        $this->assertCount(2, $this->events('start'), 'One attempt and one retry');
    }

    public function testLimitEndsTheProcessAndItStartsAgainWithoutADelay(): void
    {
        foreach (\range(1, 5) as $number) {
            $this->send(new TestMessage((string) $number));
        }
        $this->start([['transports' => ['async'], 'limit' => 1]], ['restart' => ['delay' => 30]]);

        $this->waitForEvents('done', 5);

        $this->assertCount(5, \array_unique(\array_column($this->events('done'), 'pid')), 'One process for each message');
    }

    public function testMemoryLimitEndsTheProcessAndItStartsAgain(): void
    {
        foreach (\range(1, 3) as $number) {
            $this->send(new TestMessage((string) $number));
        }
        $this->start([['transports' => ['async'], 'memory_limit' => '1M']]);

        $this->waitForEvents('done', 3);

        $this->assertCount(3, \array_unique(\array_column($this->events('done'), 'pid')));
    }

    public function testMemoryLimitBelowTheUsageOfTheApplicationDoesNotRestartInAFastLoop(): void
    {
        $this->start([['transports' => ['async'], 'memory_limit' => '1M']]);
        $this->waitForLog('ended at once without a message');

        \usleep(5_000_000);

        $this->assertLessThanOrEqual(4, \substr_count($this->workermanLog(), '[Messenger] async started'));
    }

    public function testTimeLimitEndsTheProcessAndItStartsAgain(): void
    {
        $this->start([['transports' => ['async'], 'time_limit' => 1]], ['restart' => ['delay' => 30]]);

        $this->assertTrue(
            Wait::until(fn(): bool => \substr_count($this->workermanLog(), '[Messenger] async started') >= 3, 15),
            $this->logs(),
        );
        $this->send(new TestMessage('later'));
        $this->waitForEvents('done', 1);
    }

    public function testStopLetsTheCurrentMessageFinish(): void
    {
        $this->send(new TestMessage('slow', 2000));
        $this->send(new TestMessage('next'));
        $this->start([['transports' => ['async']]], ['stop_timeout' => 10]);
        $this->waitForEvents('start', 1);

        $this->console('stop');

        $this->assertTrue($this->waitForExit(), $this->logs());
        $this->assertSame(['slow'], \array_column($this->events('done'), 'text'), $this->logs());
        $this->assertSame(1, $this->messages('async'), 'The second message stays in the transport');
    }

    public function testInterruptOfTheTerminalLetsTheCurrentMessageFinish(): void
    {
        $this->send(new TestMessage('slow', 1500));
        $master = $this->start([['transports' => ['async']]], ['stop_timeout' => 10]);
        $this->waitForEvents('start', 1);

        \posix_kill($this->events('start')[0]['pid'], \SIGINT);
        \posix_kill($master, \SIGINT);

        $this->assertTrue($this->waitForExit(), $this->logs());
        $this->assertCount(1, $this->events('done'), $this->logs());
    }

    public function testASignalThatMessengerDoesNotHandleEndsTheProcessAfterTheCurrentMessage(): void
    {
        $this->send(new TestMessage('slow', 1500));
        $this->send(new TestMessage('next'));
        $this->start([['transports' => ['async']]], ['stop_timeout' => 10]);
        $this->waitForEvents('start', 1);

        \posix_kill($this->events('start')[0]['pid'], \SIGHUP);
        $this->waitForEvents('done', 2);

        $done = $this->events('done');
        $this->assertSame(['slow', 'next'], \array_column($done, 'text'));
        $this->assertNotSame($done[0]['pid'], $done[1]['pid'], 'A new process handles the next message');
    }

    public function testGracefulStopWaitsLongerThanStopTimeout(): void
    {
        $this->send(new TestMessage('slow', 3000));
        $this->start([['transports' => ['async']]], ['stop_timeout' => 1]);
        $this->waitForEvents('start', 1);

        $this->console('stop', '--grace');

        $this->assertTrue($this->waitForExit(), $this->logs());
        $this->assertCount(1, $this->events('done'), $this->logs());
    }

    public function testStopTimeoutKillsALongMessageAndKeepsItUnacknowledged(): void
    {
        $this->send(new TestMessage('too slow', 30_000));
        $this->start([['transports' => ['async']]], ['stop_timeout' => 1]);
        $this->waitForEvents('start', 1);

        $this->console('stop');

        $this->assertTrue($this->waitForExit(), $this->logs());
        $this->assertSame([], $this->events('done'));
        $this->assertCount(1, \glob($this->directory . '/queue/async/*.claimed') ?: [], 'The message is not acknowledged');
    }

    public function testReloadLetsTheCurrentMessageFinishAndStartsANewProcess(): void
    {
        $this->send(new TestMessage('slow', 2000));
        $this->start([['transports' => ['async']]], ['stop_timeout' => 10]);
        $this->waitForEvents('start', 1);

        $this->console('reload');
        $this->waitForEvents('done', 1);
        $this->send(new TestMessage('after'));
        $this->waitForEvents('done', 2);

        $done = $this->events('done');
        $this->assertNotSame($done[0]['pid'], $done[1]['pid']);
    }

    public function testBrokenTransportRestartsWithADelayAndOtherConsumersWork(): void
    {
        $this->send(new TestMessage('fine'), 'other');
        $this->start([['transports' => ['broken']], ['transports' => ['other']]]);
        $this->waitForEvents('done', 1);
        $this->waitForLog('[Messenger] broken failed: [Symfony\Component\Messenger\Exception\TransportException]');

        \usleep(5_000_000);

        $this->assertLessThanOrEqual(3, \substr_count($this->workermanLog(), '[Messenger] broken started'), $this->logs());
    }

    public function testSchedulerTransportRunsTheSchedule(): void
    {
        if (!\class_exists(\Symfony\Component\Scheduler\Schedule::class)) {
            self::markTestSkipped('symfony/scheduler is not installed.');
        }

        $this->start([['transports' => ['scheduler_default']]]);

        $this->waitForEvents('tick', 2);
    }

    public function testDaemonRunsConsumersFromEnvValues(): void
    {
        $this->env = ['WMB_MSG_PROCESSES' => '2', 'WMB_MSG_TRANSPORT' => 'async', 'WMB_MSG_NUMBER' => '1', 'WMB_MSG_SECONDS' => '600', 'WMB_MSG_MEMORY' => '256M'];
        $this->send(new TestMessage('daemon'));
        $this->configure([[
            'transports' => ['%env(WMB_MSG_TRANSPORT)%'],
            'processes' => '%env(int:WMB_MSG_PROCESSES)%',
            'limit' => '%env(int:WMB_MSG_NUMBER)%',
            'time_limit' => '%env(int:WMB_MSG_SECONDS)%',
            'failure_limit' => '%env(int:WMB_MSG_NUMBER)%',
            'sleep' => '%env(int:WMB_MSG_NUMBER)%',
            'memory_limit' => '%env(WMB_MSG_MEMORY)%',
        ]]);

        $output = $this->console('start', '--daemon');

        $this->assertTrue(Wait::until(fn(): bool => \count($this->events('done')) === 1, 15), $output . $this->logs());
        $status = '';
        $named = Wait::until(function () use (&$status): bool {
            $status = $this->console('status');

            return \preg_match_all('/^\d+\s+\S+M\s+none\s+\[Messenger\] async\s/m', $status) === 2;
        }, 15);
        $this->assertTrue($named, $status);
        $this->console('stop');
    }

    public function testUnknownTransportStopsTheBuildAndListsTheKnownOnes(): void
    {
        $this->configure([['transports' => ['nope']]]);

        $output = $this->console('start');

        $this->assertStringContainsString('Unknown transport "nope"', $output);
        $this->assertStringContainsString('async, other, broken, failed', (string) \preg_replace('/\s+/', ' ', $output));
    }

    public function testUnknownTransportFromAnEnvValueStopsTheStart(): void
    {
        $this->env = ['WMB_MSG_TRANSPORT' => 'nope'];
        $this->configure([['transports' => ['%env(WMB_MSG_TRANSPORT)%']]]);

        $output = (string) \preg_replace('/\s+/', ' ', $this->console('start'));

        $this->assertStringContainsString('Unknown transport "nope"', $output);
        $this->assertStringContainsString('Knowntransports:', \str_replace(' ', '', $output));
    }

    public function testBlockWithoutSymfonyMessengerStopsTheStartWithAClearError(): void
    {
        $this->env = ['WMB_MSG_WITHOUT_MESSENGER' => '1'];
        $this->configure([['transports' => ['async']]]);

        $output = \str_replace([' ', "\n"], '', $this->console('start'));

        $this->assertStringContainsString('symfony/messengerisnotinstalled', $output);
    }

    public function testNoBlockWorksWithoutSymfonyMessenger(): void
    {
        $this->env = ['WMB_MSG_WITHOUT_MESSENGER' => '1'];
        $this->configure([]);

        $this->console('start', '--daemon');

        $this->assertTrue(Wait::until(fn(): bool => $this->masterPid() > 0, 10), $this->logs());
        $this->assertStringNotContainsString('[Messenger]', $this->console('status'));
        $this->console('stop');
    }

    /**
     * @param list<array<string, mixed>> $consumers
     * @param array<string, mixed>       $workerman
     */
    private function configure(array $consumers, array $workerman = []): void
    {
        $this->env['WMB_MSG_DIR'] = $this->directory;
        $this->env['WMB_MSG_CONFIG'] = \json_encode(['messenger' => $consumers] + $workerman, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<array<string, mixed>> $consumers
     * @param array<string, mixed>       $workerman
     */
    private function start(array $consumers, array $workerman = []): int
    {
        $this->configure($consumers, $workerman);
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

        return $this->masterPid();
    }

    private function console(string $action, string ...$options): string
    {
        $output = $this->directory . '/console.out';
        \file_put_contents($output, '');
        $process = \proc_open(
            [PHP_BINARY, self::CONSOLE, 'workerman:server', $action, ...\array_values($options)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'a'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            $this->env + \getenv(),
        );
        $this->assertIsResource($process);
        $finished = Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 45);
        \proc_terminate($process, \SIGKILL);
        \proc_close($process);
        $this->assertTrue($finished, $action . ' did not end: ' . \file_get_contents($output));

        return (string) \file_get_contents($output);
    }

    private function cleanUp(): void
    {
        if ($this->directory === '' || !\is_dir($this->directory)) {
            return;
        }

        $master = $this->masterPid();
        if ($master > 0 && \posix_kill($master, \SIGINT)) {
            $process = $this->process;
            Wait::until(static fn(): bool => \is_resource($process) ? !\proc_get_status($process)['running'] : !\posix_kill($master, 0), 5);
        }
        foreach ([$master, ...\array_column($this->events(), 'pid')] as $pid) {
            if ($pid > 0) {
                @\posix_kill($pid, \SIGKILL);
            }
        }
        if ($this->process !== null) {
            \proc_terminate($this->process, \SIGKILL);
            \proc_close($this->process);
            $this->process = null;
        }
        \exec('rm -rf ' . \escapeshellarg($this->directory));
    }

    private function waitForExit(): bool
    {
        $process = $this->process;
        $this->assertIsResource($process);

        return Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 20);
    }

    private function masterPid(): int
    {
        return (int) @\file_get_contents($this->directory . '/var/run/workerman.pid');
    }

    private function send(TestMessage $message, string $queue = 'async'): void
    {
        (new FileTransport($this->directory . '/queue/' . $queue))->send(new Envelope($message));
    }

    private function messages(string $queue): int
    {
        return \count(\glob($this->directory . '/queue/' . $queue . '/*.message*') ?: []);
    }

    /**
     * @return list<array{event: string, text: string, pid: int, parent: int}>
     */
    private function events(?string $name = null): array
    {
        $events = [];
        foreach (\explode("\n", (string) @\file_get_contents($this->directory . '/journal')) as $line) {
            /** @var array{event: string, text: string, pid: int, parent: int}|null $event */
            $event = \json_decode($line, true);
            if ($event !== null && ($name === null || $event['event'] === $name)) {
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

    private function waitForLog(string $text): void
    {
        $this->assertTrue(Wait::until(fn(): bool => \str_contains($this->workermanLog(), $text), 15), $this->logs());
    }

    private function workermanLog(): string
    {
        return (string) @\file_get_contents($this->directory . '/var/log/workerman.log');
    }

    private function logs(): string
    {
        $logs = '';
        foreach (['var/log/workerman.log', 'app.log', 'server.out', 'var/log/stdout.log', 'journal'] as $file) {
            $logs .= \sprintf("\n--- %s\n%s", $file, \substr((string) @\file_get_contents($this->directory . '/' . $file), -3000));
        }

        return $logs;
    }
}

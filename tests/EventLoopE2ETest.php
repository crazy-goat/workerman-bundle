<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Workerman\Events\Event;
use Workerman\Events\Select;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1015
 */
#[Group('e2e')]
final class EventLoopE2ETest extends TestCase
{
    use CleansUpOnSignal;

    private const FRONT_CONTROLLER = [__DIR__ . '/Fixtures/event_loop_app.php'];

    private const CONSOLE = [__DIR__ . '/Fixtures/event_loop_console.php', 'workerman:server'];

    private string $dir = '';

    private int $port = 0;

    private int $exitCode = 0;

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->cleanUpOnSignal();
        $this->dir = \sys_get_temp_dir() . '/wmb1015-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir . '/watched', 0700, true);

        $probe = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($probe);
        $name = (string) \stream_socket_get_name($probe, false);
        $this->port = (int) \substr($name, (int) \strrpos($name, ':') + 1);
        \fclose($probe);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->restoreSignalHandlers();
    }

    private function cleanUp(): void
    {
        if ($this->dir === '' || !\is_dir($this->dir)) {
            return;
        }
        if (\is_file($this->dir . '/workerman.pid')) {
            $this->execute(self::FRONT_CONTROLLER, ['stop'], 'auto');
        }
        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function entryPoints(): iterable
    {
        yield 'public/index.php' => [self::FRONT_CONTROLLER];
        yield 'bin/console' => [self::CONSOLE];
    }

    /**
     * @param list<string> $app
     */
    #[DataProvider('entryPoints')]
    public function testSelectReachesEveryWorkerOfADaemon(array $app): void
    {
        $output = $this->execute($app, ['start', '-d'], 'select');

        self::assertTrue(Wait::until(fn(): bool => $this->request() !== null, 30), 'No response: ' . $output . $this->log());
        self::assertSame(Select::class, $this->request());
        foreach (['task', 'process'] as $type) {
            $file = $this->dir . '/' . $type . '.loop';
            self::assertTrue(Wait::until(static function () use ($file): bool {
                \clearstatcache();

                return \is_file($file) && \filesize($file) > 0;
            }, 30), 'No ' . $type . ': ' . $this->log());
            self::assertSame(Select::class, \file_get_contents($file), $type);
        }

        $status = $this->execute(self::FRONT_CONTROLLER, ['status'], 'select');
        self::assertMatchesRegularExpression('/\[Process\] .+?\s+select\s/', $status);
        foreach (['[Server] main', '[FileMonitor]', '[Scheduler]'] as $worker) {
            self::assertMatchesRegularExpression('/' . \preg_quote($worker, '/') . '\s+select\s/', $status);
        }
    }

    /**
     * @param list<string> $app
     */
    #[DataProvider('entryPoints')]
    public function testEventWithoutTheExtensionDoesNotStartAndKeepsTheRunningServer(array $app): void
    {
        if (\extension_loaded('event')) {
            self::markTestSkipped('This test needs a PHP without ext-event.');
        }

        $message = 'needs the PHP extension "event"';

        self::assertStringContainsString($message, $this->flatten($this->execute($app, ['start', '-d'], 'event')));
        self::assertNotSame(0, $this->exitCode);
        self::assertNull($this->request());
        self::assertFileDoesNotExist($this->dir . '/workerman.pid');

        $output = $this->execute($app, ['start', '-d'], 'auto', false);
        self::assertTrue(Wait::until(fn(): bool => $this->request() !== null, 30), 'No response: ' . $output . $this->log());
        $masterPid = (string) \file_get_contents($this->dir . '/workerman.pid');

        $refused = $this->flatten($this->execute($app, ['restart', '-d'], 'event'));
        self::assertStringContainsString($message, $refused);
        self::assertNotSame(0, $this->exitCode);
        self::assertStringNotContainsString('stopping', $refused);
        if ($app === self::CONSOLE) {
            self::assertStringContainsString('[ERROR] ', $refused);
            self::assertStringContainsString('The running server was not stopped.', $refused);
            self::assertStringNotContainsString('InvalidEventLoopException', $refused);
        }
        self::assertSame($masterPid, \file_get_contents($this->dir . '/workerman.pid'));
        self::assertNotNull($this->request());
    }

    public function testAutoLeavesTheChoiceToWorkerman(): void
    {
        $output = $this->execute(self::FRONT_CONTROLLER, ['start', '-d'], 'auto', false);

        self::assertTrue(Wait::until(fn(): bool => $this->request() !== null, 30), 'No response: ' . $output . $this->log());
        self::assertSame(\extension_loaded('event') ? Event::class : Select::class, $this->request());
    }

    /**
     * @param list<string> $app
     * @param list<string> $arguments
     */
    private function execute(array $app, array $arguments, string $eventLoop, bool $presetEvent = true): string
    {
        $output = $this->dir . '/command.log';
        \file_put_contents($output, '');
        $process = \proc_open(
            [PHP_BINARY, ...$app, ...$arguments],
            [1 => ['file', $output, 'a'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            [
                ...\getenv(),
                'APP_CACHE_DIR' => $this->dir . '/cache',
                'WMB_LOOP' => $eventLoop,
                'WMB_LOOP_DIR' => $this->dir,
                'WMB_LOOP_PORT' => (string) $this->port,
                'WMB_LOOP_PRESET_EVENT' => $presetEvent ? '1' : '0',
            ],
        );
        self::assertIsResource($process);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 40), 'The command did not finish');
        $this->exitCode = \proc_close($process);

        return (string) \file_get_contents($output);
    }

    private function flatten(string $output): string
    {
        return (string) \preg_replace('/\s+/', ' ', $output);
    }

    private function request(): ?string
    {
        $context = \stream_context_create(['http' => ['timeout' => 2]]);
        $body = @\file_get_contents('http://127.0.0.1:' . $this->port . '/loop', false, $context);

        return $body === false ? null : $body;
    }

    private function log(): string
    {
        return (string) @\file_get_contents($this->dir . '/workerman.log');
    }
}

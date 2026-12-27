<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Reboot\FileMonitorWatcher;

use CrazyGoat\WorkermanBundle\Test\CleansUpOnSignal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1011
 */
final class SingleFileSourceTest extends TestCase
{
    use CleansUpOnSignal;

    private string $dir = '';

    private ?Process $process = null;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/wmb1011-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir . '/src', 0700, true);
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
    public static function watcherProvider(): iterable
    {
        yield 'polling' => ['polling'];
        yield 'inotify' => ['inotify'];
    }

    #[DataProvider('watcherProvider')]
    public function testSingleFileEntriesAreWatched(string $type): void
    {
        if ($type === 'inotify' && !\extension_loaded('inotify')) {
            self::markTestSkipped('ext-inotify is not loaded.');
        }

        $this->process = new Process([\PHP_BINARY, \dirname(__DIR__, 2) . '/Fixtures/file_entry_watcher_runner.php', $type, $this->dir]);
        $this->process->setTimeout(180);
        $this->process->run();

        self::assertSame(0, $this->process->getExitCode(), $this->process->getOutput() . $this->process->getErrorOutput());

        $log = (string) \file_get_contents($this->dir . '/workerman.log');
        self::assertStringContainsString('/settings.txt" does not exist', $log, 'A missing entry must log a warning');
        self::assertStringNotContainsString('.env', $log, 'A missing default dotenv file must not log a warning');
    }

    private function cleanUp(): void
    {
        $this->process?->stop(0);
        if (\is_dir($this->dir)) {
            \exec('rm -rf ' . \escapeshellarg($this->dir));
        }
    }
}

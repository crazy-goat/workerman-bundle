<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1012
 */
final class ApcuSharedMemoryTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = \dirname(__DIR__) . '/var/apcu-1012-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            $file->isDir() ? \rmdir($file->getPathname()) : \unlink($file->getPathname());
        }
        \rmdir($this->dir);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function warnings(): iterable
    {
        yield 'start with APCu off' => ['start', 'disabled', 'pool', '1'];
        yield 'restart with APCu off' => ['restart', 'disabled', 'pool', '1'];
        yield 'stop says nothing' => ['stop', 'disabled', 'pool', '0'];
        yield 'APCu on' => ['start', 'enabled', 'pool', '0'];
        yield 'no APCu pool, also an older config cache' => ['start', 'disabled', 'none', '0'];
    }

    #[DataProvider('warnings')]
    public function testTheWarningDependsOnTheCommandThePoolAndTheState(string $command, string $state, string $pool, string $lines): void
    {
        self::assertSame($lines, $this->runFixture([PHP_BINARY], $command, $state, $pool));
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testNoWarningWithoutTheApcuExtension(): void
    {
        self::assertSame('0', $this->runFixture(IsolatedPhp::command(['phar', 'ctype', 'mbstring', 'tokenizer']), 'start', 'real', 'pool'));
    }

    #[RequiresPhpExtension('apcu')]
    public function testTheWarningFollowsApcEnableCli(): void
    {
        self::assertSame('1', $this->runFixture([PHP_BINARY, '-d', 'apc.enable_cli=0'], 'start', 'real', 'pool'));
        \unlink($this->dir . '/var/log/workerman.log');
        self::assertSame('0', $this->runFixture([PHP_BINARY, '-d', 'apc.enable_cli=1'], 'start', 'real', 'pool'));
    }

    #[RequiresPhpExtension('apcu')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAllWorkersSeeTheSameValueAlsoAfterAReload(): void
    {
        $process = \proc_open(
            [PHP_BINARY, '-d', 'apc.enable_cli=1', __DIR__ . '/Fixtures/apcu_two_workers.php', $this->dir],
            [1 => ['file', $this->dir . '/output', 'a'], 2 => ['file', $this->dir . '/output', 'a']],
            $pipes,
        );
        self::assertIsResource($process);

        try {
            $first = $this->waitForLines(2);
            \posix_kill(\proc_get_status($process)['pid'], \SIGUSR1);
            $all = $this->waitForLines(4);
        } finally {
            \proc_terminate($process, \SIGINT);
            \proc_close($process);
        }

        $pids = \array_column($first, 1, 0);
        self::assertNotSame($pids[0], $pids[1]);
        self::assertSame([$pids[0], $pids[0]], \array_column($first, 2), 'worker 1 reads the value of worker 0');
        self::assertSame(\array_fill(0, 4, $pids[0]), \array_column($all, 2), 'a reload keeps the value');
        self::assertCount(4, \array_unique(\array_column($all, 1)), 'the reload made new workers');
    }

    /**
     * @param list<string> $php
     */
    private function runFixture(array $php, string $command, string $state, string $pool): string
    {
        $process = \proc_open(
            [...$php, __DIR__ . '/Fixtures/apcu_warning_runner.php', $this->dir, $command, $state, $pool],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) \stream_get_contents($pipes[1]);
        $error = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        self::assertSame(0, \proc_close($process), $error . $output);

        return $output;
    }

    /**
     * @return list<list<string>>
     */
    private function waitForLines(int $count): array
    {
        $deadline = \microtime(true) + 15;
        do {
            $lines = \is_file($this->dir . '/result') ? \file($this->dir . '/result', \FILE_IGNORE_NEW_LINES) : [];
            if (\is_array($lines) && \count($lines) >= $count) {
                return \array_map(static fn(string $line): array => \explode(' ', $line), $lines);
            }
            \usleep(20_000);
        } while (\microtime(true) < $deadline);

        self::fail('The workers did not report in time: ' . @\file_get_contents($this->dir . '/output'));
    }
}

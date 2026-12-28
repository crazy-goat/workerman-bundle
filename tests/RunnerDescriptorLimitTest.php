<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Worker\DescriptorLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1268
 */
final class RunnerDescriptorLimitTest extends TestCase
{
    private string $projectDir = '';

    protected function setUp(): void
    {
        $this->projectDir = \sys_get_temp_dir() . '/wmb1268-' . \bin2hex(\random_bytes(4));
        \mkdir($this->projectDir, 0700);
    }

    protected function tearDown(): void
    {
        \exec('rm -rf ' . \escapeshellarg($this->projectDir));
    }

    /**
     * @return iterable<string, array{?int, int|string|null, bool, list<string>}>
     */
    public static function limits(): iterable
    {
        yield 'not set' => [null, 256, true, []];
        yield 'fits' => [255, 256, false, []];
        yield 'equal to the file limit' => [256, 256, false, ['ulimit -n']];
        yield 'above the file limit' => [300, 256, false, ['ulimit -n']];
        yield 'unlimited' => [100000, 'unlimited', false, []];
        yield 'below the select ceiling' => [1023, 4096, true, []];
        yield 'at the select ceiling' => [1024, 4096, true, ['"select"']];
        yield 'at the ceiling without select' => [1024, 4096, false, []];
        yield 'select with no file limit' => [2000, 'unlimited', true, ['"select"']];
        yield 'both' => [2000, 1024, true, ['ulimit -n', '"select"']];
    }

    /**
     * @param list<string> $reasons
     */
    #[DataProvider('limits')]
    public function testWarnings(?int $max, int|string|null $openFiles, bool $select, array $reasons): void
    {
        $warnings = DescriptorLimit::warnings([['name' => 'web', 'max_connections' => $max]], $openFiles, $select);

        self::assertCount(\count($reasons), $warnings);
        foreach ($reasons as $index => $reason) {
            self::assertStringStartsWith('[WARN] The server "web": "max_connections" is ' . $max . ', ', $warnings[$index]);
            self::assertStringContainsString($reason, $warnings[$index]);
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function commands(): iterable
    {
        yield 'start' => ['start', true];
        yield 'restart' => ['restart', true];
        yield 'stop' => ['stop', false];
        yield 'reload' => ['reload', false];
        yield 'status' => ['status', false];
    }

    #[DataProvider('commands')]
    public function testOnlyStartAndRestartWriteTheWarning(string $command, bool $warns): void
    {
        $config = ['servers' => [['name' => 'web', 'listen' => 'http://127.0.0.1:8080', 'max_connections' => 256]]];
        $process = \proc_open(
            ['/bin/sh', '-c', 'ulimit -n 256 && exec "$0" "$@"', \PHP_BINARY, __DIR__ . '/Fixtures/event_loop_runner.php', $this->projectDir, $command, \json_encode($config, \JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) \stream_get_contents($pipes[1]);
        $error = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        self::assertSame(0, \proc_close($process), $error . $output);

        self::assertSame(
            $warns ? 1 : 0,
            \substr_count((string) @\file_get_contents($this->projectDir . '/var/log/workerman.log'), 'can open only 256 files'),
            $error . $output,
        );
    }
}

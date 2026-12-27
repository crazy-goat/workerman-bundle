<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1005
 */
final class RunnerLogFileMaxSizeTest extends TestCase
{
    private string $projectDir = '';

    protected function setUp(): void
    {
        $this->projectDir = \sys_get_temp_dir() . '/wmb1005-runner-' . \bin2hex(\random_bytes(4));
        \mkdir($this->projectDir, 0700);
    }

    protected function tearDown(): void
    {
        \exec('rm -rf ' . \escapeshellarg($this->projectDir));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, string}>
     */
    public static function runs(): iterable
    {
        $error = 'The "log_file_max_size" option must be an integer of at least 0 bytes or null, got ';
        yield 'no option keeps the 10 MB of Workerman' => ['start', [], '', '10485760 cut'];
        yield 'no option keeps the value of the application' => ['start', [], '0', '0 kept'];
        yield 'null from the environment keeps it too' => ['restart', ['log_file_max_size' => null], '0', '0 kept'];
        yield 'zero never cuts' => ['start', ['log_file_max_size' => 0], '', '0 kept'];
        yield 'a bigger limit' => ['start', ['log_file_max_size' => 20_971_520], '', '20971520 kept'];
        yield 'a smaller limit' => ['start', ['log_file_max_size' => 1024], '', '1024 cut'];
        yield 'stop writes to the log too' => ['stop', ['log_file_max_size' => 0], '', '0 kept'];
        yield 'a negative value stops the start' => ['start', ['log_file_max_size' => -1], '', $error . '-1.'];
        yield 'a string stops the restart' => ['restart', ['log_file_max_size' => '0'], '', $error . "'0'."];
        yield 'a wrong value does not block stop and cuts nothing' => ['stop', ['log_file_max_size' => -1], '', '0 kept'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('runs')]
    public function testLogFileMaxSizeAfterTheStart(string $command, array $config, string $preset, string $expected): void
    {
        $process = \proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/log_size_runner.php', $this->projectDir, $command, \json_encode((object) $config, JSON_THROW_ON_ERROR), $preset],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) \stream_get_contents($pipes[1]);
        $error = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        self::assertSame(0, \proc_close($process), $error . $output);
        self::assertSame($expected, $output);
    }
}

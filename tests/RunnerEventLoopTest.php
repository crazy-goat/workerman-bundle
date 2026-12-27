<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Workerman\Events\Event;
use Workerman\Events\Select;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1015
 */
final class RunnerEventLoopTest extends TestCase
{
    private string $projectDir = '';

    protected function setUp(): void
    {
        $this->projectDir = \sys_get_temp_dir() . '/wmb1015-runner-' . \bin2hex(\random_bytes(4));
        \mkdir($this->projectDir, 0700);
    }

    protected function tearDown(): void
    {
        \exec('rm -rf ' . \escapeshellarg($this->projectDir));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function runs(): iterable
    {
        $own = Event::class;
        yield 'auto keeps the class of the application' => ['start', ['event_loop' => 'auto'], $own];
        yield 'a cache without the key keeps it too' => ['start', [], $own];
        yield 'null from the environment keeps it too' => ['restart', ['event_loop' => null], $own];
        yield 'select replaces it' => ['start', ['event_loop' => 'select'], Select::class];
        yield 'stop does not check the value' => ['stop', ['event_loop' => 'nonsense'], $own];
        yield 'a wrong value stops the start' => ['start', ['event_loop' => 'Select'], 'Invalid "workerman.event_loop" value \'Select\'. Allowed values: "auto", "select", "event".'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('runs')]
    public function testEventLoopClassAfterTheStart(string $command, array $config, string $expected): void
    {
        $process = \proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/event_loop_runner.php', $this->projectDir, $command, \json_encode((object) $config, JSON_THROW_ON_ERROR)],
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

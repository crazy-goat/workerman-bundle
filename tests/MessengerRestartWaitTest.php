<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\TestCase;

final class MessengerRestartWaitTest extends TestCase
{
    public function testAConsumerThatCannotBootWaitsWhenItsRestartStateCannotBeSaved(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $started = \microtime(true);
        $process = \proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/messenger_unsaved_state.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = \stream_get_contents($pipes[1]) . \stream_get_contents($pipes[2]);
        \proc_close($process);

        self::assertStringContainsString('boot failed for redis://***@cache:6379', $output);
        self::assertStringNotContainsString('topsecret', $output);
        self::assertGreaterThanOrEqual(5.0, \microtime(true) - $started);
    }
}

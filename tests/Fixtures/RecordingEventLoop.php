<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use Workerman\Events\EventInterface;

final class RecordingEventLoop implements EventInterface
{
    /** @var list<string> */
    public array $reads = [];

    /** @var array<int, callable> */
    public array $callbacks = [];

    public function onReadable($stream, callable $func): void
    {
        $this->reads[] = 'on';
        $this->callbacks[(int) $stream] = $func;
    }

    public function offReadable($stream): bool
    {
        $this->reads[] = 'off';
        unset($this->callbacks[(int) $stream]);

        return true;
    }

    public function onWritable($stream, callable $func): void
    {
    }

    public function offWritable($stream): bool
    {
        return true;
    }

    /**
     * @param array<mixed> $args
     */
    public function delay(float $delay, callable $func, array $args = []): int
    {
        return 0;
    }

    public function offDelay(int $timerId): bool
    {
        return true;
    }

    /**
     * @param array<mixed> $args
     */
    public function repeat(float $interval, callable $func, array $args = []): int
    {
        return 0;
    }

    public function offRepeat(int $timerId): bool
    {
        return true;
    }

    public function onSignal(int $signal, callable $func): void
    {
    }

    public function offSignal(int $signal): bool
    {
        return true;
    }

    public function deleteAllTimer(): void
    {
    }

    public function run(): void
    {
    }

    public function stop(): void
    {
    }

    public function getTimerCount(): int
    {
        return 0;
    }

    public function setErrorHandler(callable $errorHandler): void
    {
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Attribute\AsTask;
use Workerman\Worker;

#[AsTask(name: 'event-loop-task', schedule: '1 second')]
final readonly class EventLoopTask
{
    public function __construct(private string $dir)
    {
    }

    public function __invoke(): void
    {
        file_put_contents($this->dir . '/task.loop', !Worker::$globalEvent instanceof \Workerman\Events\EventInterface ? 'none' : Worker::$globalEvent::class);
    }
}

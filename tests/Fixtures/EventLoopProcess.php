<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Attribute\AsProcess;
use Workerman\Worker;

#[AsProcess(name: 'event-loop-process', processes: 1)]
final readonly class EventLoopProcess
{
    public function __construct(private string $dir)
    {
    }

    public function __invoke(): void
    {
        file_put_contents($this->dir . '/process.loop', !Worker::$globalEvent instanceof \Workerman\Events\EventInterface ? 'none' : Worker::$globalEvent::class);

        do {
            sleep(1);
            clearstatcache();
        } while (is_dir($this->dir));
    }
}

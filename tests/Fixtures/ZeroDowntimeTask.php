<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Attribute\AsTask;

#[AsTask(name: 'zero-downtime-task', schedule: '1 second')]
final readonly class ZeroDowntimeTask
{
    public function __construct(private string $dir, private string $release)
    {
    }

    public function __invoke(): void
    {
        \file_put_contents($this->dir . '/task.log', $this->release . ' ' . \microtime(true) . "\n", \FILE_APPEND);
    }
}

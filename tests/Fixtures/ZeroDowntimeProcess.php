<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Attribute\AsProcess;

#[AsProcess(name: 'zero-downtime-process')]
final readonly class ZeroDowntimeProcess
{
    public function __construct(private string $dir, private string $release)
    {
    }

    public function __invoke(): void
    {
        for (;;) {
            \file_put_contents($this->dir . '/process.log', $this->release . ' ' . \microtime(true) . "\n", \FILE_APPEND);
            \usleep(100_000);
        }
    }
}

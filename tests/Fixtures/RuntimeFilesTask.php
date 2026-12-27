<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

final readonly class RuntimeFilesTask
{
    public function __construct(private string $filesDir)
    {
    }

    public function __invoke(): void
    {
        file_put_contents($this->filesDir . '/task.ran', 'ran');
    }
}

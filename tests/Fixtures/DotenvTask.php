<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Attribute\AsTask;

#[AsTask(name: 'dotenv-task', schedule: '1 second')]
final readonly class DotenvTask
{
    public function __construct(private string $dir, private string $value)
    {
    }

    public function __invoke(): void
    {
        file_put_contents($this->dir . '/task.value', $this->value);
    }
}

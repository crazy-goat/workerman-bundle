<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Attribute\AsProcess;

#[AsProcess(name: 'dotenv-process', processes: 1)]
final readonly class DotenvProcess
{
    public function __construct(private string $dir, private string $value)
    {
    }

    public function __invoke(): void
    {
        file_put_contents($this->dir . '/process.value', $this->value);

        do {
            sleep(1);
            clearstatcache();
        } while (is_dir($this->dir));
    }
}

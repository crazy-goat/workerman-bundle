<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Attribute\AsProcess;
use CrazyGoat\WorkermanBundle\Attribute\AsTask;

#[AsProcess(name: 'watched', method: 'run')]
#[AsTask(name: 'tick', schedule: '1 second', method: 'tick')]
final readonly class StartFailureBackground
{
    public function __construct(private string $runtimeDir)
    {
    }

    public function run(): void
    {
        file_put_contents($this->runtimeDir . '/runs', 'x', \FILE_APPEND);
        if (is_file($this->runtimeDir . '/crash')) {
            return;
        }

        while (!is_file($this->runtimeDir . '/end')) {
            sleep(1);
        }
    }

    public function tick(): void
    {
        file_put_contents($this->runtimeDir . '/ticks', 'x', \FILE_APPEND);
    }
}

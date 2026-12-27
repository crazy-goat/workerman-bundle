<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

final readonly class RuntimeFilesBusyProcess
{
    public function __construct(private string $filesDir)
    {
    }

    public function __invoke(): void
    {
        file_put_contents($this->filesDir . '/busy.pid', (string) getmypid());
        do {
            sleep(60);
        } while (is_dir($this->filesDir));
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\App;

use CrazyGoat\WorkermanBundle\Attribute\AsTask;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsTask(name: 'Slow test task', schedule: '1 second')]
final readonly class SlowTestTask
{
    public function __construct(
        #[Autowire(value: '%kernel.project_dir%/var/slow_task.log')]
        private string $statusFile,
    ) {
    }

    public function __invoke(): void
    {
        $start = microtime(true);
        usleep(2_000_000);
        file_put_contents(
            $this->statusFile,
            sprintf("%.6F %.6F\n", $start, microtime(true)),
            FILE_APPEND | LOCK_EX,
        );
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use Symfony\Component\HttpKernel\Event\TerminateEvent;

final readonly class WorkerTimeRecorder
{
    public function __construct(private string $dir)
    {
    }

    public function onStarted(): void
    {
        file_put_contents($this->dir . '/started', getmypid() . "\n", FILE_APPEND);
    }

    public function onTerminate(TerminateEvent $event): void
    {
        if ($event->getRequest()->getPathInfo() === '/terminate') {
            sleep(30);
        }
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Event\WorkerStartedEvent;
use CrazyGoat\WorkermanBundle\Event\WorkerStoppingEvent;

final readonly class WorkerLifecycleRecorder
{
    public function __construct(private string $dir)
    {
    }

    public function onStarted(WorkerStartedEvent $event): void
    {
        $this->record('started', $event->getServerName(), $event->getWorkerId());
    }

    public function onStopping(WorkerStoppingEvent $event): void
    {
        $this->record('stopping', $event->getServerName(), $event->getWorkerId());
    }

    private function record(string $event, string $serverName, int $workerId): void
    {
        file_put_contents($this->dir . '/events', sprintf("%s %s %d %d\n", $event, $serverName, $workerId, getmypid()), FILE_APPEND);

        if (is_file($this->dir . '/fail-listeners')) {
            throw new \RuntimeException('listener failed on ' . $event);
        }
    }
}

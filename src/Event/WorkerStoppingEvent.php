<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

final class WorkerStoppingEvent extends Event
{
    public function __construct(private readonly string $serverName, private readonly int $workerId)
    {
    }

    public function getServerName(): string
    {
        return $this->serverName;
    }

    public function getWorkerId(): int
    {
        return $this->workerId;
    }
}

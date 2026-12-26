<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Status;

/**
 * @internal
 */
enum StatusState: string
{
    case Running = 'running';
    case NotRunning = 'not_running';
    case Error = 'error';

    public function exitCode(): int
    {
        return match ($this) {
            self::Running => 0,
            self::NotRunning => 3,
            self::Error => 1,
        };
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

final class WorkerProcess
{
    public static function isChildOf(int $pid, int $masterPid): bool
    {
        if ($pid <= 0) {
            return false;
        }

        $parent = [];
        \exec(\sprintf('ps -o ppid= -p %d', $pid), $parent);

        return (int) \trim($parent[0] ?? '') === $masterPid;
    }
}

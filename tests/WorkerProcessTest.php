<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\TestCase;

final class WorkerProcessTest extends TestCase
{
    public function testOnlyAChildOfTheMasterCountsAsItsWorker(): void
    {
        $process = \proc_open([PHP_BINARY, '-r', 'sleep(30);'], [], $pipes);
        self::assertIsResource($process);
        $child = \proc_get_status($process)['pid'];

        try {
            self::assertTrue(WorkerProcess::isChildOf($child, (int) \getmypid()));
            self::assertFalse(WorkerProcess::isChildOf($child, $child));
            self::assertFalse(WorkerProcess::isChildOf((int) \getmypid(), $child));
        } finally {
            \proc_terminate($process, 9);
            \proc_close($process);
        }

        self::assertFalse(WorkerProcess::isChildOf($child, (int) \getmypid()));
    }
}

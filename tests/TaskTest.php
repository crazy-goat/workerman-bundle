<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TaskTest extends KernelTestCase
{
    private const FRESH_TIMESTAMP_TIMEOUT_SECONDS = 10;

    public function testTaskIsRunning(): void
    {
        $path = dirname(__DIR__) . '/var/task_status.log';

        $found = Wait::until(
            static fn(): bool => ($content = @file_get_contents($path)) !== false
                && (int) $content > time() - 4,
            self::FRESH_TIMESTAMP_TIMEOUT_SECONDS,
        );

        $this->assertTrue($found, 'No fresh task status timestamp appeared within 10 seconds');
    }

    public function testSlowTaskRunsDoNotOverlap(): void
    {
        $path = dirname(__DIR__) . '/var/slow_task.log';
        @unlink($path);

        $enough = Wait::until(
            static fn(): bool => is_file($path)
                && count(file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) >= 2,
            20,
        );
        $this->assertTrue($enough, 'The slow task must finish at least two runs');

        $runs = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            [$start, $end] = array_map(floatval(...), explode(' ', $line));
            $runs[] = [$start, $end];
        }

        for ($i = 1, $count = count($runs); $i < $count; ++$i) {
            $this->assertGreaterThanOrEqual(
                $runs[$i - 1][1],
                $runs[$i][0],
                'Two slow task runs overlapped despite the task lock',
            );
        }
    }
}

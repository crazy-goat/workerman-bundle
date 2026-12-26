<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1230
 */
#[RequiresPhpExtension('posix')]
final class SchedulerWorkerTaskLockTest extends TestCase
{
    private const CONTENDERS = 6;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/wmb1230-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        @\rmdir($this->dir . '/running');
        @\unlink($this->dir . '/task.pid');
        @\rmdir($this->dir);
    }

    public function testARunThatDeletesItsPidFileDoesNotLetTwoOthersRunTogether(): void
    {
        $processes = [];
        for ($i = 0; $i < self::CONTENDERS; ++$i) {
            $process = \proc_open(
                [\PHP_BINARY, __DIR__ . '/Fixtures/task_lock_contender.php', $this->dir, '1.5'],
                [1 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            $processes[] = [$process, $pipes[1]];
        }

        $runs = 0;
        $overlaps = 0;
        foreach ($processes as [$process, $output]) {
            $result = \json_decode((string) \stream_get_contents($output), true);
            \fclose($output);
            self::assertSame(0, \proc_close($process));
            self::assertIsArray($result);
            $runs += (int) $result[0];
            $overlaps += (int) $result[1];
        }

        self::assertGreaterThan(0, $runs);
        self::assertSame(0, $overlaps, \sprintf('%d of %d runs overlapped', $overlaps, $runs));
    }
}

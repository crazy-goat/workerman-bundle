<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Worker\SchedulerWorker;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SchedulerRootDirectoryTest extends TestCase
{
    private string $dir = '';

    private string $run = '';

    protected function setUp(): void
    {
        if (!\function_exists('posix_geteuid') || posix_geteuid() !== 0 || posix_getpwnam('nobody') === false) {
            self::markTestSkipped('Needs root and the user "nobody".');
        }

        $this->dir = sys_get_temp_dir() . '/scheduler-root-' . bin2hex(random_bytes(4));
        $this->run = $this->dir . '/run';
        mkdir($this->dir, 0755);
        chmod($this->dir, 0755);
        mkdir($this->run, 0700);
        chmod($this->run, 0700);
        mkdir($this->dir . '/victim', 0755);
        file_put_contents($this->dir . '/victim/workerman.task.0123.immediate', 'ORIGINAL');
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '') {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    public function testRootPreparesADirectoryForTheWorkerUser(): void
    {
        self::assertNull(SchedulerWorker::prepareRuntimeDirectory($this->run, 'nobody', null));

        clearstatcache();
        self::assertSame($this->uid(), fileowner($this->run . '/workerman.scheduler'));
        self::assertSame(0700, fileperms($this->run . '/workerman.scheduler') & 07777);
        self::assertSame(0711, fileperms($this->run) & 07777);
        self::assertNull(SchedulerWorker::prepareRuntimeDirectory($this->run, 'nobody', null));
    }

    #[TestWith(['owned by the user', 'nobody'])]
    #[TestWith(['sticky', 'nobody'])]
    #[TestWith(['only root', ''])]
    #[TestWith(['only root', 'root'])]
    public function testRootKeepsTheCurrentPaths(string $layout, string $user): void
    {
        if ($layout === 'owned by the user') {
            chown($this->run, 'nobody');
        }
        if ($layout === 'sticky') {
            chmod($this->run, 01777);
        }

        self::assertNull(SchedulerWorker::prepareRuntimeDirectory($this->run, $user, null));

        self::assertSame([], glob($this->run . '/*'));
    }

    public function testRootDoesNotFollowALinkAtTheDirectory(): void
    {
        symlink($this->dir . '/victim', $this->run . '/workerman.scheduler');

        self::assertStringContainsString('is not a directory', (string) SchedulerWorker::prepareRuntimeDirectory($this->run, 'nobody', null));
        SchedulerWorker::forgetImmediateRuns($this->run);

        clearstatcache();
        self::assertSame(0, fileowner($this->dir . '/victim'));
        self::assertFileExists($this->dir . '/victim/workerman.task.0123.immediate');
    }

    public function testRootForgetsTheImmediateRunsWithoutFollowingALink(): void
    {
        SchedulerWorker::prepareRuntimeDirectory($this->run, 'nobody', null);
        $marker = $this->run . '/workerman.scheduler/workerman.task.4567.immediate';
        symlink($this->dir . '/victim/workerman.task.0123.immediate', $marker);
        lchown($marker, 'nobody');

        SchedulerWorker::forgetImmediateRuns($this->run);

        clearstatcache();
        self::assertFalse(is_link($marker));
        self::assertStringEqualsFile($this->dir . '/victim/workerman.task.0123.immediate', 'ORIGINAL');
    }

    private function uid(): int
    {
        $account = posix_getpwnam('nobody');
        self::assertNotFalse($account);

        return $account['uid'];
    }
}

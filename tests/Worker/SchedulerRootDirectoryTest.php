<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Worker\RootFile;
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

    #[TestWith(['nobody', 0755])]
    #[TestWith(['root', 0777])]
    #[TestWith(['nobody', 0777])]
    public function testRootClosesAnExistingDirectoryToOtherUsers(string $owner, int $mode): void
    {
        $own = $this->run . '/workerman.scheduler';
        mkdir($own . '/planted', 0755, true);
        symlink($this->dir . '/victim/workerman.task.0123.immediate', $own . '/workerman.task.4567.pid');
        posix_mkfifo($own . '/.workerman.task.89ab.pid', 0666);
        chmod($own, $mode);
        chown($own, $owner);

        self::assertNull(SchedulerWorker::prepareRuntimeDirectory($this->run, 'nobody', null));

        clearstatcache();
        self::assertSame(0700, fileperms($own) & 07777);
        self::assertSame($this->uid(), fileowner($own));
        self::assertSame($mode === 0777 ? 2 : 5, \count(scandir($own) ?: []));
        self::assertStringEqualsFile($this->dir . '/victim/workerman.task.0123.immediate', 'ORIGINAL');
    }

    public function testRootLeavesTheDirectoryOfAnotherUser(): void
    {
        $own = $this->run . '/workerman.scheduler';
        mkdir($own, 0700);
        chown($own, 'daemon');

        self::assertStringContainsString('belongs to another user', (string) SchedulerWorker::prepareRuntimeDirectory($this->run, 'nobody', null));

        clearstatcache();
        self::assertSame(posix_getpwnam('daemon')['uid'] ?? null, fileowner($own));
    }

    public function testRootWarnsWhenTheUserCannotWriteAndAnotherUserCanChangeTheDirectory(): void
    {
        chown($this->run, 'daemon');

        self::assertStringContainsString('cannot write', (string) SchedulerWorker::prepareRuntimeDirectory($this->run, 'nobody', null));
        self::assertSame([], glob($this->run . '/*'));
    }

    public function testRootDeletesNoImmediateRunBehindALinkOfAnotherUser(): void
    {
        $tree = $this->dir . '/user';
        mkdir($tree, 0755);
        symlink($this->dir . '/victim', $tree . '/run');
        lchown($tree . '/run', 'nobody');
        chown($tree, 'nobody');
        RootFile::configure('nobody', null);

        SchedulerWorker::forgetImmediateRuns($tree . '/run');

        RootFile::configure(null, null);
        self::assertFileExists($this->dir . '/victim/workerman.task.0123.immediate');
    }

    private function uid(): int
    {
        $account = posix_getpwnam('nobody');
        self::assertNotFalse($account);

        return $account['uid'];
    }
}

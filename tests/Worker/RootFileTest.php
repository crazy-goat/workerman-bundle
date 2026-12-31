<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use CrazyGoat\WorkermanBundle\Worker\RootFile;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Workerman\Worker;

final class RootFileTest extends TestCase
{
    private const PROPERTIES = ['logFile', 'pidFile', 'stdoutFile', 'statisticsFile', 'masterPid', 'daemonize', 'outputStream', 'pidMap', 'globalStatistics'];

    private string $dir;

    /** @var array<string, mixed> */
    private array $saved = [];

    private string $errorLog = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/root-file-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/victim', 0700, true);
        chmod($this->dir, 0755);
        foreach (self::PROPERTIES as $name) {
            $this->saved[$name] = (new \ReflectionProperty(Worker::class, $name))->getValue();
        }
        $this->errorLog = (string) ini_set('error_log', $this->dir . '/php-errors');
        $this->set('daemonize', true);
    }

    protected function tearDown(): void
    {
        RootFile::configure(null, null);
        ini_set('error_log', $this->errorLog);
        foreach ($this->saved as $name => $value) {
            $this->set($name, $value);
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    #[TestWith(['nobody'])]
    #[TestWith([null])]
    public function testRootDoesNotFollowASymlinkThatTheDirectoryOwnerMade(?string $workerUser): void
    {
        $run = $this->directoryOf('nobody', 'run');
        foreach (['pid', 'pid.fingerprint', 'log', 'out', 'status'] as $name) {
            $this->victim($name);
            symlink($this->dir . '/victim/' . $name, $run . '/' . $name);
            lchown($run . '/' . $name, 'nobody');
        }
        RootFile::configure($workerUser, null);

        $this->writeAll($run);

        foreach (['pid', 'pid.fingerprint', 'log', 'out', 'status'] as $name) {
            $this->assertSame('ORIGINAL', file_get_contents($this->dir . '/victim/' . $name), $name);
        }
        $this->assertSame((string) getmypid(), file_get_contents($run . '/pid'));
        $this->assertStringContainsString('a message', (string) file_get_contents($run . '/log'));
        $this->assertStringContainsString('GLOBAL STATUS', (string) file_get_contents($run . '/status'));
        clearstatcache();
        $this->assertSame($this->uid('nobody'), fileowner($run . '/log'));
        $this->assertSame(0, posix_geteuid());
        $this->assertSame(0, posix_getegid());
    }

    #[TestWith(['nobody'])]
    #[TestWith(['daemon'])]
    public function testRootDoesNotWriteThroughASymlinkedDirectory(string $linkOwner): void
    {
        $var = $this->directoryOf($linkOwner, 'var');
        mkdir($this->dir . '/victim/log', 0700);
        symlink($this->dir . '/victim/log', $var . '/log');
        lchown($var . '/log', $linkOwner);
        RootFile::configure('nobody', null);
        $this->set('logFile', $var . '/log/workerman.log');

        MasterWorker::log('a message');

        $this->assertFileDoesNotExist($this->dir . '/victim/log/workerman.log');
    }

    public function testRootMakesAMissingDirectoryWithTheRightsOfTheOwnerOfItsParent(): void
    {
        $run = $this->directoryOf('nobody', 'run');
        symlink($this->dir . '/victim', $run . '/link');
        lchown($run . '/link', 'nobody');

        $this->assertFalse(RootFile::createDirectory($run . '/link/made/deep'));
        $this->assertSame(['.', '..'], scandir($this->dir . '/victim'));

        $this->assertTrue(RootFile::createDirectory($run . '/made/deep'));
        clearstatcache();
        $this->assertSame($this->uid('nobody'), fileowner($run . '/made'));
        $this->assertSame($this->uid('nobody'), fileowner($run . '/made/deep'));
        $this->assertSame(0700, fileperms($run . '/made/deep') & 0777);

        chmod($this->dir . '/victim', 01777);
        $this->assertTrue(RootFile::createDirectory($this->dir . '/victim/sticky/deep'));
        clearstatcache();
        $this->assertSame(0, fileowner($this->dir . '/victim/sticky'));
        $this->assertSame(0, fileowner($this->dir . '/victim/sticky/deep'));

        $this->assertTrue(RootFile::createDirectory($this->dir . '/own/deep'));
        $this->assertSame(0, fileowner($this->dir . '/own/deep'));
        $this->assertSame(0, posix_geteuid());
    }

    public function testRootReplacesAHardLinkWithACopy(): void
    {
        $run = $this->directoryOf('nobody', 'run');
        $victim = $this->victim('log');
        chmod($victim, 0644);
        chmod($this->dir . '/victim', 0755);
        link($victim, $run . '/log');
        $this->set('logFile', $run . '/log');
        RootFile::configure('nobody', null);

        MasterWorker::log('a message');

        $this->assertSame('ORIGINAL', file_get_contents($victim));
        $this->assertStringContainsString('a message', (string) file_get_contents($run . '/log'));
    }

    public function testRootDoesNotWaitForAPipe(): void
    {
        $run = $this->directoryOf('nobody', 'run');
        foreach (['pid', 'log'] as $name) {
            posix_mkfifo($run . '/' . $name, 0666);
            chown($run . '/' . $name, 'nobody');
        }
        posix_mkfifo($run . '/pipe', 0666);
        symlink($run . '/pipe', $run . '/status');
        RootFile::configure('nobody', null);

        $this->writeAll($run);

        $this->assertSame((string) getmypid(), file_get_contents($run . '/pid'));
        $this->assertStringContainsString('a message', (string) file_get_contents($run . '/log'));
    }

    public function testRootKeepsTheContentOfFilesFromAnEarlierRootStart(): void
    {
        $run = $this->directoryOf('nobody', 'run');
        foreach (['pid', 'log', 'status'] as $name) {
            file_put_contents($run . '/' . $name, "earlier\n");
            chmod($run . '/' . $name, 0644);
        }
        RootFile::configure('nobody', null);

        $this->writeAll($run);

        $log = (string) file_get_contents($run . '/log');
        $this->assertStringContainsString('earlier', $log);
        $this->assertStringContainsString('a message', $log);
        $this->assertSame((string) getmypid(), file_get_contents($run . '/pid'));
        clearstatcache();
        $this->assertSame($this->uid('nobody'), fileowner($run . '/log'));
    }

    public function testRootGivesItsOwnDirectoryInATreeOfTheWorkerUserToThatUser(): void
    {
        $var = $this->directoryOf('nobody', 'var');
        mkdir($var . '/log', 0700);
        file_put_contents($var . '/log/log', "earlier\n");
        $this->set('logFile', $var . '/log/log');
        RootFile::configure('nobody', null);

        MasterWorker::log('a message');

        clearstatcache();
        $this->assertSame($this->uid('nobody'), fileowner($var . '/log'));
        $this->assertStringContainsString('a message', (string) file_get_contents($var . '/log/log'));
    }

    public function testRootKeepsItsOwnDirectoryInATreeThatTheWorkerUserCannotChange(): void
    {
        $var = $this->directoryOf('daemon', 'var');
        mkdir($var . '/log', 0755);
        $this->set('logFile', $var . '/log/log');
        RootFile::configure('nobody', null);

        MasterWorker::log('a message');

        clearstatcache();
        $this->assertSame(0, fileowner($var . '/log'));
        $this->assertSame(0, fileowner($var . '/log/log'));
    }

    public function testRootFollowsItsOwnSymlinkInADirectoryThatOnlyRootChanges(): void
    {
        $run = $this->directoryOf('root', 'run');
        $target = $this->victim('target');
        symlink($target, $run . '/log');
        $this->set('logFile', $run . '/log');
        RootFile::configure('nobody', null);

        MasterWorker::log('a message');

        $this->assertStringContainsString('a message', (string) file_get_contents($target));
    }

    #[TestWith([01777, 'root'])]
    #[TestWith([0775, 'daemon'])]
    public function testRootWritesToADirectoryThatAGroupOrEverybodyCanChange(int $mode, string $group): void
    {
        $run = $this->directoryOf('root', 'run');
        chgrp($run, $group);
        chmod($run, $mode);
        $this->set('logFile', $run . '/log');
        RootFile::configure(null, null);

        MasterWorker::log('a message');

        $this->assertStringContainsString('a message', (string) file_get_contents($run . '/log'));
        clearstatcache();
        $this->assertSame($this->uid('nobody'), fileowner($run . '/log'));
    }

    public function testRootSendsErrorsOfADaemonToAStdoutFileThatAnotherUserCanChange(): void
    {
        $run = $this->directoryOf('nobody', 'run');
        $this->set('stdoutFile', $run . '/out');
        RootFile::configure('nobody', null);

        $pid = pcntl_fork();
        if ($pid === 0) {
            ini_set('error_log', '');
            MasterWorker::resetStd();
            error_log('an error of the daemon');
            $worker = new MasterWorker();
            $worker->user = 'nobody';
            $worker->setUserAndGroup();
            error_log('an error of a worker');
            posix_kill(posix_getpid(), \SIGKILL);
        }
        pcntl_waitpid($pid, $status);

        $this->assertStringContainsString('an error of the daemon', (string) file_get_contents($run . '/out'));
        $this->assertStringContainsString('an error of a worker', (string) file_get_contents($run . '/out'));
        clearstatcache();
        $this->assertSame($this->uid('nobody'), fileowner($run . '/out'));
    }

    private function writeAll(string $run): void
    {
        $this->set('logFile', $run . '/log');
        $this->set('pidFile', $run . '/pid');
        $this->set('statisticsFile', $run . '/status');
        $this->set('pidMap', []);
        $this->set('globalStatistics', ['start_timestamp' => time()]);
        $this->set('masterPid', getmypid());

        MasterWorker::log('a message');
        (new \ReflectionMethod(MasterWorker::class, 'saveMasterPid'))->invoke(null);
        (new \ReflectionMethod(MasterWorker::class, 'writeStatisticsToStatusFile'))->invoke(null);

        $pid = pcntl_fork();
        if ($pid === 0) {
            $this->set('stdoutFile', $run . '/out');
            MasterWorker::resetStd();
            posix_kill(posix_getpid(), \SIGKILL);
        }
        pcntl_waitpid($pid, $status);
    }

    private function directoryOf(string $owner, string $name): string
    {
        if (!\function_exists('posix_geteuid') || posix_geteuid() !== 0 || posix_getpwnam('nobody') === false) {
            self::markTestSkipped('Needs root and the user "nobody".');
        }

        $directory = $this->dir . '/' . $name;
        mkdir($directory, 0755);
        chmod($directory, 0755);
        chown($directory, $owner);

        return $directory;
    }

    private function victim(string $name): string
    {
        $path = $this->dir . '/victim/' . $name;
        file_put_contents($path, 'ORIGINAL');
        chmod($path, 0600);

        return $path;
    }

    private function uid(string $user): int
    {
        $account = posix_getpwnam($user);
        $this->assertNotFalse($account);

        return $account['uid'];
    }

    private function set(string $name, mixed $value): void
    {
        (new \ReflectionProperty(Worker::class, $name))->setValue(null, $value);
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Handover;

use CrazyGoat\WorkermanBundle\Exception\ZeroDowntimeRestartException;
use CrazyGoat\WorkermanBundle\Handover\HandoverState;
use CrazyGoat\WorkermanBundle\Handover\Predecessor;
use CrazyGoat\WorkermanBundle\Handover\ZeroDowntimeRestart;
use CrazyGoat\WorkermanBundle\ProcessInspector;
use CrazyGoat\WorkermanBundle\Worker\RootFile;
use PHPUnit\Framework\TestCase;

final class HandoverFilesTest extends TestCase
{
    private string $dir = '';

    private string $errorLog = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/handover-files-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/victim', 0700, true);
        chmod($this->dir, 0755);
        $this->errorLog = (string) ini_set('error_log', $this->dir . '/php-errors');
    }

    protected function tearDown(): void
    {
        RootFile::configure(null, null);
        ini_set('error_log', $this->errorLog);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTheNewServerCannotNameAForeignProcessAsItsMaster(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('"--zero-downtime" works on Linux only.');
        }

        $restart = $this->restart($this->dir . '/server.pid');
        $foreign = $this->state((int) getmypid());

        $this->expectException(ZeroDowntimeRestartException::class);
        $this->expectExceptionMessage('not its master');
        (new \ReflectionMethod($restart, 'read'))->invoke($restart, 'master ' . $foreign->toJson() . "\n");
    }

    public function testRootDoesNotWriteTheStateThroughASymlinkedDirectory(): void
    {
        $var = $this->directoryOfNobody('var');
        $this->link($this->dir . '/victim', $var . '/run');
        RootFile::configure('nobody', null);

        $this->state(1)->writeTo($var . '/run/server.pid');

        $this->assertSame([], glob($this->dir . '/victim/*'));
    }

    public function testRootDoesNotTrustAGroupThatCanWriteToThePidDirectory(): void
    {
        if (posix_geteuid() !== 0) {
            self::markTestSkipped('Needs root.');
        }

        mkdir($this->dir . '/run/pid', 0755, true);
        foreach (['/run', '/run/pid'] as $directory) {
            chown($this->dir . $directory, 0);
            chgrp($this->dir . $directory, 0);
            chmod($this->dir . $directory, 0755);
        }
        $pidFile = $this->dir . '/run/pid/server.pid';
        $this->assertFalse(HandoverState::otherUsersCanChange($pidFile));

        foreach (['/run', '/run/pid'] as $directory) {
            chmod($this->dir . $directory, 0775);
            $this->assertTrue(HandoverState::otherUsersCanChange($pidFile), $directory);
            chmod($this->dir . $directory, 0755);
        }
    }

    public function testRootDoesNotDeleteThroughASymlinkedDirectoryWhenTheMasterEnds(): void
    {
        $var = $this->directoryOfNobody('var');
        $this->link($this->dir . '/victim', $var . '/run');
        $code = <<<'PHP'
            require $argv[1];
            [, , $dir, $pidFile] = $argv;
            file_put_contents($dir . '/victim/server.pid', (string) getmypid());
            file_put_contents($dir . '/victim/server.pid.handover', 'ORIGINAL');
            CrazyGoat\WorkermanBundle\Worker\RootFile::configure('nobody', null);
            foreach (['pidFile' => $pidFile, 'logFile' => '/dev/null', 'masterPid' => getmypid()] as $name => $value) {
                (new ReflectionProperty(Workerman\Worker::class, $name))->setValue(null, $value);
            }
            (new ReflectionMethod(CrazyGoat\WorkermanBundle\Worker\MasterWorker::class, 'exitAndClearAll'))->invoke(null);
            PHP;
        $command = [\PHP_BINARY, '-r', $code, '--', \dirname(__DIR__, 2) . '/vendor/autoload.php', $this->dir, $var . '/run/server.pid'];

        exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertFileExists($this->dir . '/victim/server.pid');
        $this->assertFileExists($this->dir . '/victim/server.pid.handover');
    }

    private function restart(string $pidFile): ZeroDowntimeRestart
    {
        return new ZeroDowntimeRestart(new ProcessInspector(), $pidFile, new Predecessor($this->state((int) getmypid())), 5);
    }

    private function state(int $pid): HandoverState
    {
        return new HandoverState($pid, 0, posix_getpgrp(), 1, 1, null, []);
    }

    private function directoryOfNobody(string $name): string
    {
        if (!\function_exists('posix_geteuid') || posix_geteuid() !== 0 || posix_getpwnam('nobody') === false) {
            self::markTestSkipped('Needs root and the user "nobody".');
        }

        $directory = $this->dir . '/' . $name;
        mkdir($directory, 0755);
        chmod($directory, 0755);
        chown($directory, 'nobody');

        return $directory;
    }

    private function link(string $target, string $link): void
    {
        symlink($target, $link);
        lchown($link, 'nobody');
    }
}

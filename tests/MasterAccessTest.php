<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\MasterAccess;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1317
 */
final class MasterAccessTest extends TestCase
{
    private const MASTER = 'WorkerMan: master process  start_file=/app/index.php';

    private string $dir = '';

    protected function setUp(): void
    {
        if (!\extension_loaded('posix') || \posix_geteuid() === 0) {
            self::markTestSkipped('posix and a user other than root are required.');
        }

        $this->dir = \sys_get_temp_dir() . '/wmb1317-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
        \file_put_contents($this->dir . '/server.pid', '1');
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '') {
            \chmod($this->dir, 0700);
            \exec('rm -rf ' . \escapeshellarg($this->dir));
        }
    }

    public function testAProcessThatCannotBeSignaledGivesAPermissionMessage(): void
    {
        $denial = MasterAccess::denial($this->dir . '/server.pid', false, static fn(): string => self::MASTER);

        self::assertStringContainsString('Permission denied to signal the master process 1.', (string) $denial);
    }

    public function testAnUnknownTitleDoesNotBlockAStart(): void
    {
        self::assertNull(MasterAccess::denial($this->dir . '/server.pid', true, static fn(): ?string => null));
    }

    public function testAnUnknownTitleNamesAProcessOfAnotherUserAndNoMaster(): void
    {
        $denial = (string) MasterAccess::denial($this->dir . '/server.pid', false, static fn(): ?string => null);

        self::assertStringContainsString('the process 1 from the pid file belongs to another user', $denial);
        self::assertStringNotContainsString('master', $denial);
    }

    public function testAnotherProgramWithTheOldPidIsNotAServer(): void
    {
        self::assertNull(MasterAccess::denial($this->dir . '/server.pid', false, static fn(): string => '/sbin/init'));
    }

    public function testAHiddenPidFileGivesAPermissionMessage(): void
    {
        \chmod($this->dir, 0000);

        self::assertStringContainsString('Permission denied for the pid file', (string) MasterAccess::denial($this->dir . '/server.pid'));
    }

    public function testOwnProcessesAndMissingPidFilesAreNotDenied(): void
    {
        \file_put_contents($this->dir . '/own.pid', (string) \getmypid());

        self::assertNull(MasterAccess::denial($this->dir . '/own.pid'));
        self::assertNull(MasterAccess::denial($this->dir . '/missing/server.pid'));
        self::assertNull(MasterAccess::denial(''));
    }
}

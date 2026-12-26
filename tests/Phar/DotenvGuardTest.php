<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Phar;

use CrazyGoat\WorkermanBundle\Phar\DotenvGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DotenvGuardTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        if (!\function_exists('posix_geteuid') || posix_geteuid() === 0) {
            self::markTestSkipped('These tests require a user that is not root.');
        }

        $this->dir = sys_get_temp_dir() . '/wmb1327-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        file_put_contents($this->dir . '/.env', "A=1\n");
        chmod($this->dir . '/.env', 0600);
    }

    protected function tearDown(): void
    {
        if ($this->dir === '' || !is_dir($this->dir)) {
            return;
        }

        chmod($this->dir, 0700);
        foreach (array_diff((array) scandir($this->dir), ['.', '..']) as $name) {
            unlink($this->dir . '/' . $name);
        }
        rmdir($this->dir);
    }

    public function testUserReadsOwnFile(): void
    {
        self::assertNull((new DotenvGuard(posix_geteuid()))->refusal($this->dir));
    }

    public function testUserRefusesFileOfAnotherUser(): void
    {
        $refusal = (new DotenvGuard(posix_geteuid() + 1))->refusal($this->dir);

        self::assertStringContainsString('Refused to read "' . $this->dir . '/.env"', (string) $refusal);
    }

    #[DataProvider('unsafeModes')]
    public function testUserRefusesFileThatOtherUsersCanChange(int $directoryMode, int $fileMode): void
    {
        chmod($this->dir, $directoryMode);
        chmod($this->dir . '/.env', $fileMode);

        self::assertNotNull((new DotenvGuard(posix_geteuid()))->refusal($this->dir));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function unsafeModes(): iterable
    {
        yield 'world-writable directory' => [0777, 0600];
        yield 'world-writable file' => [0700, 0666];
    }

    public function testUserRefusesDirectoryThatLetsAppEnvLeaveTheRuntimeDir(): void
    {
        mkdir($this->dir . '/.env.', 0700);

        $refusal = (new DotenvGuard(posix_geteuid()))->refusal($this->dir);
        rmdir($this->dir . '/.env.');

        self::assertStringContainsString('is a directory', (string) $refusal);
    }

    public function testRefusalOfStickyDirectoryGivesTheReason(): void
    {
        chmod($this->dir, 01777);

        $refusal = (new DotenvGuard(posix_geteuid()))->refusal($this->dir);

        self::assertStringContainsString('The sticky bit does not stop this', (string) $refusal);
    }

    public function testUserRefusesDanglingLink(): void
    {
        symlink($this->dir . '/missing', $this->dir . '/.env.local');

        self::assertNotNull((new DotenvGuard(posix_geteuid()))->refusal($this->dir));
    }
}

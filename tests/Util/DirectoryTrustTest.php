<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Util;

use CrazyGoat\WorkermanBundle\Util\DirectoryTrust;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DirectoryTrustTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int, int, bool}>
     */
    public static function stats(): iterable
    {
        yield 'root, 0755' => [0, 0, 040755, true];
        yield 'root, group root writes' => [0, 0, 040775, true];
        yield 'root, another group writes' => [0, 33, 040775, false];
        yield 'root, everybody writes' => [0, 0, 040777, false];
        yield 'another owner' => [33, 33, 040700, false];
    }

    #[DataProvider('stats')]
    public function testOnlyRootWrites(int $uid, int $gid, int $mode, bool $expected): void
    {
        self::assertSame($expected, DirectoryTrust::onlyRootWrites(['uid' => $uid, 'gid' => $gid, 'mode' => $mode]));
    }

    public function testRootTrustsAStickyDirectoryButNotAnOpenOne(): void
    {
        if (\function_exists('posix_geteuid') === false || posix_geteuid() !== 0) {
            self::markTestSkipped('Needs root.');
        }

        $dir = sys_get_temp_dir() . '/directory-trust-' . bin2hex(random_bytes(4));
        mkdir($dir, 0755);
        chmod($dir, 0755);
        mkdir($dir . '/sticky');
        chmod($dir . '/sticky', 01777);
        mkdir($dir . '/open');
        chmod($dir . '/open', 0777);

        try {
            self::assertNull(DirectoryTrust::walk($dir . '/sticky')['changeable']);
            self::assertSame(realpath($dir . '/open'), DirectoryTrust::walk($dir . '/open')['changeable']);
        } finally {
            rmdir($dir . '/sticky');
            rmdir($dir . '/open');
            rmdir($dir);
        }
    }

    public function testWalkFollowsSymlinks(): void
    {
        $dir = sys_get_temp_dir() . '/directory-trust-' . bin2hex(random_bytes(4));
        mkdir($dir . '/target', 0700, true);
        symlink('target', $dir . '/link');

        try {
            $walk = DirectoryTrust::walk($dir . '/link/../link');

            self::assertSame(realpath($dir . '/target'), $walk['path']);
            if (fileowner($dir) !== 0) {
                self::assertNotNull($walk['changeable']);
                self::assertStringEndsWith('/link', (string) $walk['foreignLink']);
            }
        } finally {
            unlink($dir . '/link');
            rmdir($dir . '/target');
            rmdir($dir);
        }
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\PharHelper;
use PHPUnit\Framework\TestCase;

final class PharHelperTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['WORKERMAN_RUNTIME_DIR']);
    }

    public function testIsPharReturnsFalseInNormalMode(): void
    {
        self::assertFalse(PharHelper::isPhar());
    }

    public function testGetRuntimeDirReturnsProjectDirInNormalMode(): void
    {
        self::assertSame('/app', PharHelper::getRuntimeDir('/app'));
    }

    public function testGetRuntimeDirTrimsTrailingSlash(): void
    {
        self::assertSame('/app', PharHelper::getRuntimeDir('/app/'));
    }

    public function testGetRuntimeDirRespectsEnvVar(): void
    {
        $_SERVER['WORKERMAN_RUNTIME_DIR'] = '/custom/runtime';

        self::assertSame('/custom/runtime', PharHelper::getRuntimeDir('/app'));
    }

    public function testGetRuntimeDirTrimsTrailingSlashFromEnvVar(): void
    {
        $_SERVER['WORKERMAN_RUNTIME_DIR'] = '/custom/runtime/';

        self::assertSame('/custom/runtime', PharHelper::getRuntimeDir('/app'));
    }

    public function testResolveRuntimePathReturnsPathUnchangedInNormalMode(): void
    {
        self::assertSame(
            '/app/var/cache/test',
            PharHelper::resolveRuntimePath('/app/var/cache/test', '/app'),
        );
    }

    public function testResolveRuntimePathReplacesProjectDirPrefixWhenRuntimeDirDiffers(): void
    {
        $_SERVER['WORKERMAN_RUNTIME_DIR'] = '/runtime';

        self::assertSame(
            '/runtime/var/cache/test',
            PharHelper::resolveRuntimePath('/app/var/cache/test', '/app'),
        );
    }

    public function testResolveRuntimePathReturnsPathUnchangedWhenNotUnderProjectDir(): void
    {
        $_SERVER['WORKERMAN_RUNTIME_DIR'] = '/runtime';

        self::assertSame(
            '/other/path/file.txt',
            PharHelper::resolveRuntimePath('/other/path/file.txt', '/app'),
        );
    }

    public function testResolveRuntimePathTrimsTrailingSlashFromProjectDir(): void
    {
        self::assertSame(
            '/app/var/cache/test',
            PharHelper::resolveRuntimePath('/app/var/cache/test', '/app/'),
        );
    }

    public function testResolveRuntimePathLeavesSiblingWithSharedPrefixUnchanged(): void
    {
        $_SERVER['WORKERMAN_RUNTIME_DIR'] = '/runtime';

        self::assertSame(
            '/application/var/run/workerman.pid',
            PharHelper::resolveRuntimePath('/application/var/run/workerman.pid', '/app'),
        );
    }

    public function testResolveRuntimePathRewritesExactProjectDir(): void
    {
        $_SERVER['WORKERMAN_RUNTIME_DIR'] = '/runtime';

        self::assertSame(
            '/runtime',
            PharHelper::resolveRuntimePath('/app', '/app'),
        );
    }

    public function testResolveRuntimePathKeepsPathThatIsAlreadyInRuntimeDirInsideProjectDir(): void
    {
        $_SERVER['WORKERMAN_RUNTIME_DIR'] = '/app/run';

        $once = PharHelper::resolveRuntimePath('/app/var/run/workerman.pid', '/app');

        self::assertSame('/app/run/var/run/workerman.pid', $once);
        self::assertSame($once, PharHelper::resolveRuntimePath($once, '/app'));
    }

    public function testResolveRuntimePathMovesProjectPathWhenRuntimeDirIsAboveProjectDir(): void
    {
        $_SERVER['WORKERMAN_RUNTIME_DIR'] = '/srv';

        self::assertSame('/srv/var/run/workerman.pid', PharHelper::resolveRuntimePath('/srv/app/var/run/workerman.pid', '/srv/app'));
    }
}

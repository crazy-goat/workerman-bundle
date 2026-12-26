<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Exception\KernelCreationException;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Test\App\Kernel;
use CrazyGoat\WorkermanBundle\Util\DotenvReloader;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\KernelInterface;

final class KernelFactoryTest extends TestCase
{
    /** @var array{mixed, mixed, string|false} */
    private array $runtimeMode = [null, null, false];

    protected function setUp(): void
    {
        $this->runtimeMode = [$_SERVER['APP_RUNTIME_MODE'] ?? null, $_ENV['APP_RUNTIME_MODE'] ?? null, getenv('APP_RUNTIME_MODE')];
        unset($_SERVER['APP_RUNTIME_MODE'], $_ENV['APP_RUNTIME_MODE']);
        putenv('APP_RUNTIME_MODE');
    }

    protected function tearDown(): void
    {
        unset($_SERVER['WORKERMAN_RUNTIME_DIR'], $_SERVER['APP_RUNTIME_MODE'], $_ENV['APP_RUNTIME_MODE']);
        [$server, $env, $process] = $this->runtimeMode;
        if ($server !== null) {
            $_SERVER['APP_RUNTIME_MODE'] = $server;
        }
        if ($env !== null) {
            $_ENV['APP_RUNTIME_MODE'] = $env;
        }
        putenv($process === false ? 'APP_RUNTIME_MODE' : 'APP_RUNTIME_MODE=' . $process);
    }

    public function testCreateKernelReturnsKernel(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $factory = new KernelFactory(
            static fn(): \PHPUnit\Framework\MockObject\MockObject => $kernel,
            [],
        );

        self::assertSame($kernel, $factory->createKernel());
    }

    public function testCreateKernelMemoization(): void
    {
        $count = 0;
        $kernel = $this->createMock(KernelInterface::class);
        $factory = new KernelFactory(
            static function () use ($kernel, &$count): KernelInterface {
                ++$count;

                return $kernel;
            },
            [],
        );

        $first = $factory->createKernel();
        $second = $factory->createKernel();

        self::assertSame(1, $count, 'The closure must be called exactly once');
        self::assertSame($first, $second, 'Both calls must return the same instance');
    }

    public function testCreateKernelThrowsForNullReturn(): void
    {
        $factory = new KernelFactory(
            static fn(): null => null,
            [],
        );

        $this->expectException(KernelCreationException::class);
        $this->expectExceptionMessage('Error creating Kernel instance');

        $factory->createKernel();
    }

    public function testCreateKernelPassesArgsToClosure(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $actualArgs = null;
        $factory = new KernelFactory(
            static function (string $env, bool $debug) use ($kernel, &$actualArgs): KernelInterface {
                $actualArgs = [$env, $debug];

                return $kernel;
            },
            ['test', true],
        );

        $factory->createKernel();

        self::assertSame(['test', true], $actualArgs);
    }

    public function testCreateKernelPropagatesClosureException(): void
    {
        $factory = new KernelFactory(
            static function (): never {
                throw new \RuntimeException('Closure failed');
            },
            [],
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Closure failed');

        $factory->createKernel();
    }

    #[TestWith([false, 'old'])]
    #[TestWith([true, 'new'])]
    public function testBootKernelReadsTheDotenvFilesOnlyInDebugMode(bool $debug, string $expected): void
    {
        $server = $_SERVER;
        $env = $_ENV;
        $dir = \sys_get_temp_dir() . '/wmb1011-' . \bin2hex(\random_bytes(4));
        \mkdir($dir, 0700);
        \file_put_contents($dir . '/.env', "WMB_BOOT=new\n");
        $_SERVER['WMB_BOOT'] = $_ENV['WMB_BOOT'] = 'old';
        $_SERVER['SYMFONY_DOTENV_VARS'] = $_ENV['SYMFONY_DOTENV_VARS'] = 'WMB_BOOT';
        DotenvReloader::configure([]);
        unset($_SERVER['SYMFONY_DOTENV_PATH'], $_ENV['SYMFONY_DOTENV_PATH']);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('isDebug')->willReturn($debug);
        $kernel->method('getProjectDir')->willReturn($dir);
        $kernel->expects(self::once())->method('boot');

        try {
            (new KernelFactory(static fn(): KernelInterface => $kernel, []))->bootKernel();

            self::assertSame($expected, $_SERVER['WMB_BOOT']);
        } finally {
            $_SERVER = $server;
            $_ENV = $env;
            \unlink($dir . '/.env');
            \rmdir($dir);
        }
    }

    public function testGetEnvironment(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects(self::once())->method('getEnvironment')->willReturn('test');

        $factory = new KernelFactory(static fn(): \PHPUnit\Framework\MockObject\MockObject => $kernel, []);
        self::assertSame('test', $factory->getEnvironment());
    }

    public function testIsDebug(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects(self::once())->method('isDebug')->willReturn(true);

        $factory = new KernelFactory(static fn(): \PHPUnit\Framework\MockObject\MockObject => $kernel, []);
        self::assertTrue($factory->isDebug());
    }

    public function testGetProjectDir(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects(self::once())->method('getProjectDir')->willReturn('/app');

        $factory = new KernelFactory(static fn(): \PHPUnit\Framework\MockObject\MockObject => $kernel, []);
        self::assertSame('/app', $factory->getProjectDir());
    }

    public function testGetCacheDirInNormalMode(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getEnvironment')->willReturn('test');
        $kernel->method('getProjectDir')->willReturn('/app');

        $factory = new KernelFactory(static fn(): \PHPUnit\Framework\MockObject\MockObject => $kernel, []);
        self::assertSame('/app/var/cache/test', $factory->getCacheDir());
    }

    public function testGetLogDirInNormalMode(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn('/app');

        $factory = new KernelFactory(static fn(): \PHPUnit\Framework\MockObject\MockObject => $kernel, []);
        self::assertSame('/app/var/log', $factory->getLogDir());
    }

    public function testGetRuntimeDirInNormalMode(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn('/app');

        $factory = new KernelFactory(static fn(): \PHPUnit\Framework\MockObject\MockObject => $kernel, []);
        self::assertSame('/app', $factory->getRuntimeDir());
    }

    public function testGetCacheDirWithCustomRuntimeDir(): void
    {
        $_SERVER['WORKERMAN_RUNTIME_DIR'] = '/runtime';

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getEnvironment')->willReturn('prod');
        $kernel->method('getProjectDir')->willReturn('/app');

        $factory = new KernelFactory(static fn(): \PHPUnit\Framework\MockObject\MockObject => $kernel, []);
        self::assertSame('/runtime/var/cache/prod', $factory->getCacheDir());
    }

    public function testGetCacheDirWithEmptyRuntimeDirFallsBack(): void
    {
        $_SERVER['WORKERMAN_RUNTIME_DIR'] = '';

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getEnvironment')->willReturn('test');
        $kernel->method('getProjectDir')->willReturn('/app');

        $factory = new KernelFactory(static fn(): \PHPUnit\Framework\MockObject\MockObject => $kernel, []);
        self::assertSame('/app/var/cache/test', $factory->getCacheDir());
    }

    public function testGetLogDirWithCustomRuntimeDir(): void
    {
        $_SERVER['WORKERMAN_RUNTIME_DIR'] = '/runtime';

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn('/app');

        $factory = new KernelFactory(static fn(): \PHPUnit\Framework\MockObject\MockObject => $kernel, []);
        self::assertSame('/runtime/var/log', $factory->getLogDir());
    }

    public function testGetRuntimeDirWithCustomRuntimeDir(): void
    {
        $_SERVER['WORKERMAN_RUNTIME_DIR'] = '/runtime';

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn('/app');

        $factory = new KernelFactory(static fn(): \PHPUnit\Framework\MockObject\MockObject => $kernel, []);
        self::assertSame('/runtime', $factory->getRuntimeDir());
    }

    public function testIsPharReturnsFalseInNormalMode(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $factory = new KernelFactory(static fn(): \PHPUnit\Framework\MockObject\MockObject => $kernel, []);

        self::assertFalse($factory->isPhar());
    }

    public function testBootKernelSetsTheDefaultRuntimeModeForAKernelThatDidNotBoot(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getContainer')->willThrowException(new \LogicException());
        $factory = new KernelFactory(static fn(): KernelInterface => $kernel, []);

        self::assertSame($kernel, $factory->bootKernel('web=1&worker=1'));
        self::assertSame('web=1&worker=1', $_SERVER['APP_RUNTIME_MODE']);
        self::assertArrayNotHasKey('APP_RUNTIME_MODE', $_ENV);
    }

    public function testBootKernelBootsAKernelThatAnsweredInTheConsoleModeAgain(): void
    {
        $kernel = new Kernel('test', true);
        $kernel->boot();
        $factory = new KernelFactory(static fn(): Kernel => $kernel, []);

        try {
            self::assertFalse($kernel->getContainer()->getParameter('kernel.runtime_mode.web'));

            $booted = $factory->bootKernel('web=1&worker=1');

            self::assertTrue($booted->getContainer()->getParameter('kernel.runtime_mode.web'));
            self::assertSame($booted, $factory->createKernel());
            $booted->shutdown();
        } finally {
            $kernel->shutdown();
        }
    }

    #[TestWith(['server'])]
    #[TestWith(['env'])]
    #[TestWith(['process'])]
    public function testBootKernelKeepsTheRuntimeModeOfTheUser(string $source): void
    {
        match ($source) {
            'server' => $_SERVER['APP_RUNTIME_MODE'] = 'web=0',
            'env' => $_ENV['APP_RUNTIME_MODE'] = 'web=0',
            default => putenv('APP_RUNTIME_MODE=web=0'),
        };
        $kernel = $this->createMock(KernelInterface::class);
        $factory = new KernelFactory(static fn(): KernelInterface => $kernel, []);

        self::assertSame($kernel, $factory->bootKernel('web=1&worker=1'));
        self::assertNotSame('web=1&worker=1', $_SERVER['APP_RUNTIME_MODE'] ?? null);
    }
}

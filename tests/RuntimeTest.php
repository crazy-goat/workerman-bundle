<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\CacheWarmupTimeoutConfig;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Resolver;
use CrazyGoat\WorkermanBundle\Runner;
use CrazyGoat\WorkermanBundle\Runtime;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpCache\HttpCache;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Runtime\RunnerInterface;

final class RuntimeTest extends TestCase
{
    private mixed $savedServerTimeout = null;

    private mixed $savedEnvTimeout = null;

    private mixed $savedGetenvTimeout = null;
    protected function setUp(): void
    {
        CacheWarmupTimeoutConfig::reset();

        $this->savedServerTimeout = $_SERVER[CacheWarmupTimeoutConfig::ENV_VAR] ?? null;
        $this->savedEnvTimeout = $_ENV[CacheWarmupTimeoutConfig::ENV_VAR] ?? null;
        unset($_SERVER[CacheWarmupTimeoutConfig::ENV_VAR], $_ENV[CacheWarmupTimeoutConfig::ENV_VAR]);
        $this->savedGetenvTimeout = getenv(CacheWarmupTimeoutConfig::ENV_VAR);
        putenv(CacheWarmupTimeoutConfig::ENV_VAR);
    }

    protected function tearDown(): void
    {
        CacheWarmupTimeoutConfig::reset();

        if ($this->savedServerTimeout !== null) {
            $_SERVER[CacheWarmupTimeoutConfig::ENV_VAR] = $this->savedServerTimeout;
        } else {
            unset($_SERVER[CacheWarmupTimeoutConfig::ENV_VAR]);
        }
        if ($this->savedEnvTimeout !== null) {
            $_ENV[CacheWarmupTimeoutConfig::ENV_VAR] = $this->savedEnvTimeout;
        } else {
            unset($_ENV[CacheWarmupTimeoutConfig::ENV_VAR]);
        }
        if (is_string($this->savedGetenvTimeout)) {
            putenv(CacheWarmupTimeoutConfig::ENV_VAR . '=' . $this->savedGetenvTimeout);
        } else {
            putenv(CacheWarmupTimeoutConfig::ENV_VAR);
        }
    }

    public function testGetRunnerWithKernelFactoryReturnsRunner(): void
    {
        $kernelFactory = new KernelFactory(
            static fn(): KernelInterface => self::createMock(KernelInterface::class),
            [],
        );

        $runtime = new Runtime([]);
        $runner = $runtime->getRunner($kernelFactory);

        self::assertInstanceOf(Runner::class, $runner);
    }

    public function testGetRunnerWithUnsupportedApplicationDelegatesToParent(): void
    {
        $runtime = new Runtime([]);
        $runner = $runtime->getRunner(null);

        self::assertInstanceOf(RunnerInterface::class, $runner);
        self::assertNotInstanceOf(Runner::class, $runner);
    }

    public function testGetRunnerUsesDefaultTimeoutWhenHolderIsEmpty(): void
    {
        $kernelFactory = new KernelFactory(
            static fn(): KernelInterface => self::createMock(KernelInterface::class),
            [],
        );

        $runtime = new Runtime([]);
        $runner = $runtime->getRunner($kernelFactory);

        $ref = new \ReflectionProperty(Runner::class, 'cacheWarmupTimeout');
        self::assertSame(30, $ref->getValue($runner));
    }

    public function testGetRunnerUsesTimeoutFromHolder(): void
    {
        CacheWarmupTimeoutConfig::set(45);

        $kernelFactory = new KernelFactory(
            static fn(): KernelInterface => self::createMock(KernelInterface::class),
            [],
        );

        $runtime = new Runtime([]);
        $runner = $runtime->getRunner($kernelFactory);

        $ref = new \ReflectionProperty(Runner::class, 'cacheWarmupTimeout');
        self::assertSame(45, $ref->getValue($runner));
    }

    public function testGetRunnerReadsTimeoutFromEnvWithoutPriorSet(): void
    {
        $_SERVER[CacheWarmupTimeoutConfig::ENV_VAR] = '77';

        $kernelFactory = new KernelFactory(
            static fn(): KernelInterface => self::createMock(KernelInterface::class),
            [],
        );

        $runtime = new Runtime([]);
        $runner = $runtime->getRunner($kernelFactory);

        $ref = new \ReflectionProperty(Runner::class, 'cacheWarmupTimeout');
        self::assertSame(77, $ref->getValue($runner));
    }

    public function testGetRunnerReadsHolderFreshlyOnEachCall(): void
    {
        $kernelFactory = new KernelFactory(
            static fn(): KernelInterface => self::createMock(KernelInterface::class),
            [],
        );

        $runtime = new Runtime([]);

        CacheWarmupTimeoutConfig::set(45);
        $firstRunner = $runtime->getRunner($kernelFactory);

        CacheWarmupTimeoutConfig::set(99);
        $secondRunner = $runtime->getRunner($kernelFactory);

        $ref = new \ReflectionProperty(Runner::class, 'cacheWarmupTimeout');
        self::assertSame(45, $ref->getValue($firstRunner));
        self::assertSame(99, $ref->getValue($secondRunner));
    }

    public function testFullChainEnvVarToRunnerTimeout(): void
    {
        CacheWarmupTimeoutConfig::set(77);

        $kernelFactory = new KernelFactory(
            static fn(): KernelInterface => self::createMock(KernelInterface::class),
            [],
        );

        $runtime = new Runtime([]);
        $runner = $runtime->getRunner($kernelFactory);

        $ref = new \ReflectionMethod($runner, 'getCacheWarmupTimeout');

        self::assertSame(77, $ref->invoke($runner));
    }

    public function testGetResolverReturnsResolver(): void
    {
        $callable = static fn(): \stdClass => new \stdClass();
        $runtime = new Runtime([]);
        $resolver = $runtime->getResolver($callable);

        self::assertInstanceOf(Resolver::class, $resolver);
    }

    public function testGetResolverProducedResolverResolveReturnsCorrectStructure(): void
    {
        $callable = static fn(): \stdClass => new \stdClass();
        $runtime = new Runtime([]);
        $resolver = $runtime->getResolver($callable);
        [$closure, $tuple] = $resolver->resolve();

        self::assertInstanceOf(\Closure::class, $closure);
        self::assertCount(3, $tuple);

        $kernelFactory = $closure($tuple[0], $tuple[1]);
        self::assertInstanceOf(KernelFactory::class, $kernelFactory);
    }

    #[TestWith([HttpCache::class])]
    #[TestWith([Response::class])]
    public function testAnObjectThatIsNotAKernelOrAConsoleApplicationEndsWithItsType(string $type): void
    {
        $code = sprintf(
            'require %s; $kernel = new class("test", false) extends \\Symfony\\Component\\HttpKernel\\Kernel { public function registerBundles(): iterable { return []; } public function registerContainerConfiguration(\\Symfony\\Component\\Config\\Loader\\LoaderInterface $loader): void {} };'
            . ' $app = %s; exit((new \\CrazyGoat\\WorkermanBundle\\Runtime(["disable_dotenv" => true]))->getRunner(new \\CrazyGoat\\WorkermanBundle\\KernelFactory(static fn() => $app, []))->run());',
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            $type === HttpCache::class
                ? 'new \\Symfony\\Component\\HttpKernel\\HttpCache\\HttpCache($kernel, new \\Symfony\\Component\\HttpKernel\\HttpCache\\Store(sys_get_temp_dir() . "/wmb1378-store"))'
                : 'new \\Symfony\\Component\\HttpFoundation\\Response("MAINTENANCE")',
        );
        $process = proc_open([PHP_BINARY, '-r', $code, 'start'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(1, proc_close($process), $output . $error);
        self::assertSame('', $output);
        self::assertSame(sprintf('Error creating Kernel instance: the application returned "%s", not a KernelInterface', $type) . "\n", $error);
    }
}

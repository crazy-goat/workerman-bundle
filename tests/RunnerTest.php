<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\CacheWarmupTimeoutConfig;
use CrazyGoat\WorkermanBundle\ConfigLoader;
use CrazyGoat\WorkermanBundle\Exception\CacheWarmupException;
use CrazyGoat\WorkermanBundle\Exception\InvalidCacheDirectoryException;
use CrazyGoat\WorkermanBundle\Exception\InvalidCacheWarmupTimeoutException;
use CrazyGoat\WorkermanBundle\Exception\InvalidStaticRootException;
use CrazyGoat\WorkermanBundle\Exception\WorkermanExceptionInterface;
use CrazyGoat\WorkermanBundle\Http\OutputCapture;
use CrazyGoat\WorkermanBundle\Http\StaticFileHandlerInterface;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Runner;
use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Workerman\Connection\TcpConnection;
use Workerman\Events\Select;
use Workerman\Timer;
use Workerman\Worker;

final class RunnerTest extends TestCase
{
    private const RUNNER_SCRIPT = __DIR__ . '/Fixtures/runner_test_runner.php';

    private mixed $savedGrpcEnv = null;

    private mixed $savedGrpcGetenv = false;

    private bool $hadGrpcEnv = false;

    private string $savedLogFile = '';

    /** @var list<string> */
    private array $tempLogFiles = [];

    protected function setUp(): void
    {
        $this->savedLogFile = Worker::$logFile;
        $this->hadGrpcEnv = \array_key_exists('GRPC_ENABLE_FORK_SUPPORT', $_ENV);
        $this->savedGrpcEnv = $_ENV['GRPC_ENABLE_FORK_SUPPORT'] ?? null;
        $this->savedGrpcGetenv = \getenv('GRPC_ENABLE_FORK_SUPPORT');
    }

    protected function tearDown(): void
    {
        OutputCapture::stop();
        Worker::$logFile = $this->savedLogFile;

        if ($this->hadGrpcEnv) {
            $_ENV['GRPC_ENABLE_FORK_SUPPORT'] = $this->savedGrpcEnv;
        } else {
            unset($_ENV['GRPC_ENABLE_FORK_SUPPORT']);
        }

        if (\is_string($this->savedGrpcGetenv)) {
            \putenv('GRPC_ENABLE_FORK_SUPPORT=' . $this->savedGrpcGetenv);
        } else {
            \putenv('GRPC_ENABLE_FORK_SUPPORT');
        }

        foreach ($this->tempLogFiles as $file) {
            @\unlink($file);
        }
        $this->tempLogFiles = [];
    }

    public function testForkFailureThrowsCacheWarmupException(): void
    {
        $kernelFactory = new KernelFactory(
            fn(): KernelInterface => $this->createMock(KernelInterface::class),
            [],
        );
        $runner = new ForkFailureRunner($kernelFactory);

        $tmpDir = sys_get_temp_dir() . '/workerman_runner_test_' . uniqid();
        $configLoader = new ConfigLoader(
            projectDir: $tmpDir,
            cacheDir: $tmpDir . '/var/cache/test',
            isDebug: false,
        );

        $this->expectException(CacheWarmupException::class);
        $this->expectExceptionMessage('Failed to fork process for cache warmup');

        $this->invokeRunnerMethod($runner, 'warmUpCache', $configLoader);
    }

    public function testForkFailureThrowsTypedExceptionInHierarchy(): void
    {
        $kernelFactory = new KernelFactory(
            fn(): KernelInterface => $this->createMock(KernelInterface::class),
            [],
        );
        $runner = new ForkFailureRunner($kernelFactory);

        $tmpDir = sys_get_temp_dir() . '/workerman_runner_test_' . uniqid();
        $configLoader = new ConfigLoader(
            projectDir: $tmpDir,
            cacheDir: $tmpDir . '/var/cache/test',
            isDebug: false,
        );

        $thrown = null;
        try {
            $this->invokeRunnerMethod($runner, 'warmUpCache', $configLoader);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'warmUpCache() must throw when fork fails');
        $this->assertInstanceOf(CacheWarmupException::class, $thrown);
        $this->assertInstanceOf(WorkermanExceptionInterface::class, $thrown);
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
    }

    public function testWarmupBootFailureThrowsSigtermMessage(): void
    {
        $output = $this->runIsolatedTest('warmup_boot_failure_sigterm');

        self::assertStringContainsString('Boot failed intentionally', $output['stderr']);
    }

    public function testWarmupNonZeroExitCodeThrows(): void
    {
        $this->runIsolatedTest('warmup_exit_code_nonzero');
    }

    public function testWarmupUnexpectedSignalThrows(): void
    {
        $this->runIsolatedTest('warmup_unexpected_signal');
    }

    public function testWarmupWaitFailureThrows(): void
    {
        $this->runIsolatedTest('warmup_wait_failed');
    }

    public function testWarmupWaitFailureThrowsInProcess(): void
    {
        $tmpDir = sys_get_temp_dir() . '/workerman_warmup_wait_inproc_' . uniqid();
        mkdir($tmpDir, 0700, true);

        try {
            $configLoader = new ConfigLoader(
                projectDir: $tmpDir,
                cacheDir: $tmpDir . '/var/cache/test',
                isDebug: false,
            );
            $runner = new WaitFailedRunner(new KernelFactory(
                static fn(): KernelInterface => throw new \RuntimeException('not used'),
                [],
            ));

            $this->expectException(CacheWarmupException::class);
            $this->expectExceptionMessage('Failed to wait for cache warmup process');

            $this->invokeRunnerMethod($runner, 'warmUpCache', $configLoader);
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testWarmupBootFailureThrowsSigtermMessageInProcess(): void
    {
        $tmpDir = sys_get_temp_dir() . '/workerman_warmup_boot_inproc_' . uniqid();
        mkdir($tmpDir, 0700, true);

        try {
            $configLoader = new ConfigLoader(
                projectDir: $tmpDir,
                cacheDir: $tmpDir . '/var/cache/test',
                isDebug: false,
            );
            $runner = new Runner(new KernelFactory(
                static fn(): KernelInterface => throw new \RuntimeException('Boot failed intentionally'),
                [],
            ), 5);

            $this->expectException(CacheWarmupException::class);
            $this->expectExceptionMessage('child signaled failure via SIGTERM');

            $this->invokeRunnerMethod($runner, 'warmUpCache', $configLoader);
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testWarmupUnexpectedSignalThrowsInProcess(): void
    {
        $tmpDir = sys_get_temp_dir() . '/workerman_warmup_signal_inproc_' . uniqid();
        mkdir($tmpDir, 0700, true);

        try {
            $configLoader = new ConfigLoader(
                projectDir: $tmpDir,
                cacheDir: $tmpDir . '/var/cache/test',
                isDebug: false,
            );
            $runner = new UnexpectedSignalRunner(new KernelFactory(
                static fn(): KernelInterface => throw new \RuntimeException('not used'),
                [],
            ), 5);

            $this->expectException(CacheWarmupException::class);
            $this->expectExceptionMessage('unexpected signal ' . SIGUSR1);

            $this->invokeRunnerMethod($runner, 'warmUpCache', $configLoader);
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    public function testWarmupTimeoutKicksIn(): void
    {
        $this->runIsolatedTest('warmup_timeout_kicks_in');
    }

    public function testWarmupFastChildObservedQuickly(): void
    {
        $tmpDir = sys_get_temp_dir() . '/workerman_warmup_fast_' . uniqid();
        mkdir($tmpDir, 0700, true);

        try {
            $configLoader = new ConfigLoader(
                projectDir: $tmpDir,
                cacheDir: $tmpDir . '/var/cache/test',
                isDebug: false,
            );

            if ($configLoader->isFresh()) {
                $this->fail('ConfigLoader must not be fresh (cache file should not exist)');
            }

            $kernelFactory = new KernelFactory(
                static fn(): KernelInterface => throw new \RuntimeException('not used'),
                [],
            );

            $runner = new FastChildRunner($kernelFactory, 5);

            $start = microtime(true);
            $this->invokeRunnerMethod($runner, 'warmUpCache', $configLoader);
            $elapsed = microtime(true) - $start;

            $this->assertLessThan(
                0.1,
                $elapsed,
                sprintf('Fast child should be observed quickly, expected <100 ms, got %.1f ms', $elapsed * 1000),
            );
        } finally {
            if (is_dir($tmpDir)) {
                $this->removeDir($tmpDir);
            }
        }
    }

    public function testGrpcWarningRecommendsForkSupportWhenNotSet(): void
    {
        $logFile = $this->tempLogPath();
        $this->setGrpcForkSupport(null);
        Worker::$logFile = $logFile;

        $this->invokeRunnerMethod($this->createRunnerWithGrpc(true), 'warnAboutGrpcExtension');

        $log = (string) file_get_contents($logFile);
        $this->assertStringContainsString('GRPC_ENABLE_FORK_SUPPORT is not set', $log);
        $this->assertStringNotContainsString(
            'terminated with SIGKILL on completion',
            $log,
            'The not-set branch must return before the SIGKILL warning (FAQ-007: exactly one warning)',
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function grpcForkSupportEnabledProvider(): iterable
    {
        yield '1' => ['1'];
        yield 'true' => ['true'];
    }

    #[DataProvider('grpcForkSupportEnabledProvider')]
    public function testGrpcWarningDescribesSigkillWhenForkSupportEnabled(string $value): void
    {
        $logFile = $this->tempLogPath();
        $this->setGrpcForkSupport($value);
        Worker::$logFile = $logFile;

        $this->invokeRunnerMethod($this->createRunnerWithGrpc(true), 'warnAboutGrpcExtension');

        $log = (string) file_get_contents($logFile);
        $this->assertStringContainsString('terminated with SIGKILL on completion', $log);
        $this->assertStringNotContainsString(
            'GRPC_ENABLE_FORK_SUPPORT is not set',
            $log,
            'The enabled branch must not also emit the not-set warning (FAQ-007: exactly one warning)',
        );
    }

    public function testNoGrpcWarningWhenExtensionIsNotLoaded(): void
    {
        $logFile = $this->tempLogPath();
        $this->setGrpcForkSupport(null);
        Worker::$logFile = $logFile;

        $this->invokeRunnerMethod($this->createRunnerWithGrpc(false), 'warnAboutGrpcExtension');

        $this->assertFileDoesNotExist($logFile);
    }

    public function testGrpcWarningWritesNothingWithoutLogFile(): void
    {
        $this->setGrpcForkSupport(null);
        Worker::$logFile = '';

        ob_start();
        try {
            $this->invokeRunnerMethod($this->createRunnerWithGrpc(true), 'warnAboutGrpcExtension');
            $output = ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();

            throw $e;
        }

        $this->assertSame('', $output);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function listensForIpv6Only(): iterable
    {
        yield 'IPv4' => ['http://0.0.0.0:8080', true];
        yield 'TLS on IPv4' => ['https://127.0.0.1:8443', true];
        yield 'unix socket' => ['http+unix:///run/app.sock', true];
        yield 'IPv6' => ['http://[::]:8080', false];
        yield 'host name' => ['http://localhost:8080', false];
    }

    #[DataProvider('listensForIpv6Only')]
    public function testIgnoredIpv6OnlyIsLogged(string $listen, bool $warned): void
    {
        $command = Worker::$command;
        $logFile = Worker::$logFile;
        Worker::$command = 'start';
        Worker::$logFile = $this->tempLogPath();
        try {
            $kernel = $this->createMock(KernelInterface::class);
            $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));

            $this->invokeRunnerMethod($runner, 'logIgnoredServerOptions', ['servers' => [
                ['name' => 'web', 'listen' => $listen, 'socket' => ['ipv6_v6only' => false]],
                ['name' => 'quiet', 'listen' => $listen, 'socket' => ['backlog' => 5]],
            ]]);

            $log = is_file(Worker::$logFile) ? (string) file_get_contents(Worker::$logFile) : '';
            self::assertSame($warned ? 1 : 0, substr_count($log, 'ignores "socket.ipv6_v6only"'), $log);
            self::assertStringNotContainsString('"quiet"', $log);
        } finally {
            @unlink(Worker::$logFile);
            Worker::$command = $command;
            Worker::$logFile = $logFile;
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidSendBufferSizes(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'below the default of Workerman' => [1_048_575];
        yield 'string' => ['4194304'];
    }

    #[DataProvider('invalidSendBufferSizes')]
    public function testInvalidSendBufferSizeFromAnEnvVarStopsTheStart(mixed $size): void
    {
        $default = TcpConnection::$defaultMaxSendBufferSize;
        $kernel = $this->createMock(KernelInterface::class);
        $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));

        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('max_send_buffer_size');
            $this->invokeRunnerMethod($runner, 'applyMaxSendBufferSize', $size);
        } finally {
            self::assertSame($default, TcpConnection::$defaultMaxSendBufferSize);
        }
    }

    public function testSendBufferSizeIsSetOnlyWhenConfigured(): void
    {
        $default = TcpConnection::$defaultMaxSendBufferSize;
        $kernel = $this->createMock(KernelInterface::class);
        $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));

        try {
            TcpConnection::$defaultMaxSendBufferSize = 2_000_000;
            $this->invokeRunnerMethod($runner, 'applyMaxSendBufferSize', null);
            self::assertSame(2_000_000, TcpConnection::$defaultMaxSendBufferSize, 'The value of the application stays');

            $this->invokeRunnerMethod($runner, 'applyMaxSendBufferSize', PHP_INT_MAX);
            self::assertSame(PHP_INT_MAX, TcpConnection::$defaultMaxSendBufferSize);
        } finally {
            TcpConnection::$defaultMaxSendBufferSize = $default;
        }
    }

    public function testGrpcLoadedReflectsTheLoadedExtension(): void
    {
        $method = new \ReflectionMethod(Runner::class, 'grpcLoaded');

        $this->assertSame(\extension_loaded('grpc'), $method->invoke(null));
    }

    private function createRunnerWithGrpc(bool $loaded): Runner
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);

        return $loaded ? new GrpcLoadedRunner($kernelFactory) : new GrpcNotLoadedRunner($kernelFactory);
    }

    private function setGrpcForkSupport(?string $value): void
    {
        if ($value === null) {
            unset($_ENV['GRPC_ENABLE_FORK_SUPPORT']);
            \putenv('GRPC_ENABLE_FORK_SUPPORT');

            return;
        }

        $_ENV['GRPC_ENABLE_FORK_SUPPORT'] = $value;
        \putenv('GRPC_ENABLE_FORK_SUPPORT=' . $value);
    }

    private function tempLogPath(): string
    {
        $path = \sys_get_temp_dir() . '/workerman_runner_grpc_' . \bin2hex(\random_bytes(6)) . '.log';
        $this->tempLogFiles[] = $path;

        return $path;
    }

    /**
     * @return array{workers: array<string, Worker>, pidMap: array<string, array<int, int>>, globalEvent: mixed, outputStream: mixed, logFile: mixed, defaultMaxPackageSize: int}
     */
    private function saveWorkerState(): array
    {
        $workersRef = new \ReflectionProperty(Worker::class, 'workers');
        $pidMapRef = new \ReflectionProperty(Worker::class, 'pidMap');

        return [
            'workers' => $workersRef->getValue(),
            'pidMap' => $pidMapRef->getValue(),
            'globalEvent' => Worker::$globalEvent,
            'outputStream' => Worker::$outputStream,
            'logFile' => Worker::$logFile,
            'defaultMaxPackageSize' => TcpConnection::$defaultMaxPackageSize,
        ];
    }

    /**
     * @param array{workers: array<string, Worker>, pidMap: array<string, array<int, int>>, globalEvent: mixed, outputStream: mixed, logFile: mixed, defaultMaxPackageSize: int} $state
     */
    private function restoreWorkerState(array $state): void
    {
        $workersRef = new \ReflectionProperty(Worker::class, 'workers');
        $workersRef->setValue(null, $state['workers']);

        $pidMapRef = new \ReflectionProperty(Worker::class, 'pidMap');
        $pidMapRef->setValue(null, $state['pidMap']);

        Worker::$globalEvent = $state['globalEvent'];
        Worker::$outputStream = $state['outputStream'];
        Worker::$logFile = $state['logFile'];
        TcpConnection::$defaultMaxPackageSize = $state['defaultMaxPackageSize'];
    }

    private function invokeRunnerMethod(Runner $runner, string $methodName, mixed ...$args): mixed
    {
        $ref = new \ReflectionMethod(Runner::class, $methodName);

        return $ref->invoke($runner, ...$args);
    }

    public function testGetCacheWarmupTimeoutDefaultsTo30Seconds(): void
    {
        $savedServer = $_SERVER[CacheWarmupTimeoutConfig::ENV_VAR] ?? null;
        $savedEnv = $_ENV[CacheWarmupTimeoutConfig::ENV_VAR] ?? null;
        $savedGetenv = getenv(CacheWarmupTimeoutConfig::ENV_VAR);
        unset($_SERVER[CacheWarmupTimeoutConfig::ENV_VAR], $_ENV[CacheWarmupTimeoutConfig::ENV_VAR]);
        putenv(CacheWarmupTimeoutConfig::ENV_VAR);
        CacheWarmupTimeoutConfig::reset();

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $timeout = $this->invokeRunnerMethod($runner, 'getCacheWarmupTimeout');

            $this->assertSame(CacheWarmupTimeoutConfig::DEFAULT, $timeout);
        } finally {
            if ($savedServer !== null) {
                $_SERVER[CacheWarmupTimeoutConfig::ENV_VAR] = $savedServer;
            } else {
                unset($_SERVER[CacheWarmupTimeoutConfig::ENV_VAR]);
            }
            if ($savedEnv !== null) {
                $_ENV[CacheWarmupTimeoutConfig::ENV_VAR] = $savedEnv;
            } else {
                unset($_ENV[CacheWarmupTimeoutConfig::ENV_VAR]);
            }
            if ($savedGetenv !== false) {
                putenv(CacheWarmupTimeoutConfig::ENV_VAR . '=' . $savedGetenv);
            } else {
                putenv(CacheWarmupTimeoutConfig::ENV_VAR);
            }
            CacheWarmupTimeoutConfig::reset();
        }
    }

    public function testOmittedTimeoutReadsEnv(): void
    {
        $savedServer = $_SERVER[CacheWarmupTimeoutConfig::ENV_VAR] ?? null;
        $savedEnv = $_ENV[CacheWarmupTimeoutConfig::ENV_VAR] ?? null;
        $savedGetenv = getenv(CacheWarmupTimeoutConfig::ENV_VAR);
        CacheWarmupTimeoutConfig::reset();

        try {
            $_SERVER[CacheWarmupTimeoutConfig::ENV_VAR] = '77';
            unset($_ENV[CacheWarmupTimeoutConfig::ENV_VAR]);
            putenv(CacheWarmupTimeoutConfig::ENV_VAR);

            $kernel = $this->createMock(KernelInterface::class);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $timeout = $this->invokeRunnerMethod($runner, 'getCacheWarmupTimeout');

            $this->assertSame(77, $timeout);
        } finally {
            if ($savedServer !== null) {
                $_SERVER[CacheWarmupTimeoutConfig::ENV_VAR] = $savedServer;
            } else {
                unset($_SERVER[CacheWarmupTimeoutConfig::ENV_VAR]);
            }
            if ($savedEnv !== null) {
                $_ENV[CacheWarmupTimeoutConfig::ENV_VAR] = $savedEnv;
            } else {
                unset($_ENV[CacheWarmupTimeoutConfig::ENV_VAR]);
            }
            if ($savedGetenv !== false) {
                putenv(CacheWarmupTimeoutConfig::ENV_VAR . '=' . $savedGetenv);
            } else {
                putenv(CacheWarmupTimeoutConfig::ENV_VAR);
            }
            CacheWarmupTimeoutConfig::reset();
        }
    }

    public function testOmittedTimeoutWithInvalidEnvThrowsTypedException(): void
    {
        $savedServer = $_SERVER[CacheWarmupTimeoutConfig::ENV_VAR] ?? null;
        $savedEnv = $_ENV[CacheWarmupTimeoutConfig::ENV_VAR] ?? null;
        $savedGetenv = getenv(CacheWarmupTimeoutConfig::ENV_VAR);
        CacheWarmupTimeoutConfig::reset();

        try {
            $_SERVER[CacheWarmupTimeoutConfig::ENV_VAR] = '0';
            unset($_ENV[CacheWarmupTimeoutConfig::ENV_VAR]);
            putenv(CacheWarmupTimeoutConfig::ENV_VAR);

            $kernel = $this->createMock(KernelInterface::class);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);

            $thrown = null;
            try {
                new Runner($kernelFactory);
            } catch (\Throwable $e) {
                $thrown = $e;
            }

            $this->assertNotNull($thrown, 'Runner::__construct() must throw for an invalid env timeout');
            $this->assertInstanceOf(InvalidCacheWarmupTimeoutException::class, $thrown);
            $this->assertInstanceOf(WorkermanExceptionInterface::class, $thrown);
            $this->assertInstanceOf(\InvalidArgumentException::class, $thrown);
        } finally {
            if ($savedServer !== null) {
                $_SERVER[CacheWarmupTimeoutConfig::ENV_VAR] = $savedServer;
            } else {
                unset($_SERVER[CacheWarmupTimeoutConfig::ENV_VAR]);
            }
            if ($savedEnv !== null) {
                $_ENV[CacheWarmupTimeoutConfig::ENV_VAR] = $savedEnv;
            } else {
                unset($_ENV[CacheWarmupTimeoutConfig::ENV_VAR]);
            }
            if ($savedGetenv !== false) {
                putenv(CacheWarmupTimeoutConfig::ENV_VAR . '=' . $savedGetenv);
            } else {
                putenv(CacheWarmupTimeoutConfig::ENV_VAR);
            }
            CacheWarmupTimeoutConfig::reset();
        }
    }

    public function testGetCacheWarmupTimeoutWithConstructorOverride(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
        $runner = new Runner($kernelFactory, 15);

        $timeout = $this->invokeRunnerMethod($runner, 'getCacheWarmupTimeout');

        $this->assertSame(15, $timeout);
    }

    public function testConstructorRejectsZeroTimeout(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);

        $thrown = null;
        try {
            new Runner($kernelFactory, 0);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'Runner::__construct() must throw for a zero timeout');
        $this->assertInstanceOf(InvalidCacheWarmupTimeoutException::class, $thrown);
        $this->assertInstanceOf(WorkermanExceptionInterface::class, $thrown);
        $this->assertInstanceOf(\InvalidArgumentException::class, $thrown);
        $this->assertStringContainsString('WORKERMAN_CACHE_WARMUP_TIMEOUT must be a positive integer', $thrown->getMessage());
    }

    public function testConstructorRejectsNegativeTimeout(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);

        $thrown = null;
        try {
            new Runner($kernelFactory, -5);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'Runner::__construct() must throw for a negative timeout');
        $this->assertInstanceOf(InvalidCacheWarmupTimeoutException::class, $thrown);
        $this->assertInstanceOf(WorkermanExceptionInterface::class, $thrown);
        $this->assertInstanceOf(\InvalidArgumentException::class, $thrown);
        $this->assertStringContainsString('WORKERMAN_CACHE_WARMUP_TIMEOUT must be a positive integer', $thrown->getMessage());
    }

    public function testApplyWorkermanConfigSetsWorkerStaticProperties(): void
    {
        $saved = $this->saveWorkerState();
        $tmpDir = sys_get_temp_dir() . '/workerman_runner_test_' . uniqid();
        mkdir($tmpDir, 0700, true);

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'pid_file' => $tmpDir . '/var/run/workerman.pid',
                'log_file' => $tmpDir . '/var/log/workerman.log',
                'stdout_file' => $tmpDir . '/var/log/workerman.stdout.log',
                'stop_timeout' => 5,
                'max_package_size' => 2048,
            ];

            $this->invokeRunnerMethod($runner, 'applyWorkermanConfig', $config);

            $this->assertSame($config['pid_file'], Worker::$pidFile);
            $this->assertSame($config['log_file'], Worker::$logFile);
            $this->assertSame($config['stdout_file'], Worker::$stdoutFile);
            $this->assertSame($config['stop_timeout'], Worker::$stopTimeout);
            $this->assertSame($config['max_package_size'], TcpConnection::$defaultMaxPackageSize);
            $this->assertTrue(is_dir($tmpDir . '/var/run'));
            $this->assertTrue(is_dir($tmpDir . '/var/log'));
        } finally {
            $this->restoreWorkerState($saved);
            $this->removeDir($tmpDir);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function statusFileNames(): iterable
    {
        yield 'status file of a .pid server' => ['y.status'];
        yield 'status file of a server without .pid' => ['y.server-status'];
    }

    #[DataProvider('statusFileNames')]
    public function testStartRefusesAPidFileWithTheSuffixOfAStatusFile(string $name): void
    {
        $saved = $this->saveWorkerState();
        $command = Worker::$command;
        $tmpDir = sys_get_temp_dir() . '/workerman_runner_test_' . uniqid();
        $config = [
            'pid_file' => $tmpDir . '/' . $name,
            'log_file' => $tmpDir . '/workerman.log',
            'stdout_file' => $tmpDir . '/stdout.log',
            'stop_timeout' => 2,
            'max_package_size' => 1024,
        ];
        $kernel = $this->createMock(KernelInterface::class);
        $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));

        try {
            Worker::$command = 'stop';
            $this->invokeRunnerMethod($runner, 'applyWorkermanConfig', $config);
            self::assertSame($config['pid_file'], Worker::$pidFile);

            Worker::$command = 'start';
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('The "pid_file" option cannot end with');
            $this->invokeRunnerMethod($runner, 'applyWorkermanConfig', $config);
        } finally {
            Worker::$command = $command;
            $this->restoreWorkerState($saved);
            $this->removeDir($tmpDir);
        }
    }

    public function testApplyWorkermanConfigSetsStatusFileFromPidFile(): void
    {
        $saved = $this->saveWorkerState();
        $tmpDir = sys_get_temp_dir() . '/workerman_runner_test_' . uniqid();
        mkdir($tmpDir, 0700, true);

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'pid_file' => $tmpDir . '/var/run/workerman.pid',
                'log_file' => $tmpDir . '/var/log/workerman.log',
                'stdout_file' => $tmpDir . '/var/log/workerman.stdout.log',
                'stop_timeout' => 2,
                'max_package_size' => 10 * 1024 * 1024,
            ];

            $this->invokeRunnerMethod($runner, 'applyWorkermanConfig', $config);

            $this->assertSame($tmpDir . '/var/run/workerman.status', Worker::$statusFile);
        } finally {
            $this->restoreWorkerState($saved);
            $this->removeDir($tmpDir);
        }
    }

    public function testApplyWorkermanConfigSetsOnMasterReloadToClearOpcache(): void
    {
        $saved = $this->saveWorkerState();
        $tmpDir = sys_get_temp_dir() . '/workerman_runner_test_' . uniqid();
        mkdir($tmpDir, 0700, true);

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'pid_file' => $tmpDir . '/var/run/workerman.pid',
                'log_file' => $tmpDir . '/var/log/workerman.log',
                'stdout_file' => $tmpDir . '/var/log/workerman.stdout.log',
                'stop_timeout' => 2,
                'max_package_size' => 10 * 1024 * 1024,
            ];

            $this->invokeRunnerMethod($runner, 'applyWorkermanConfig', $config);

            $this->assertNotNull(Worker::$onMasterReload);
            $this->assertInstanceOf(\Closure::class, Worker::$onMasterReload);
        } finally {
            $this->restoreWorkerState($saved);
            $this->removeDir($tmpDir);
        }
    }

    public function testMissingStaticRootDirectoryStopsTheStart(): void
    {
        $command = Worker::$command;
        Worker::$command = 'start -d';
        try {
            $kernel = $this->createMock(KernelInterface::class);
            $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('"/does/not/exist/public"');

            $this->invokeRunnerMethod($runner, 'checkStaticRoots', ['static_roots' => [__DIR__, '/does/not/exist/public']]);
        } finally {
            Worker::$command = $command;
        }
    }

    public function testMissingStaticRootDirectoryStopsTheRestart(): void
    {
        $command = Worker::$command;
        Worker::$command = 'restart';
        try {
            $kernel = $this->createMock(KernelInterface::class);
            $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));

            $this->expectException(\RuntimeException::class);

            $this->invokeRunnerMethod($runner, 'checkStaticRoots', ['static_roots' => ['/does/not/exist/public']]);
        } finally {
            Worker::$command = $command;
        }
    }

    public function testMissingStaticRootDirectoryThrowsTypedExceptionInHierarchy(): void
    {
        $command = Worker::$command;
        Worker::$command = 'start';
        try {
            $kernel = $this->createMock(KernelInterface::class);
            $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));

            try {
                $this->invokeRunnerMethod($runner, 'checkStaticRoots', ['static_roots' => ['/does/not/exist/public']]);
                self::fail('Expected InvalidStaticRootException');
            } catch (InvalidStaticRootException $e) {
                self::assertInstanceOf(WorkermanExceptionInterface::class, $e);
                self::assertInstanceOf(\RuntimeException::class, $e);
                self::assertStringContainsString('"/does/not/exist/public"', $e->getMessage());
            }
        } finally {
            Worker::$command = $command;
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function commandsThatMustNotCheckStaticRootsProvider(): iterable
    {
        yield 'stop' => ['stop'];
        yield 'reload' => ['reload'];
        yield 'status' => ['status'];
        yield 'connections' => ['connections'];
    }

    #[DataProvider('commandsThatMustNotCheckStaticRootsProvider')]
    public function testMissingStaticRootDirectoryDoesNotBlockOtherCommands(string $workermanCommand): void
    {
        $command = Worker::$command;
        Worker::$command = $workermanCommand;
        try {
            $kernel = $this->createMock(KernelInterface::class);
            $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));

            $this->invokeRunnerMethod($runner, 'checkStaticRoots', ['static_roots' => ['/does/not/exist/public']]);

            $this->addToAssertionCount(1);
        } finally {
            Worker::$command = $command;
        }
    }

    public function testExistingStaticRootDirectoryAndMissingKeyAreAccepted(): void
    {
        $command = Worker::$command;
        Worker::$command = 'start';
        try {
            $kernel = $this->createMock(KernelInterface::class);
            $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));

            $this->invokeRunnerMethod($runner, 'checkStaticRoots', ['static_roots' => [__DIR__]]);
            $this->invokeRunnerMethod($runner, 'checkStaticRoots', []);

            $this->addToAssertionCount(1);
        } finally {
            Worker::$command = $command;
        }
    }

    public function testMissingRootDirOfServeFilesServerStopsTheStart(): void
    {
        $this->expectException(InvalidStaticRootException::class);
        $this->expectExceptionMessage('"/does/not/exist/public"');

        $this->checkStaticRootsOnStart(['servers' => [['serve_files' => true, 'root_dir' => '/does/not/exist/public/']]]);
    }

    public function testRootDirThatIsNotServedFromDiskIsAccepted(): void
    {
        $this->checkStaticRootsOnStart(['servers' => [
            ['serve_files' => false, 'root_dir' => '/does/not/exist/public'],
            ['serve_files' => true, 'root_dir' => 'phar:///does/not/exist.phar/public'],
            ['serve_files' => true, 'root_dir' => null],
            ['serve_files' => true, 'root_dir' => '/'],
            ['serve_files' => true, 'root_dir' => __DIR__ . '/'],
        ]]);

        $this->addToAssertionCount(1);
    }

    public function testPharModeChecksARootOutsideOfTheArchive(): void
    {
        $this->expectException(InvalidStaticRootException::class);

        $this->checkStaticRootsOnStart(['static_roots' => ['/does/not/exist/uploads']], phar: true);
    }

    public function testErrorInProdTellsToClearTheCache(): void
    {
        $this->expectExceptionMessage('cache:clear');

        $this->checkStaticRootsOnStart(['static_roots' => ['/does/not/exist/public']]);
    }

    public function testRootFromEnvVarIsLoggedAsNotChecked(): void
    {
        $command = Worker::$command;
        $logFile = Worker::$logFile;
        Worker::$command = 'start';
        Worker::$logFile = $this->tempLogPath();
        try {
            $kernel = $this->createMock(KernelInterface::class);
            $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));

            $this->invokeRunnerMethod($runner, 'logUncheckedStaticRoots', ['unchecked_static_roots' => ['app.static_files']]);

            $log = (string) file_get_contents(Worker::$logFile);
            self::assertStringContainsString('"app.static_files"', $log);
            self::assertStringContainsString('not checked', $log);
        } finally {
            @unlink(Worker::$logFile);
            Worker::$command = $command;
            Worker::$logFile = $logFile;
        }
    }

    /**
     * @param mixed[] $config
     */
    private function checkStaticRootsOnStart(array $config, bool $phar = false): void
    {
        $command = Worker::$command;
        Worker::$command = 'start';
        try {
            $kernel = $this->createMock(KernelInterface::class);
            $factory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = $phar ? new PharModeRunner($factory) : new Runner($factory);

            $this->invokeRunnerMethod($runner, 'checkStaticRoots', $config);
        } finally {
            Worker::$command = $command;
        }
    }

    public function testApplyWorkermanConfigThrowsOnMkdirFailure(): void
    {
        $saved = $this->saveWorkerState();
        $tmpDir = sys_get_temp_dir() . '/workerman_runner_test_' . uniqid();
        mkdir($tmpDir, 0700, true);
        touch($tmpDir . '/var');

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'pid_file' => $tmpDir . '/var/run/workerman.pid',
                'log_file' => $tmpDir . '/var/log/workerman.log',
                'stdout_file' => $tmpDir . '/var/log/workerman.stdout.log',
                'stop_timeout' => 2,
                'max_package_size' => 10 * 1024 * 1024,
            ];

            $this->expectException(InvalidCacheDirectoryException::class);
            $this->expectExceptionMessage('Unable to create directory');

            set_error_handler(static fn(int $severity, string $message): bool => $severity === \E_WARNING && \str_contains($message, 'mkdir(): Not a directory'));
            try {
                $this->invokeRunnerMethod($runner, 'applyWorkermanConfig', $config);
            } finally {
                restore_error_handler();
            }
        } finally {
            $this->restoreWorkerState($saved);
            $this->removeDir($tmpDir);
        }
    }

    public function testApplyWorkermanConfigMkdirFailureThrowsTypedExceptionInHierarchy(): void
    {
        $saved = $this->saveWorkerState();
        $tmpDir = sys_get_temp_dir() . '/workerman_runner_test_' . uniqid();
        mkdir($tmpDir, 0700, true);
        touch($tmpDir . '/var');

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'pid_file' => $tmpDir . '/var/run/workerman.pid',
                'log_file' => $tmpDir . '/var/log/workerman.log',
                'stdout_file' => $tmpDir . '/var/log/workerman.stdout.log',
                'stop_timeout' => 2,
                'max_package_size' => 10 * 1024 * 1024,
            ];

            $thrown = null;
            set_error_handler(static fn(int $severity, string $message): bool => $severity === \E_WARNING && \str_contains($message, 'mkdir(): Not a directory'));
            try {
                $this->invokeRunnerMethod($runner, 'applyWorkermanConfig', $config);
            } catch (\Throwable $e) {
                $thrown = $e;
            } finally {
                restore_error_handler();
            }

            $this->assertNotNull($thrown, 'applyWorkermanConfig() must throw when mkdir fails');
            $this->assertInstanceOf(InvalidCacheDirectoryException::class, $thrown);
            $this->assertInstanceOf(WorkermanExceptionInterface::class, $thrown);
            $this->assertInstanceOf(\RuntimeException::class, $thrown);
            $this->assertStringContainsString('Unable to create directory', $thrown->getMessage());
        } finally {
            $this->restoreWorkerState($saved);
            $this->removeDir($tmpDir);
        }
    }

    public function testCreateWorkersResetsRestartStateOnStart(): void
    {
        $saved = $this->saveWorkerState();
        $command = Worker::$command;
        $previousOnMasterReload = Worker::$onMasterReload;
        $previousPidFile = Worker::$pidFile;
        $previousStdoutFile = Worker::$stdoutFile;
        $previousStatusFile = Worker::$statusFile;
        $previousStopTimeout = Worker::$stopTimeout;
        $tmpDir = sys_get_temp_dir() . '/workerman_runner_restart_' . uniqid();
        mkdir($tmpDir . '/restart', 0700, true);
        $stateFile = $tmpDir . '/restart/state.json';
        $temporaryFile = $tmpDir . '/restart/state.json.123.tmp';
        file_put_contents($stateFile, '{}');
        file_put_contents($temporaryFile, '{}');

        try {
            Worker::$command = 'start';
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('isDebug')->willReturn(false);
            $kernel->method('getProjectDir')->willReturn($tmpDir);
            $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));

            $config = [
                'pid_file' => $tmpDir . '/workerman.pid',
                'log_file' => $tmpDir . '/workerman.log',
                'stdout_file' => $tmpDir . '/workerman.stdout.log',
                'stop_timeout' => 2,
                'max_package_size' => 1024,
                'user' => null,
                'group' => null,
                'restart' => ['delay' => 1, 'max_delay' => 60, 'max_failures' => 10, 'healthy_after' => 30],
                'servers' => [],
                'reload_strategy' => [
                    'file_monitor' => ['active' => false, 'source_dir' => [], 'file_pattern' => []],
                ],
            ];

            $this->invokeRunnerMethod($runner, 'applyWorkermanConfig', $config);
            $this->invokeRunnerMethod($runner, 'createWorkers', $config, [], []);

            $this->assertFileDoesNotExist($stateFile);
            $this->assertFileDoesNotExist($temporaryFile);
            $this->assertDirectoryExists($tmpDir . '/restart');

            file_put_contents($stateFile, '{}');
            $onMasterReload = Worker::$onMasterReload;
            $this->assertInstanceOf(\Closure::class, $onMasterReload);
            $onMasterReload();
            $this->assertFileDoesNotExist($stateFile);
        } finally {
            Worker::$command = $command;
            Worker::$onMasterReload = $previousOnMasterReload;
            Worker::$pidFile = $previousPidFile;
            Worker::$stdoutFile = $previousStdoutFile;
            Worker::$statusFile = $previousStatusFile;
            Worker::$stopTimeout = $previousStopTimeout;
            $this->restoreWorkerState($saved);
            foreach (glob($tmpDir . '/restart/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($tmpDir . '/restart');
            @unlink($tmpDir . '/workerman.pid');
            @unlink($tmpDir . '/workerman.log');
            @unlink($tmpDir . '/workerman.stdout.log');
            @unlink($tmpDir . '/workerman.status');
            @rmdir($tmpDir);
        }
    }

    public function testCreateWorkersWithMultipleServersCreatesServerWorkers(): void
    {
        $saved = $this->saveWorkerState();

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('isDebug')->willReturn(true);
            $kernel->method('getProjectDir')->willReturn('/tmp');
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'servers' => [
                    ['name' => 'api', 'listen' => 'http://0.0.0.0:8080'],
                    ['name' => 'admin', 'listen' => 'http://0.0.0.0:8081'],
                ],
                'user' => null,
                'group' => null,
                'reload_strategy' => [
                    'file_monitor' => ['active' => false, 'source_dir' => [], 'file_pattern' => []],
                ],
            ];

            $beforeCount = count($this->getWorkersProperty());
            $this->invokeRunnerMethod($runner, 'createWorkers', $config, [], []);
            $afterCount = count($this->getWorkersProperty());

            $this->assertSame($beforeCount + 2, $afterCount, 'Should create exactly 2 ServerWorkers (one per server config)');
        } finally {
            $this->restoreWorkerState($saved);
        }
    }

    public function testConfigureMasterWorkerSetsGracefulSigterm(): void
    {
        $enabledProperty = new \ReflectionProperty(MasterWorker::class, 'gracefulSigterm');
        $timeoutProperty = new \ReflectionProperty(MasterWorker::class, 'gracefulStopTimeout');
        $previousEnabled = $enabledProperty->getValue();
        $previousTimeout = $timeoutProperty->getValue();

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));

            $this->invokeRunnerMethod($runner, 'configureMasterWorker', [
                'graceful_sigterm' => true,
                'graceful_stop_timeout' => 7,
            ]);

            self::assertTrue($enabledProperty->getValue());
            self::assertSame(7, $timeoutProperty->getValue());
        } finally {
            $enabledProperty->setValue(null, $previousEnabled);
            $timeoutProperty->setValue(null, $previousTimeout);
        }
    }

    public function testApplyWorkermanConfigRejectsStreamLogFile(): void
    {
        $saved = $this->saveWorkerState();
        $tmpDir = sys_get_temp_dir() . '/workerman_runner_stream_log_' . uniqid();
        mkdir($tmpDir, 0700, true);

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('getProjectDir')->willReturn($tmpDir);
            $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('cannot be a stream path "php://stderr"');

            $this->invokeRunnerMethod($runner, 'applyWorkermanConfig', [
                'pid_file' => $tmpDir . '/workerman.pid',
                'log_file' => 'php://stderr',
                'stdout_file' => $tmpDir . '/workerman.stdout.log',
                'stop_timeout' => 2,
                'max_package_size' => 1024,
            ]);
        } finally {
            $this->restoreWorkerState($saved);
            $this->removeDir($tmpDir);
        }
    }

    public function testConfigSetsConnectionTimeouts(): void
    {
        $saved = $this->saveWorkerState();
        $tmpDir = sys_get_temp_dir() . '/workerman_runner_test_' . uniqid();
        mkdir($tmpDir, 0700, true);

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('isDebug')->willReturn(true);
            $kernel->method('getProjectDir')->willReturn('/tmp');
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'servers' => [
                    ['name' => 'timeout-test', 'listen' => 'http://0.0.0.0:8085'],
                ],
                'user' => null,
                'group' => null,
                'reload_strategy' => [
                    'file_monitor' => ['active' => false, 'source_dir' => [], 'file_pattern' => []],
                ],
                'connection_timeout' => 30,
                'keepalive_timeout' => 10,
            ];

            $this->invokeRunnerMethod($runner, 'createWorkers', $config, [], []);

            $workers = $this->getWorkersProperty();
            $found = false;
            foreach ($workers as $w) {
                if ($w->name === '[Server] timeout-test') {
                    $this->assertNotNull($w->onConnect, 'onConnect should be set for timeout handling');
                    $found = true;
                    break;
                }
            }
            $this->assertTrue($found, 'Worker with timeout config should exist');
        } finally {
            $this->restoreWorkerState($saved);
            $this->removeDir($tmpDir);
        }
    }

    public function testConfigWithZeroTimeoutsDisablesSweeper(): void
    {
        $saved = $this->saveWorkerState();
        $timerEventRef = new \ReflectionProperty(Timer::class, 'event');
        $savedTimerEvent = $timerEventRef->getValue();
        $eventLoop = new Select();
        Timer::init($eventLoop);

        $tmpDir = sys_get_temp_dir() . '/workerman_runner_test_' . uniqid();
        mkdir($tmpDir, 0700, true);
        Worker::$logFile = $tmpDir . '/workerman.log';

        $openedStream = false;
        if (Worker::$outputStream === null) {
            $stream = fopen('php://memory', 'w');
            if ($stream === false) {
                throw new \RuntimeException('Failed to open memory stream');
            }
            Worker::$outputStream = $stream;
            $openedStream = true;
        }

        try {
            $handler = $this->getMockBuilder(StaticFileHandlerInterface::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['withStaticFileConfig', 'withRootDirectory'])
                ->addMethods(['__invoke'])
                ->getMock();

            $container = $this->createMock(ContainerInterface::class);
            $container->method('get')->with('workerman.http_request_handler')->willReturn($handler);

            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('boot');
            $kernel->method('getContainer')->willReturn($container);

            $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));

            $config = [
                'servers' => [
                    ['name' => 'zero-timeout-test', 'listen' => 'http://0.0.0.0:8085'],
                ],
                'user' => null,
                'group' => null,
                'reload_strategy' => [
                    'file_monitor' => ['active' => false, 'source_dir' => [], 'file_pattern' => []],
                ],
                'connection_timeout' => 0,
                'keepalive_timeout' => 0,
            ];

            $this->invokeRunnerMethod($runner, 'createWorkers', $config, [], []);

            $workers = $this->getWorkersProperty();
            $found = false;
            foreach ($workers as $w) {
                if ($w->name === '[Server] zero-timeout-test') {
                    $onWorkerStart = $w->onWorkerStart;
                    $this->assertNotNull($onWorkerStart);
                    $onWorkerStart($w);
                    $this->assertSame(0, $eventLoop->getTimerCount(), 'zero timeouts must flow through as disabled: no sweeper armed');
                    $found = true;
                    break;
                }
            }
            $this->assertTrue($found, 'Worker with zero timeout config should exist');
        } finally {
            Timer::delAll();
            $timerEventRef->setValue(null, $savedTimerEvent);
            if ($openedStream) {
                fclose($stream);
            }
            $this->restoreWorkerState($saved);
            $this->removeDir($tmpDir);
        }
    }

    public function testCreateWorkersWithSchedulerCreatesSchedulerWorker(): void
    {
        $saved = $this->saveWorkerState();

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('isDebug')->willReturn(true);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'servers' => [],
                'user' => null,
                'group' => null,
                'reload_strategy' => [
                    'file_monitor' => ['active' => false, 'source_dir' => [], 'file_pattern' => []],
                ],
            ];
            $schedulerConfig = ['task1' => ['schedule' => '* * * * *', 'name' => 'test-task']];

            $beforeCount = count($this->getWorkersProperty());
            $this->invokeRunnerMethod($runner, 'createWorkers', $config, $schedulerConfig, []);
            $afterCount = count($this->getWorkersProperty());

            $this->assertSame($beforeCount + 1, $afterCount, 'Should create SchedulerWorker when scheduler config is non-empty');
        } finally {
            $this->restoreWorkerState($saved);
        }
    }

    public function testDisabledSchedulerAndProcessesCreateNoWorker(): void
    {
        $saved = $this->saveWorkerState();

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('isDebug')->willReturn(true);
            $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));
            $config = [
                'servers' => [],
                'user' => null,
                'group' => null,
                'reload_strategy' => [
                    'file_monitor' => ['active' => false, 'source_dir' => [], 'file_pattern' => []],
                ],
                'scheduler' => ['enabled' => false],
                'processes' => ['enabled' => false],
            ];

            $beforeCount = count($this->getWorkersProperty());
            $this->invokeRunnerMethod($runner, 'createWorkers', $config, ['task' => ['schedule' => '1 second']], ['process' => ['processes' => 1]]);
            $this->assertCount($beforeCount, $this->getWorkersProperty());

            $config['processes']['enabled'] = true;
            $this->invokeRunnerMethod($runner, 'createWorkers', $config, ['task' => ['schedule' => '1 second']], ['process' => ['processes' => 1]]);
            $this->assertCount($beforeCount + 1, $this->getWorkersProperty());
        } finally {
            $this->restoreWorkerState($saved);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith([0, 0o750])]
    #[\PHPUnit\Framework\Attributes\TestWith([1, 0o751])]
    public function testOnlyARestartDelayOpensTheRuntimeDirectoryForTheSchedulerAndProcesses(int $delay, int $mode): void
    {
        if (\posix_geteuid() === 0) {
            self::markTestSkipped('root prepares the directory in another way.');
        }

        $saved = $this->saveWorkerState();
        $dir = \sys_get_temp_dir() . '/workerman_runner_mode_' . \bin2hex(\random_bytes(6));
        \mkdir($dir, 0700);
        \chmod($dir, 0o750);
        $account = \posix_getpwuid(\posix_geteuid());
        self::assertIsArray($account);

        try {
            $runner = new Runner(new KernelFactory(fn(): KernelInterface => $this->createMock(KernelInterface::class), []));
            $config = [
                'servers' => [],
                'pid_file' => $dir . '/workerman.pid',
                'user' => $account['name'],
                'group' => null,
                'restart' => ['delay' => $delay],
                'reload_strategy' => [
                    'file_monitor' => ['active' => false, 'source_dir' => [], 'file_pattern' => []],
                ],
            ];

            $this->invokeRunnerMethod($runner, 'createWorkers', $config, ['task' => ['schedule' => '1 second']], ['process' => ['processes' => 1]]);

            \clearstatcache();
            self::assertSame($mode, \fileperms($dir) & 0o777);
        } finally {
            $this->restoreWorkerState($saved);
            @\rmdir($dir . '/restart');
            \rmdir($dir);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['start'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['restart'])]
    public function testStartAndRestartForgetTheImmediateRuns(string $command): void
    {
        $saved = $this->saveWorkerState();
        $argv = $GLOBALS['argv'];
        $dir = \sys_get_temp_dir() . '/workerman_runner_immediate_' . \bin2hex(\random_bytes(6));
        \mkdir($dir, 0700);
        $marker = $dir . '/workerman.task.0123.immediate';
        \file_put_contents($marker, '1');

        try {
            $GLOBALS['argv'] = ['index.php', $command];
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('getProjectDir')->willReturn($dir);
            $runner = new Runner(new KernelFactory(fn(): KernelInterface => $kernel, []));
            $config = [
                'servers' => [],
                'user' => null,
                'group' => null,
                'pid_file' => $dir . '/workerman.pid',
                'reload_strategy' => [
                    'file_monitor' => ['active' => false, 'source_dir' => [], 'file_pattern' => []],
                ],
            ];

            $this->invokeRunnerMethod($runner, 'createWorkers', $config, [], []);

            $this->assertFileDoesNotExist($marker);
        } finally {
            $GLOBALS['argv'] = $argv;
            @\unlink($marker);
            @\rmdir($dir);
            $this->restoreWorkerState($saved);
        }
    }

    public function testCreateWorkersWithoutSchedulerDoesNotCreateSchedulerWorker(): void
    {
        $saved = $this->saveWorkerState();

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('isDebug')->willReturn(true);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'servers' => [],
                'user' => null,
                'group' => null,
                'reload_strategy' => [
                    'file_monitor' => ['active' => false, 'source_dir' => [], 'file_pattern' => []],
                ],
            ];

            $beforeCount = count($this->getWorkersProperty());
            $this->invokeRunnerMethod($runner, 'createWorkers', $config, [], []);
            $afterCount = count($this->getWorkersProperty());

            $this->assertSame($beforeCount, $afterCount, 'Should not create SchedulerWorker when scheduler config is empty');
        } finally {
            $this->restoreWorkerState($saved);
        }
    }

    public function testCreateWorkersWithSupervisorCreatesSupervisorWorker(): void
    {
        $saved = $this->saveWorkerState();

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('isDebug')->willReturn(true);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'servers' => [],
                'user' => null,
                'group' => null,
                'reload_strategy' => [
                    'file_monitor' => ['active' => false, 'source_dir' => [], 'file_pattern' => []],
                ],
            ];
            $processConfig = ['process1' => ['processes' => 1]];

            $beforeCount = count($this->getWorkersProperty());
            $this->invokeRunnerMethod($runner, 'createWorkers', $config, [], $processConfig);
            $afterCount = count($this->getWorkersProperty());

            $this->assertSame($beforeCount + 1, $afterCount, 'Should create SupervisorWorker when process config is non-empty');
        } finally {
            $this->restoreWorkerState($saved);
        }
    }

    public function testCreateWorkersWithoutSupervisorDoesNotCreateSupervisorWorker(): void
    {
        $saved = $this->saveWorkerState();

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('isDebug')->willReturn(true);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'servers' => [],
                'user' => null,
                'group' => null,
                'reload_strategy' => [
                    'file_monitor' => ['active' => false, 'source_dir' => [], 'file_pattern' => []],
                ],
            ];

            $beforeCount = count($this->getWorkersProperty());
            $this->invokeRunnerMethod($runner, 'createWorkers', $config, [], []);
            $afterCount = count($this->getWorkersProperty());

            $this->assertSame($beforeCount, $afterCount, 'Should not create SupervisorWorker when process config is empty');
        } finally {
            $this->restoreWorkerState($saved);
        }
    }

    public function testCreateWorkersWithFileMonitorCreatesFileMonitorWorker(): void
    {
        $saved = $this->saveWorkerState();

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('isDebug')->willReturn(true);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'servers' => [],
                'user' => null,
                'group' => null,
                'reload_strategy' => [
                    'file_monitor' => [
                        'active' => true,
                        'source_dir' => ['/src'],
                        'file_pattern' => ['*.php'],
                    ],
                ],
            ];

            $beforeCount = count($this->getWorkersProperty());
            $this->invokeRunnerMethod($runner, 'createWorkers', $config, [], []);
            $afterCount = count($this->getWorkersProperty());

            $this->assertSame($beforeCount + 1, $afterCount, 'Should create FileMonitorWorker when file_monitor is active');
        } finally {
            $this->restoreWorkerState($saved);
        }
    }

    public function testCreateWorkersForwardsFileMonitorPollingTuning(): void
    {
        $saved = $this->saveWorkerState();

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('isDebug')->willReturn(true);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'servers' => [],
                'user' => null,
                'group' => null,
                'reload_strategy' => [
                    'file_monitor' => [
                        'active' => true,
                        'source_dir' => ['/src'],
                        'file_pattern' => ['*.php'],
                        'polling_interval' => 7,
                        'max_files_per_tick' => 250,
                    ],
                ],
            ];

            $before = $this->getWorkersProperty();
            $this->invokeRunnerMethod($runner, 'createWorkers', $config, [], []);
            $new = array_diff_key($this->getWorkersProperty(), $before);

            self::assertCount(1, $new, 'Expected exactly one new FileMonitorWorker');
            $worker = reset($new);
            self::assertInstanceOf(Worker::class, $worker);
            self::assertSame('[FileMonitor]', $worker->name);

            $callable = $worker->onWorkerStart;
            self::assertInstanceOf(\Closure::class, $callable);
            $vars = (new \ReflectionFunction($callable))->getStaticVariables();

            self::assertSame(7, $vars['pollingInterval']);
            self::assertSame(250, $vars['maxFilesPerTick']);
        } finally {
            $this->restoreWorkerState($saved);
        }
    }

    public function testCreateWorkersWithFileMonitorInactiveDoesNotCreateFileMonitorWorker(): void
    {
        $saved = $this->saveWorkerState();

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('isDebug')->willReturn(true);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'servers' => [],
                'user' => null,
                'group' => null,
                'reload_strategy' => [
                    'file_monitor' => [
                        'active' => false,
                        'source_dir' => ['/src'],
                        'file_pattern' => ['*.php'],
                    ],
                ],
            ];

            $beforeCount = count($this->getWorkersProperty());
            $this->invokeRunnerMethod($runner, 'createWorkers', $config, [], []);
            $afterCount = count($this->getWorkersProperty());

            $this->assertSame($beforeCount, $afterCount, 'Should not create FileMonitorWorker when file_monitor is inactive');
        } finally {
            $this->restoreWorkerState($saved);
        }
    }

    public function testCreateWorkersWithAllConfigsCreatesCorrectWorkerCount(): void
    {
        $saved = $this->saveWorkerState();

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('isDebug')->willReturn(true);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'servers' => [
                    ['name' => 'api', 'listen' => 'http://0.0.0.0:8080'],
                    ['name' => 'admin', 'listen' => 'http://0.0.0.0:8081'],
                ],
                'user' => null,
                'group' => null,
                'reload_strategy' => [
                    'file_monitor' => [
                        'active' => true,
                        'source_dir' => ['/src'],
                        'file_pattern' => ['*.php'],
                    ],
                ],
            ];
            $schedulerConfig = ['task1' => ['schedule' => '* * * * *', 'name' => 'test']];
            $processConfig = ['process1' => ['processes' => 1]];

            $beforeCount = count($this->getWorkersProperty());
            $this->invokeRunnerMethod($runner, 'createWorkers', $config, $schedulerConfig, $processConfig);
            $afterCount = count($this->getWorkersProperty());

            $this->assertSame($beforeCount + 5, $afterCount, 'Should create 2 servers + 1 scheduler + 1 file monitor + 1 supervisor = 5 new Worker instances');
        } finally {
            $this->restoreWorkerState($saved);
        }
    }

    public function testCreateWorkersSkipsFileMonitorInPharMode(): void
    {
        $saved = $this->saveWorkerState();
        $tmpDir = sys_get_temp_dir() . '/workerman_runner_phar_' . uniqid();
        mkdir($tmpDir, 0700, true);
        Worker::$logFile = $tmpDir . '/workerman.log';
        $outputStream = fopen('php://memory', 'w');
        self::assertIsResource($outputStream);
        Worker::$outputStream = $outputStream;

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('isDebug')->willReturn(true);
            $kernel->method('getProjectDir')->willReturn($tmpDir);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new PharModeRunner($kernelFactory);

            $config = [
                'servers' => [],
                'pid_file' => $tmpDir . '/workerman.pid',
                'user' => null,
                'group' => null,
                'reload_strategy' => [
                    'file_monitor' => [
                        'active' => true,
                        'source_dir' => ['/src'],
                        'file_pattern' => ['*.php'],
                    ],
                ],
            ];

            $beforeCount = count($this->getWorkersProperty());
            $this->invokeRunnerMethod($runner, 'createWorkers', $config, [], []);
            $afterCount = count($this->getWorkersProperty());

            $this->assertSame($beforeCount, $afterCount, 'PHAR mode must not create a FileMonitorWorker');
            $log = (string) file_get_contents($tmpDir . '/workerman.log');
            $this->assertStringContainsString('File monitor is disabled in PHAR mode', $log);
        } finally {
            $this->restoreWorkerState($saved);
            if (is_resource($outputStream)) {
                fclose($outputStream);
            }
            $this->removeDir($tmpDir);
        }
    }

    public function testCreateConfigLoader(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn('/tmp/project');
        $kernel->method('getCacheDir')->willReturn('/tmp/project/var/cache/test');
        $kernel->method('getEnvironment')->willReturn('test');
        $kernel->method('isDebug')->willReturn(false);

        $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
        $runner = new Runner($kernelFactory);

        $loader = $this->invokeRunnerMethod($runner, 'createConfigLoader');

        $this->assertInstanceOf(ConfigLoader::class, $loader);
    }

    public function testConfigLoaderLogsFailOpenWarningViaInjectedLogger(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var array<int, array{level: string, message: string}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message];
            }
        };

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn('/tmp/project');
        $kernel->method('getCacheDir')->willReturn('/tmp/project/var/cache/test');
        $kernel->method('getEnvironment')->willReturn('test');
        $kernel->method('isDebug')->willReturn(false);

        $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
        $runner = new Runner($kernelFactory, CacheWarmupTimeoutConfig::DEFAULT, $logger);

        $loader = $this->invokeRunnerMethod($runner, 'createConfigLoader');

        $missingPath = '/tmp/project/var/cache/test/workerman/does-not-exist.php';
        $triggered = null;
        set_error_handler(
            static function (int $severity, string $message) use (&$triggered): bool {
                $triggered = $message;

                return true;
            },
            \E_USER_WARNING,
        );

        try {
            (new \ReflectionMethod(ConfigLoader::class, 'validateCacheFilePermissions'))
                ->invoke($loader, $missingPath);
        } finally {
            restore_error_handler();
        }

        $this->assertSame(null, $triggered, 'fail-open path must not raise E_USER_WARNING when a logger is injected');
        $this->assertCount(1, $logger->records, 'injected logger must receive the fail-open warning');
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertStringContainsString($missingPath, $logger->records[0]['message']);
    }

    public function testGetCacheDirUsesDefaultFromKernel(): void
    {
        $savedEnv = $_SERVER['APP_CACHE_DIR'] ?? null;
        $_SERVER['APP_CACHE_DIR'] = null;

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('getProjectDir')->willReturn('/tmp/project');
            $kernel->method('getCacheDir')->willReturn('/tmp/project/var/custom_cache/test');
            $kernel->method('getEnvironment')->willReturn('test');
            $kernel->method('isDebug')->willReturn(false);

            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $cacheDir = $this->invokeRunnerMethod($runner, 'getCacheDir');

            $this->assertSame('/tmp/project/var/custom_cache/test', $cacheDir);
        } finally {
            $_SERVER['APP_CACHE_DIR'] = $savedEnv;
        }
    }

    public function testGetCacheDirUsesEnvOverride(): void
    {
        $savedEnv = $_SERVER['APP_CACHE_DIR'] ?? null;
        $_SERVER['APP_CACHE_DIR'] = '/custom/cache';

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('getProjectDir')->willReturn('/tmp/project');
            $kernel->method('getCacheDir')->willReturn('/tmp/project/var/cache');
            $kernel->method('getEnvironment')->willReturn('prod');

            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $cacheDir = $this->invokeRunnerMethod($runner, 'getCacheDir');

            $this->assertSame('/custom/cache/prod', $cacheDir);
        } finally {
            $_SERVER['APP_CACHE_DIR'] = $savedEnv;
        }
    }

    public function testCreateConfigLoaderSeesAppCacheDirSetByTheLazyKernelFactory(): void
    {
        $hadAppCacheDir = \array_key_exists('APP_CACHE_DIR', $_SERVER);
        $savedAppCacheDir = $_SERVER['APP_CACHE_DIR'] ?? null;
        unset($_SERVER['APP_CACHE_DIR']);

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('getProjectDir')->willReturn('/tmp/project');
            $kernel->method('getEnvironment')->willReturn('test');
            $kernel->method('isDebug')->willReturn(false);

            $kernelFactory = new KernelFactory(static function () use ($kernel): KernelInterface {
                $_SERVER['APP_CACHE_DIR'] = '/tmp/project/var/cache/ports-18888-19999-19991-abc';

                return $kernel;
            }, []);

            $loader = $this->invokeRunnerMethod(new Runner($kernelFactory), 'createConfigLoader');
            $cache = (new \ReflectionProperty(ConfigLoader::class, 'cache'))->getValue($loader);
            if (!$cache instanceof \Symfony\Component\Config\ConfigCache) {
                self::fail('ConfigLoader must hold a ConfigCache');
            }

            self::assertSame(
                '/tmp/project/var/cache/ports-18888-19999-19991-abc/test/workerman/config.cache.php',
                $cache->getPath(),
            );
        } finally {
            if ($hadAppCacheDir && \is_string($savedAppCacheDir)) {
                $_SERVER['APP_CACHE_DIR'] = $savedAppCacheDir;
            } else {
                unset($_SERVER['APP_CACHE_DIR']);
            }
        }
    }

    public function testGetCacheDirSeesAppCacheDirSetByTheLazyKernelFactory(): void
    {
        $hadAppCacheDir = \array_key_exists('APP_CACHE_DIR', $_SERVER);
        $savedAppCacheDir = $_SERVER['APP_CACHE_DIR'] ?? null;
        unset($_SERVER['APP_CACHE_DIR']);

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernel->method('getProjectDir')->willReturn('/tmp/project');
            $kernel->method('getEnvironment')->willReturn('test');
            $kernel->method('isDebug')->willReturn(false);

            $kernelFactory = new KernelFactory(static function () use ($kernel): KernelInterface {
                $_SERVER['APP_CACHE_DIR'] = '/tmp/project/var/cache/ports-18888-19999-19991-abc';

                return $kernel;
            }, []);

            $cacheDir = $this->invokeRunnerMethod(new Runner($kernelFactory), 'getCacheDir');

            self::assertSame(
                '/tmp/project/var/cache/ports-18888-19999-19991-abc/test',
                $cacheDir,
            );
        } finally {
            if ($hadAppCacheDir && \is_string($savedAppCacheDir)) {
                $_SERVER['APP_CACHE_DIR'] = $savedAppCacheDir;
            } else {
                unset($_SERVER['APP_CACHE_DIR']);
            }
        }
    }

    public function testApplyWorkermanConfigCreatesDirectoriesWithMode0700(): void
    {
        $saved = $this->saveWorkerState();
        $tmpDir = sys_get_temp_dir() . '/workerman_runner_test_' . uniqid();
        if (!is_dir($tmpDir)) {
            mkdir($tmpDir, 0700, true);
        }

        try {
            $kernel = $this->createMock(KernelInterface::class);
            $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);
            $runner = new Runner($kernelFactory);

            $config = [
                'pid_file' => $tmpDir . '/run/workerman.pid',
                'log_file' => $tmpDir . '/log/workerman.log',
                'stdout_file' => $tmpDir . '/log/workerman.stdout.log',
                'stop_timeout' => 5,
                'max_package_size' => 10 * 1024 * 1024,
            ];

            $this->invokeRunnerMethod($runner, 'applyWorkermanConfig', $config);

            $this->assertTrue(is_dir($tmpDir . '/run'), 'PID directory must exist');
            $this->assertTrue(is_dir($tmpDir . '/log'), 'Log directory must exist');

            $pidDirPerms = fileperms($tmpDir . '/run') & 0777;
            $logDirPerms = fileperms($tmpDir . '/log') & 0777;

            $this->assertSame(0700, $pidDirPerms, 'PID directory must have mode 0700');
            $this->assertSame(0700, $logDirPerms, 'Log directory must have mode 0700');
        } finally {
            $this->restoreWorkerState($saved);
            $this->removeDir($tmpDir);
        }
    }

    /**
     * @return array<string, Worker>
     */
    private function getWorkersProperty(): array
    {
        $ref = new \ReflectionProperty(Worker::class, 'workers');

        return $ref->getValue();
    }

    private function removeDir(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            if ($file->isDir()) {
                rmdir($file->getRealPath());
            } else {
                unlink($file->getRealPath());
            }
        }

        rmdir($path);
    }

    /**
     * @return array{stdout: string, stderr: string}
     */
    private function runIsolatedTest(string $testName): array
    {
        $this->assertFileExists(self::RUNNER_SCRIPT, 'Test runner script must exist');

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open(
            [
                ...IsolatedPhp::command(),
                self::RUNNER_SCRIPT,
                $testName,
            ],
            $descriptors,
            $pipes,
        );

        $this->assertIsResource($process, 'Failed to start isolated test process');

        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        $this->assertSame(
            0,
            $exitCode,
            sprintf(
                "Isolated test '%s' failed (exit code %d):\nstdout: %s\nstderr: %s",
                $testName,
                $exitCode,
                $stdout,
                $stderr,
            ),
        );

        self::assertStringContainsString('PASS', (string) $stdout);

        return ['stdout' => (string) $stdout, 'stderr' => (string) $stderr];
    }
}

final readonly class ForkFailureRunner extends Runner
{
    protected function fork(): int
    {
        return -1;
    }
}

final readonly class FastChildRunner extends Runner
{
    protected function fork(): int
    {
        $pid = \pcntl_fork();
        if ($pid === 0) {
            \posix_kill((int) \getmypid(), \SIGKILL);
            exit(0);
        }

        return $pid;
    }
}

final readonly class WaitFailedRunner extends Runner
{
    protected function fork(): int
    {
        return \posix_getpid();
    }
}

final readonly class UnexpectedSignalRunner extends Runner
{
    protected function fork(): int
    {
        $pid = \pcntl_fork();
        if ($pid === 0) {
            \pcntl_signal(\SIGUSR1, \SIG_DFL);
            \posix_kill((int) \getmypid(), \SIGUSR1);
            exit(0);
        }

        return $pid;
    }
}

final readonly class GrpcLoadedRunner extends Runner
{
    protected static function grpcLoaded(): bool
    {
        return true;
    }
}

final readonly class GrpcNotLoadedRunner extends Runner
{
    protected static function grpcLoaded(): bool
    {
        return false;
    }
}

final readonly class PharModeRunner extends Runner
{
    protected function isPhar(): bool
    {
        return true;
    }
}

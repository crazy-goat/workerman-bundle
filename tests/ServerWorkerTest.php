<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Exception\InvalidListenAddressException;
use CrazyGoat\WorkermanBundle\Exception\InvalidMiddlewareException;
use CrazyGoat\WorkermanBundle\Exception\UnsupportedListenSchemeException;
use CrazyGoat\WorkermanBundle\Exception\WorkerStartException;
use CrazyGoat\WorkermanBundle\Http\HttpRequestHandler;
use CrazyGoat\WorkermanBundle\Http\MiddlewareDispatchInterface;
use CrazyGoat\WorkermanBundle\Http\OutputCapture;
use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Http\Response\ResponseConverter;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\DefaultResponseStrategy;
use CrazyGoat\WorkermanBundle\Http\StaticFileHandlerInterface;
use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
use CrazyGoat\WorkermanBundle\Middleware\SymfonyController;
use CrazyGoat\WorkermanBundle\Reboot\Strategy\RebootStrategyInterface;
use CrazyGoat\WorkermanBundle\Util\PathHash;
use CrazyGoat\WorkermanBundle\Utils;
use CrazyGoat\WorkermanBundle\Worker\ServerWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Workerman\Connection\TcpConnection;
use Workerman\Events\Select;
use Workerman\Protocols\Http;
use Workerman\Timer;
use Workerman\Worker;

final class ServerWorkerTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/workerman-test-' . uniqid();
        mkdir($this->tempDir, 0755, true);

        Timer::init(new Select());

        if (Worker::$outputStream === null) {
            $stream = fopen('php://memory', 'w');
            if ($stream === false) {
                throw new \RuntimeException('Failed to open memory stream');
            }
            Worker::$outputStream = $stream;
        }

        $logFile = new \ReflectionProperty(Worker::class, 'logFile');
        $logFile->setValue(null, $this->tempDir . '/workerman.log');
    }

    protected function tearDown(): void
    {
        OutputCapture::stop();
        Timer::delAll();

        if (is_dir($this->tempDir)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            @rmdir($this->tempDir);
        }
    }

    private function createKernelFactory(): KernelFactory
    {
        $kernel = $this->createMock(KernelInterface::class);
        return new KernelFactory(
            fn(): \PHPUnit\Framework\MockObject\MockObject => $kernel,
            [],
        );
    }

    public function testMissingCertThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('local_cert');

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'test-server',
                'listen' => 'https://0.0.0.0:8443',
                'local_pk' => $this->tempDir . '/key.pem',
            ],
        );
    }

    public function testMissingKeyThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('local_pk');

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'test-server',
                'listen' => 'https://0.0.0.0:8443',
                'local_cert' => $this->tempDir . '/cert.pem',
            ],
        );
    }

    public function testUnreadableCertThrowsException(): void
    {
        if (\function_exists('posix_getuid') && \posix_getuid() === 0) {
            $this->markTestSkipped('Permission test cannot work as root');
        }

        $certFile = $this->tempDir . '/unreadable_cert.pem';
        touch($certFile);
        chmod($certFile, 0000);
        $keyFile = $this->tempDir . '/key.pem';
        touch($keyFile);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not readable');

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'test-server',
                'listen' => 'https://0.0.0.0:8443',
                'local_cert' => $certFile,
                'local_pk' => $keyFile,
            ],
        );
    }

    public function testUnreadableKeyThrowsException(): void
    {
        if (\function_exists('posix_getuid') && \posix_getuid() === 0) {
            $this->markTestSkipped('Permission test cannot work as root');
        }

        $certFile = $this->tempDir . '/cert.pem';
        touch($certFile);
        $keyFile = $this->tempDir . '/unreadable_key.pem';
        touch($keyFile);
        chmod($keyFile, 0000);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not readable');

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'test-server',
                'listen' => 'https://0.0.0.0:8443',
                'local_cert' => $certFile,
                'local_pk' => $keyFile,
            ],
        );
    }

    public function testReusePortTrueIsAppliedToWorker(): void
    {
        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'reuse-port-true-935',
                'listen' => 'http://127.0.0.1:8081',
                'reuse_port' => true,
            ],
        );

        $worker = $this->findWorkerByName('[Server] reuse-port-true-935');
        $this->assertNotNull($worker, 'ServerWorker should accept reuse_port=true');
        $this->assertTrue($worker->reusePort, 'reuse_port=true must be copied to the Worker');
    }

    public function testReusePortFalseIsAppliedToWorker(): void
    {
        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'reuse-port-false-935',
                'listen' => 'http://127.0.0.1:8082',
                'reuse_port' => false,
            ],
        );

        $worker = $this->findWorkerByName('[Server] reuse-port-false-935');
        $this->assertNotNull($worker, 'ServerWorker should accept reuse_port=false');
        $this->assertFalse($worker->reusePort, 'reuse_port=false must be copied to the Worker');
    }

    public function testReusePortDefaultsToFalse(): void
    {
        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'reuse-port-default-935',
                'listen' => 'http://127.0.0.1:8083',
            ],
        );

        $worker = $this->findWorkerByName('[Server] reuse-port-default-935');
        $this->assertNotNull($worker, 'ServerWorker should work without reuse_port key');
        $this->assertFalse($worker->reusePort, 'reuse_port must default to false');
    }

    public function testWorkerCopiesUserGroupCountTransportAndListenAddress(): void
    {
        new ServerWorker(
            $this->createKernelFactory(),
            'www-data',
            'www-data',
            [
                'name' => 'worker-settings-935',
                'listen' => 'http://127.0.0.1:8088',
                'processes' => 4,
            ],
        );

        $worker = $this->findWorkerByName('[Server] worker-settings-935');
        $this->assertNotNull($worker);
        $this->assertSame('www-data', $worker->user);
        $this->assertSame('www-data', $worker->group);
        $this->assertSame(4, $worker->count);
        $this->assertSame('tcp', $worker->transport);
        $this->assertSame('http://127.0.0.1:8088', $worker->getSocketName());
    }

    public function testWorkerDefaultsProcessesToDoubleCpuCount(): void
    {
        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'worker-defaults-935',
                'listen' => 'http://127.0.0.1:8089',
            ],
        );

        $worker = $this->findWorkerByName('[Server] worker-defaults-935');
        $this->assertNotNull($worker);
        $this->assertSame(Utils::cpuCount() * 2, $worker->count, 'processes must default to twice the CPU count');
        $this->assertSame('', $worker->user, 'a missing user must become an empty string');
        $this->assertSame('', $worker->group, 'a missing group must become an empty string');
    }

    public function testNonRegularCertPathThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a regular file');

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'test-server',
                'listen' => 'https://0.0.0.0:8443',
                'local_cert' => $this->tempDir,
                'local_pk' => $this->tempDir . '/key.pem',
            ],
        );
    }

    public function testNonRegularKeyPathThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a regular file');

        $certFile = $this->tempDir . '/cert.pem';
        touch($certFile);

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'test-server',
                'listen' => 'https://0.0.0.0:8443',
                'local_cert' => $certFile,
                'local_pk' => $this->tempDir,
            ],
        );
    }

    public function testSymlinkedCertPathThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must not be a symlink');

        $certFile = $this->tempDir . '/cert.pem';
        touch($certFile);
        $symlink = $this->tempDir . '/cert-symlink.pem';
        symlink($certFile, $symlink);

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'test-server',
                'listen' => 'https://0.0.0.0:8443',
                'local_cert' => $symlink,
                'local_pk' => $this->tempDir . '/key.pem',
            ],
        );
    }

    public function testSymlinkedKeyPathThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must not be a symlink');

        $certFile = $this->tempDir . '/cert.pem';
        touch($certFile);
        $keyFile = $this->tempDir . '/key.pem';
        touch($keyFile);
        $symlink = $this->tempDir . '/key-symlink.pem';
        symlink($keyFile, $symlink);

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'test-server',
                'listen' => 'https://0.0.0.0:8443',
                'local_cert' => $certFile,
                'local_pk' => $symlink,
            ],
        );
    }

    public function testHttpsWorkerUsesSslTransportAndTlsContext(): void
    {
        $certFile = $this->tempDir . '/cert.pem';
        $keyFile = $this->tempDir . '/key.pem';

        $this->generateSelfSignedCert($certFile, $keyFile);

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'ssl-context-935',
                'listen' => 'https://0.0.0.0:8443',
                'local_cert' => $certFile,
                'local_pk' => $keyFile,
                'processes' => 2,
            ],
        );

        $worker = $this->findWorkerByName('[Server] ssl-context-935');
        $this->assertNotNull($worker);
        $this->assertSame('ssl', $worker->transport);
        $this->assertSame('http://0.0.0.0:8443', $worker->getSocketName());
        $this->assertSame(2, $worker->count);

        $sslOptions = $this->getWorkerSocketContextOptions($worker)['ssl'] ?? null;
        if (!\is_array($sslOptions)) {
            $this->fail('An HTTPS worker must create an SSL stream context');
        }

        $this->assertSame(
            ['local_cert' => $certFile, 'local_pk' => $keyFile, 'passphrase' => ''],
            $sslOptions,
            'The TLS context must contain only the configured certificate and key, and no passphrase prompt',
        );
        $this->assertArrayNotHasKey(
            'verify_peer',
            $sslOptions,
            'ServerWorker must not enable client-certificate verification',
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function socketOptionListens(): iterable
    {
        yield 'http' => ['http://[::]:8080'];
        yield 'https' => ['https://[::]:8443'];
        yield 'unix socket' => ['http+unix:///run/socket-1016.sock'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('socketOptionListens')]
    public function testSocketOptionsAreInTheContextNextToTheTlsOptions(string $listen): void
    {
        $certFile = $this->tempDir . '/cert.pem';
        $keyFile = $this->tempDir . '/key.pem';
        $this->generateSelfSignedCert($certFile, $keyFile);

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'socket-1016 ' . $listen,
                'listen' => $listen,
                'local_cert' => $certFile,
                'local_pk' => $keyFile,
                'socket' => ['backlog' => 64, 'ipv6_v6only' => false],
            ],
        );

        $worker = $this->findWorkerByName('[Server] socket-1016 ' . $listen);
        $this->assertNotNull($worker);
        $options = $this->getWorkerSocketContextOptions($worker);
        $this->assertSame(['backlog' => 64, 'ipv6_v6only' => false], $options['socket'] ?? null);
        $this->assertSame(
            str_starts_with($listen, 'https://') ? ['local_cert' => $certFile, 'local_pk' => $keyFile, 'passphrase' => ''] : null,
            $options['ssl'] ?? null,
        );
    }

    public function testWithoutSocketOptionsWorkermanSetsItsBacklog(): void
    {
        new ServerWorker($this->createKernelFactory(), null, null, ['name' => 'plain-1016', 'listen' => 'http://0.0.0.0:8080', 'socket' => []]);

        $worker = $this->findWorkerByName('[Server] plain-1016');
        $this->assertNotNull($worker);
        $this->assertSame(['socket' => ['backlog' => Worker::DEFAULT_BACKLOG]], $this->getWorkerSocketContextOptions($worker));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidSocketOptionsAtRuntime(): iterable
    {
        yield 'zero backlog' => [['backlog' => 0], 'socket.backlog'];
        yield 'negative backlog' => [['backlog' => -1], 'socket.backlog'];
        yield 'backlog that PHP would truncate' => [['backlog' => 2_147_483_648], 'socket.backlog'];
        yield 'string backlog' => [['backlog' => '10'], 'socket.backlog'];
        yield 'string ipv6_v6only' => [['ipv6_v6only' => '0'], 'socket.ipv6_v6only'];
    }

    /**
     * @param array<string, mixed> $socket
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSocketOptionsAtRuntime')]
    public function testInvalidSocketOptionFromAnEnvVarStopsTheStart(array $socket, string $option): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('The "%s" option of the server "test-server"', $option));

        new ServerWorker($this->createKernelFactory(), null, null, ['name' => 'test-server', 'listen' => 'http://0.0.0.0:8080', 'socket' => $socket]);
    }

    public function testMismatchedCertAndKeyThrowsException(): void
    {
        $certFile = $this->tempDir . '/cert.pem';
        $keyFile = $this->tempDir . '/key.pem';
        $otherKeyFile = $this->tempDir . '/other-key.pem';

        $this->generateSelfSignedCert($certFile, $keyFile);
        $this->generatePrivateKey($otherKeyFile);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('do not match');
        $this->expectExceptionMessage($certFile);
        $this->expectExceptionMessage($otherKeyFile);

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'test-server',
                'listen' => 'https://0.0.0.0:8443',
                'local_cert' => $certFile,
                'local_pk' => $otherKeyFile,
            ],
        );
    }

    public function testUnparseableCertThrowsException(): void
    {
        $certFile = $this->tempDir . '/cert.pem';
        $keyFile = $this->tempDir . '/key.pem';

        file_put_contents($certFile, "this is not a certificate\n");
        $this->generatePrivateKey($keyFile);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not a valid X.509 certificate');
        $this->expectExceptionMessage($certFile);

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'test-server',
                'listen' => 'https://0.0.0.0:8443',
                'local_cert' => $certFile,
                'local_pk' => $keyFile,
            ],
        );
    }

    public function testUnparseableKeyThrowsException(): void
    {
        $certFile = $this->tempDir . '/cert.pem';
        $keyFile = $this->tempDir . '/key.pem';

        $this->generateSelfSignedCert($certFile, $keyFile);
        file_put_contents($keyFile, "this is not a private key\n");

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not a valid private key');
        $this->expectExceptionMessage($keyFile);

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'test-server',
                'listen' => 'https://0.0.0.0:8443',
                'local_cert' => $certFile,
                'local_pk' => $keyFile,
            ],
        );
    }

    #[DataProvider('provideWebSocketListenAddresses')]
    public function testWebSocketListenIsRejected(string $listen): void
    {
        $this->expectException(UnsupportedListenSchemeException::class);
        $this->expectExceptionMessage(sprintf(
            'WebSocket listeners (ws://, wss://) are not supported yet in "%s". Use http:// or https://.',
            $listen,
        ));

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'test-server',
                'listen' => $listen,
            ],
        );
    }

    /** @return iterable<string, array{string}> */
    public static function provideWebSocketListenAddresses(): iterable
    {
        yield 'ws' => ['ws://0.0.0.0:8080'];
        yield 'wss' => ['wss://0.0.0.0:8443'];
    }

    #[DataProvider('provideInvalidListenAddresses')]
    public function testInvalidListenAddressIsRejected(string $listen): void
    {
        $this->expectException(InvalidListenAddressException::class);
        $this->expectExceptionMessage(sprintf('Invalid listen address "%s" for server "web"', $listen));

        new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            [
                'name' => 'web',
                'listen' => $listen,
            ],
        );
    }

    /** @return iterable<string, array{string}> */
    public static function provideInvalidListenAddresses(): iterable
    {
        yield 'text port' => ['http://127.0.0.1:abc'];
        yield 'port over the maximum' => ['http://127.0.0.1:70000'];
        yield 'no port' => ['http://127.0.0.1'];
        yield 'empty port' => ['http://127.0.0.1:'];
        yield 'empty host' => ['http://:8080'];
        yield 'wildcard host' => ['http://*:8080'];
        yield 'ipv6 without brackets' => ['http://::1:9000'];
    }

    public function testRestartBackoffRunsBeforeKernelBoot(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects($this->exactly(2))
            ->method('boot')
            ->willThrowException(new \RuntimeException('boot failed'));
        $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);

        $runtimeDir = $this->tempDir . '/runtime';
        mkdir($runtimeDir, 0700, true);

        new ServerWorker(
            $kernelFactory,
            null,
            null,
            ['name' => 'backoff-server', 'listen' => 'http://127.0.0.1:0'],
            0,
            0,
            ['delay' => 1, 'max_delay' => 60, 'max_failures' => 10, 'healthy_after' => 30],
            $runtimeDir,
        );

        $worker = $this->findWorkerByName('[Server] backoff-server');
        $this->assertNotNull($worker);
        $callable = $worker->onWorkerStart;
        $this->assertInstanceOf(\Closure::class, $callable);

        try {
            $callable($worker);
            $this->fail('The kernel boot exception must escape the worker start callback');
        } catch (WorkerStartException $e) {
            $this->assertStringStartsWith('RuntimeException: boot failed in ', $e->getMessage());
        }

        $start = microtime(true);
        try {
            $callable($worker);
            $this->fail('The kernel boot exception must escape the second start too');
        } catch (WorkerStartException $e) {
            $this->assertStringStartsWith('RuntimeException: boot failed in ', $e->getMessage());
        }
        $elapsed = microtime(true) - $start;
        $this->assertGreaterThan(0.8, $elapsed, 'The second start must wait before booting the kernel');

        $stateFiles = glob($runtimeDir . '/restart/*.json');
        $this->assertIsArray($stateFiles);
        $this->assertCount(1, $stateFiles, 'The backoff state must be written before the kernel boots');

        $state = json_decode((string) file_get_contents($stateFiles[0]), true);
        $this->assertIsArray($state);
        $this->assertSame(2, $state['failures']);
    }

    public function testIntentionalReloadForgetsTheFailureCount(): void
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects($this->exactly(2))
            ->method('boot')
            ->willThrowException(new \RuntimeException('boot failed'));
        $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);

        $runtimeDir = $this->tempDir . '/runtime-reload';
        mkdir($runtimeDir, 0700, true);

        new ServerWorker(
            $kernelFactory,
            null,
            null,
            ['name' => 'reload-server', 'listen' => 'http://127.0.0.1:0'],
            0,
            0,
            ['delay' => 1, 'max_delay' => 60, 'max_failures' => 10, 'healthy_after' => 30],
            $runtimeDir,
        );

        $worker = $this->findWorkerByName('[Server] reload-server');
        $this->assertNotNull($worker);
        $callable = $worker->onWorkerStart;
        $this->assertInstanceOf(\Closure::class, $callable);
        $reload = $worker->onWorkerReload;
        $this->assertInstanceOf(\Closure::class, $reload);

        try {
            $callable($worker);
        } catch (\RuntimeException) {
        }

        $reload($worker);

        $start = microtime(true);
        try {
            $callable($worker);
        } catch (\RuntimeException) {
        }
        $this->assertLessThan(0.5, microtime(true) - $start, 'A reload must reset the failure counter');
    }

    public function testConfigureHandlerReturnsCallable(): void
    {
        $handler = $this->getMockBuilder(StaticFileHandlerInterface::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['withStaticFileConfig', 'withRootDirectory'])
            ->addMethods(['__invoke'])
            ->getMock();
        $handler->method('withStaticFileConfig')->willReturnSelf();
        $handler->method('withRootDirectory')->willReturnSelf();

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with('workerman.http_request_handler')->willReturn($handler);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);

        $serverWorker = new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            ['name' => 'test', 'listen' => 'http://127.0.0.1:8080'],
        );

        $result = $this->invokeConfigureHandler($serverWorker, $kernel, [], null);

        $this->assertSame($handler, $result);
    }

    public function testConfigureHandlerResolvesMiddlewares(): void
    {
        $middleware = $this->createMock(MiddlewareInterface::class);

        $handler = $this->getMockBuilder(MiddlewareDispatchInterface::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['withMiddlewares'])
            ->addMethods(['__invoke'])
            ->getMock();
        $handler->expects($this->once())->method('withMiddlewares')->with($middleware);

        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->exactly(2))->method('get')->willReturnMap([
            ['workerman.http_request_handler', $handler],
            ['app.middleware.foo', $middleware],
        ]);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);

        $serverWorker = new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            ['name' => 'test', 'listen' => 'http://127.0.0.1:8080'],
        );

        $result = $this->invokeConfigureHandler(
            $serverWorker,
            $kernel,
            ['middlewares' => ['app.middleware.foo']],
            null,
        );

        $this->assertSame($handler, $result);
    }

    public function testConfigureHandlerThrowsForInvalidMiddleware(): void
    {
        $this->expectException(InvalidMiddlewareException::class);
        $this->expectExceptionMessage('Service "app.middleware.invalid" must implement');

        $invalidService = new \stdClass();

        $handler = $this->getMockBuilder(StaticFileHandlerInterface::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['withStaticFileConfig', 'withRootDirectory'])
            ->addMethods(['__invoke'])
            ->getMock();

        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->exactly(2))->method('get')->willReturnMap([
            ['workerman.http_request_handler', $handler],
            ['app.middleware.invalid', $invalidService],
        ]);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);

        $serverWorker = new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            ['name' => 'test', 'listen' => 'http://127.0.0.1:8080'],
        );

        $this->invokeConfigureHandler(
            $serverWorker,
            $kernel,
            ['middlewares' => ['app.middleware.invalid']],
            null,
        );
    }

    public function testConfigureHandlerConfiguresStaticFiles(): void
    {
        $handler = $this->getMockBuilder(StaticFileHandlerInterface::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['withStaticFileConfig', 'withRootDirectory'])
            ->addMethods(['__invoke'])
            ->getMock();
        $handler->expects($this->once())->method('withStaticFileConfig')
            ->with(['allowed_extensions' => ['css', 'js']])
            ->willReturnSelf();
        $handler->expects($this->once())->method('withRootDirectory')
            ->with('/path/to/public')
            ->willReturnSelf();

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with('workerman.http_request_handler')->willReturn($handler);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);

        $serverWorker = new ServerWorker(
            $this->createKernelFactory(),
            null,
            null,
            ['name' => 'test', 'listen' => 'http://127.0.0.1:8080'],
        );

        $result = $this->invokeConfigureHandler(
            $serverWorker,
            $kernel,
            ['static_files' => ['allowed_extensions' => ['css', 'js']]],
            '/path/to/public',
        );

        $this->assertSame($handler, $result);
    }

    public function testOnWorkerStartBootsKernelAndSetsOnMessage(): void
    {
        $handler = $this->getMockBuilder(StaticFileHandlerInterface::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['withStaticFileConfig', 'withRootDirectory'])
            ->addMethods(['__invoke'])
            ->getMock();
        $handler->method('withStaticFileConfig')->willReturnSelf();
        $handler->method('withRootDirectory')->willReturnSelf();

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with('workerman.http_request_handler')->willReturn($handler);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects($this->once())->method('boot');
        $kernel->method('getContainer')->willReturn($container);

        $kernelFactory = new KernelFactory(
            fn(): KernelInterface => $kernel,
            [],
        );

        new ServerWorker(
            $kernelFactory,
            null,
            null,
            ['name' => 'ows-boot-test', 'listen' => 'http://127.0.0.1:8091'],
        );

        $worker = $this->findWorkerByName('[Server] ows-boot-test');
        $this->assertNotNull($worker, 'Worker should have been created by ServerWorker');

        $onWorkerStart = $worker->onWorkerStart;
        $this->assertNotNull($onWorkerStart);
        $onWorkerStart($worker);

        $this->assertNotNull($worker->onMessage, 'onMessage should be set after onWorkerStart');
        $this->assertInstanceOf(\Closure::class, $worker->onMessage, 'onMessage should be a closure that wraps the handler');
    }

    public function testOnMessageResetsHeadersAfterHandlerReturnsAndThrows(): void
    {
        $requests = [];
        $handler = $this->getMockBuilder(StaticFileHandlerInterface::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['withStaticFileConfig', 'withRootDirectory'])
            ->addMethods(['__invoke'])
            ->getMock();
        $handler->method('withStaticFileConfig')->willReturnSelf();
        $handler->method('withRootDirectory')->willReturnSelf();
        $handler->method('__invoke')->willReturnCallback(function ($connection, Request $request) use (&$requests): void {
            $requests[] = $request->header('x-internal');
            $request->setHeader('X-Internal', 'secret');
            if (count($requests) === 2) {
                throw new \RuntimeException('handler failure');
            }
        });

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with('workerman.http_request_handler')->willReturn($handler);
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        $kernelFactory = new KernelFactory(fn(): KernelInterface => $kernel, []);

        new ServerWorker(
            $kernelFactory,
            null,
            null,
            ['name' => 'ows-header-reset', 'listen' => 'http://127.0.0.1:8107'],
        );

        $worker = $this->findWorkerByName('[Server] ows-header-reset');
        $this->assertNotNull($worker);
        $onWorkerStart = $worker->onWorkerStart;
        $this->assertNotNull($onWorkerStart);
        $onWorkerStart($worker);

        $connection = (new \ReflectionClass(TcpConnection::class))->newInstanceWithoutConstructor();
        $connection->context = new \stdClass();
        $onMessage = $worker->onMessage;
        $this->assertNotNull($onMessage);
        $request = new Request("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");

        $onMessage($connection, $request);
        try {
            $onMessage($connection, $request);
        } catch (\RuntimeException $exception) {
            $this->assertSame('handler failure', $exception->getMessage());
        }
        $onMessage($connection, $request);

        $this->assertSame([null, null, null], $requests);
        $this->assertNull($request->header('x-internal'));
    }

    public function testOnWorkerStartResolvesMiddlewares(): void
    {
        $middleware = $this->createMock(MiddlewareInterface::class);

        $handler = $this->getMockBuilder(MiddlewareDispatchInterface::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['withMiddlewares'])
            ->addMethods(['__invoke'])
            ->getMock();
        $handler->expects($this->once())->method('withMiddlewares')->with($middleware);

        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->exactly(2))->method('get')->willReturnMap([
            ['workerman.http_request_handler', $handler],
            ['app.middleware.bar', $middleware],
        ]);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);

        $kernelFactory = new KernelFactory(
            fn(): KernelInterface => $kernel,
            [],
        );

        new ServerWorker(
            $kernelFactory,
            null,
            null,
            [
                'name' => 'ows-middleware-test',
                'listen' => 'http://127.0.0.1:8092',
                'middlewares' => ['app.middleware.bar'],
            ],
        );

        $worker = $this->findWorkerByName('[Server] ows-middleware-test');
        $this->assertNotNull($worker);

        $onWorkerStart = $worker->onWorkerStart;
        $this->assertNotNull($onWorkerStart);
        $onWorkerStart($worker);
    }

    public function testOnWorkerStartThrowsForInvalidMiddleware(): void
    {
        $this->expectException(WorkerStartException::class);
        $this->expectExceptionMessage('Service "app.middleware.invalid" must implement');

        $handler = $this->getMockBuilder(StaticFileHandlerInterface::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['withStaticFileConfig', 'withRootDirectory'])
            ->addMethods(['__invoke'])
            ->getMock();
        $handler->method('withStaticFileConfig')->willReturnSelf();
        $handler->method('withRootDirectory')->willReturnSelf();

        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->exactly(2))->method('get')->willReturnMap([
            ['workerman.http_request_handler', $handler],
            ['app.middleware.invalid', new \stdClass()],
        ]);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);

        $kernelFactory = new KernelFactory(
            fn(): KernelInterface => $kernel,
            [],
        );

        new ServerWorker(
            $kernelFactory,
            null,
            null,
            [
                'name' => 'ows-invalid-mw',
                'listen' => 'http://127.0.0.1:8093',
                'middlewares' => ['app.middleware.invalid'],
            ],
        );

        $worker = $this->findWorkerByName('[Server] ows-invalid-mw');
        $this->assertNotNull($worker);

        $onWorkerStart = $worker->onWorkerStart;
        $this->assertNotNull($onWorkerStart);
        $onWorkerStart($worker);
    }

    public function testOnWorkerStartConfiguresStaticFiles(): void
    {
        $handler = $this->getMockBuilder(StaticFileHandlerInterface::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['withStaticFileConfig', 'withRootDirectory'])
            ->addMethods(['__invoke'])
            ->getMock();
        $handler->expects($this->once())->method('withStaticFileConfig')
            ->with(['allowed_extensions' => ['css', 'js']])
            ->willReturnSelf();
        $handler->expects($this->once())->method('withRootDirectory')
            ->with('/path/to/public')
            ->willReturnSelf();

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with('workerman.http_request_handler')->willReturn($handler);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);

        $kernelFactory = new KernelFactory(
            fn(): KernelInterface => $kernel,
            [],
        );

        new ServerWorker(
            $kernelFactory,
            null,
            null,
            [
                'name' => 'ows-static-files',
                'listen' => 'http://127.0.0.1:8094',
                'serve_files' => true,
                'root_dir' => '/path/to/public',
                'static_files' => ['allowed_extensions' => ['css', 'js']],
            ],
        );

        $worker = $this->findWorkerByName('[Server] ows-static-files');
        $this->assertNotNull($worker);

        $onWorkerStart = $worker->onWorkerStart;
        $this->assertNotNull($onWorkerStart);
        $onWorkerStart($worker);
    }

    public function testServeFilesWorksTogetherWithMiddlewares(): void
    {
        $middleware = $this->createMock(MiddlewareInterface::class);
        $middleware->method('__invoke')->willReturnCallback(
            static fn(Request $request, callable $next): \Workerman\Protocols\Http\Response => $next($request),
        );

        $kernel = $this->createMock(KernelInterface::class);
        $controller = new SymfonyController(
            $kernel,
            new ResponseConverter([new DefaultResponseStrategy()]),
        );
        $handler = new HttpRequestHandler($controller, $this->createMock(RebootStrategyInterface::class));

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnMap([
            ['workerman.http_request_handler', $handler],
            ['app.middleware.pass', $middleware],
        ]);
        $kernel->method('getContainer')->willReturn($container);

        new ServerWorker(
            new KernelFactory(fn(): KernelInterface => $kernel, []),
            null,
            null,
            [
                'name' => 'ows-static-and-middleware',
                'listen' => 'http://127.0.0.1:8097',
                'serve_files' => true,
                'root_dir' => __DIR__ . '/data',
                'middlewares' => ['app.middleware.pass'],
            ],
        );

        $worker = $this->findWorkerByName('[Server] ows-static-and-middleware');
        $this->assertNotNull($worker);
        $onWorkerStart = $worker->onWorkerStart;
        $this->assertNotNull($onWorkerStart);
        $onWorkerStart($worker);

        $sent = [];
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('send')->willReturnCallback(
            static function (mixed $data) use (&$sent): bool {
                $sent[] = (string) $data;

                return true;
            },
        );

        $handler($connection, new Request("GET /readme.txt HTTP/1.1\r\nHost: test\r\n\r\n"));

        $output = implode('', $sent);
        $this->assertStringContainsString('200 OK', $output);
        $this->assertStringContainsString('Test for serve files option', $output);
    }

    public function testOnConnectSetsBodySizeCap(): void
    {
        $kernelFactory = $this->createKernelFactory();

        new ServerWorker(
            $kernelFactory,
            null,
            null,
            [
                'name' => 'ows-body-cap',
                'listen' => 'http://127.0.0.1:8096',
                'body_size_cap' => 8192,
            ],
        );

        $worker = $this->findWorkerByName('[Server] ows-body-cap');
        $this->assertNotNull($worker);
        $this->assertNotNull($worker->onConnect, 'onConnect should be set when body_size_cap is configured');

        $connection = (new \ReflectionClass(TcpConnection::class))->newInstanceWithoutConstructor();
        $defaultMaxPackageSize = $connection->maxPackageSize;
        $this->assertNotSame(8192, $defaultMaxPackageSize);

        $onConnect = $worker->onConnect;
        $onConnect($connection);

        $this->assertSame(8192, $connection->maxPackageSize);
    }

    public function testOnConnectWithoutBodySizeCapDoesNotCrash(): void
    {
        $kernelFactory = $this->createKernelFactory();

        new ServerWorker(
            $kernelFactory,
            null,
            null,
            ['name' => 'ows-no-body-cap', 'listen' => 'http://127.0.0.1:8097'],
        );

        $worker = $this->findWorkerByName('[Server] ows-no-body-cap');
        $this->assertNotNull($worker);
        $this->assertNotNull($worker->onConnect, 'onConnect should always be set for timeout handling');
    }

    public function testOnConnectSetsErrorHandlerBackstop(): void
    {
        $kernelFactory = $this->createKernelFactory();

        new ServerWorker(
            $kernelFactory,
            null,
            null,
            ['name' => 'ows-error-handler', 'listen' => 'http://127.0.0.1:8095'],
        );

        $worker = $this->findWorkerByName('[Server] ows-error-handler');
        $this->assertNotNull($worker);
        $this->assertNotNull($worker->onConnect, 'onConnect must be set');

        $connection = (new \ReflectionClass(TcpConnection::class))->newInstanceWithoutConstructor();
        $connection->context = new \stdClass();

        $onConnect = $worker->onConnect;
        $onConnect($connection);

        $this->assertNotNull(
            $connection->errorHandler,
            'TcpConnection->errorHandler must be set by onConnect as a worker-death backstop (issue #577)',
        );
        $this->assertIsCallable($connection->errorHandler, 'errorHandler must be callable');
    }

    public function testErrorHandlerBackstopClosesConnectionInsteadOfKillingWorker(): void
    {
        $kernelFactory = $this->createKernelFactory();

        new ServerWorker(
            $kernelFactory,
            null,
            null,
            ['name' => 'ows-error-handler-behavior', 'listen' => 'http://127.0.0.1:8105'],
        );

        $worker = $this->findWorkerByName('[Server] ows-error-handler-behavior');
        $this->assertNotNull($worker);

        $connection = (new \ReflectionClass(TcpConnection::class))->newInstanceWithoutConstructor();
        $connection->context = new \stdClass();

        $onConnect = $worker->onConnect;
        $this->assertNotNull($onConnect, 'onConnect must be set');
        $onConnect($connection);

        $handler = $connection->errorHandler;
        $this->assertNotNull($handler);

        $logFile = tempnam(sys_get_temp_dir(), 'test_backstop_');
        $this->assertNotFalse($logFile);
        ini_set('error_log', $logFile);
        try {
            $threw = false;
            try {
                $handler(new \RuntimeException('simulated escape from handler'));
            } catch (\Throwable) {
                $threw = true;
            }
        } finally {
            ini_restore('error_log');
            @unlink($logFile);
        }

        $this->assertFalse($threw, 'errorHandler backstop must not rethrow (would bypass Worker::stopAll guard)');
    }

    public function testErrorHandlerBackstopLogsToErrorLog(): void
    {
        $kernelFactory = $this->createKernelFactory();

        new ServerWorker(
            $kernelFactory,
            null,
            null,
            ['name' => 'ows-error-handler-log', 'listen' => 'http://127.0.0.1:8106'],
        );

        $worker = $this->findWorkerByName('[Server] ows-error-handler-log');
        $this->assertNotNull($worker);

        $connection = (new \ReflectionClass(TcpConnection::class))->newInstanceWithoutConstructor();
        $connection->context = new \stdClass();

        $onConnect = $worker->onConnect;
        $this->assertNotNull($onConnect);
        $onConnect($connection);

        $handler = $connection->errorHandler;
        $this->assertNotNull($handler);

        $logFile = tempnam(sys_get_temp_dir(), 'test_backstop_');
        $this->assertNotFalse($logFile);
        file_put_contents($logFile, '');
        ini_set('error_log', $logFile);
        try {
            $handler(new \RuntimeException('backstop-visibility-check'));
        } finally {
            ini_restore('error_log');
        }

        $logContent = file_get_contents($logFile);
        @unlink($logFile);

        $this->assertIsString($logContent);
        $this->assertStringContainsString('backstop-visibility-check', $logContent, 'Backstop must log the escaped throwable to error_log');
    }

    public function testOnConnectClosureCapturesBodySizeCap(): void
    {
        $kernelFactory = $this->createKernelFactory();

        new ServerWorker(
            $kernelFactory,
            null,
            null,
            [
                'name' => 'ows-closure-cap',
                'listen' => 'http://127.0.0.1:8098',
                'body_size_cap' => 16384,
            ],
        );

        $worker = $this->findWorkerByName('[Server] ows-closure-cap');
        $this->assertNotNull($worker);

        assert($worker->onConnect instanceof \Closure);
        $ref = new \ReflectionFunction($worker->onConnect);
        $vars = $ref->getStaticVariables();

        $this->assertArrayHasKey('bodySizeCap', $vars);
        $this->assertSame(16384, $vars['bodySizeCap']);
    }

    public function testOnWorkerStartWrapsOnMessageWithKeepaliveTimeout(): void
    {
        $handler = $this->getMockBuilder(StaticFileHandlerInterface::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['withStaticFileConfig', 'withRootDirectory'])
            ->addMethods(['__invoke'])
            ->getMock();
        $handler->method('withStaticFileConfig')->willReturnSelf();
        $handler->method('withRootDirectory')->willReturnSelf();

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with('workerman.http_request_handler')->willReturn($handler);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('boot');
        $kernel->method('getContainer')->willReturn($container);

        $kernelFactory = new KernelFactory(
            fn(): KernelInterface => $kernel,
            [],
        );

        new ServerWorker(
            $kernelFactory,
            null,
            null,
            ['name' => 'ows-keepalive', 'listen' => 'http://127.0.0.1:8099'],
            connectionTimeout: 60,
            keepaliveTimeout: 15,
        );

        $worker = $this->findWorkerByName('[Server] ows-keepalive');
        $this->assertNotNull($worker);

        $onWorkerStart = $worker->onWorkerStart;
        $this->assertNotNull($onWorkerStart);
        $onWorkerStart($worker);

        $this->assertNotNull($worker->onMessage, 'onMessage should be set after onWorkerStart');
    }

    public function testOnCloseClearsContextAndLeavesSharedSweeperRunning(): void
    {
        $eventLoop = new Select();
        $worker = $this->createStartedWorkerForTimerTests('ows-close-timers', 5, 5, $eventLoop);

        [$idleConnection, $idlePeer] = $this->createRealConnection($eventLoop);
        [$keepaliveConnection, $keepalivePeer] = $this->createRealConnection($eventLoop);
        $this->bindConnectionToWorker($idleConnection, $worker);
        $this->bindConnectionToWorker($keepaliveConnection, $worker);

        try {
            $baseline = $eventLoop->getTimerCount();
            $this->assertSame(1, $baseline);

            $onConnect = $worker->onConnect;
            $this->assertNotNull($onConnect);
            $onConnect($idleConnection);
            $this->assertSame($baseline, $eventLoop->getTimerCount(), 'connecting must not add a per-connection timer');

            $idleConnection->close();
            $this->assertSame($baseline, $eventLoop->getTimerCount(), 'closing before a request must not remove the shared sweeper');
            $this->assertNull($idleConnection->context, 'worker-level onClose should clear connection context');

            $onConnect($keepaliveConnection);
            $onMessage = $worker->onMessage;
            $this->assertNotNull($onMessage);
            $onMessage($keepaliveConnection, new Request("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n"));
            $this->assertSame($baseline, $eventLoop->getTimerCount(), 'requests must not add a per-connection timer');

            $keepaliveConnection->close();
            $this->assertSame($baseline, $eventLoop->getTimerCount(), 'closing after a request must not remove the shared sweeper');
            $this->assertNull($keepaliveConnection->context, 'worker-level onClose should clear connection context after keepalive close');
        } finally {
            $idleConnection->destroy();
            $keepaliveConnection->destroy();
            Timer::delAll();
            @fclose($idlePeer);
            @fclose($keepalivePeer);
        }
    }

    public function testClosedConnectionIsCollectableAfterDestroyAndEventLoopTick(): void
    {
        $eventLoop = new Select();
        $worker = $this->createStartedWorkerForTimerTests('ows-weakref', 5, 5, $eventLoop);

        [$connection, $peer] = $this->createRealConnection($eventLoop);
        $this->bindConnectionToWorker($connection, $worker);

        try {
            $onConnect = $worker->onConnect;
            $this->assertNotNull($onConnect);
            $onConnect($connection);

            $weakReference = \WeakReference::create($connection);

            $connection->destroy();
            unset($connection);
            gc_collect_cycles();

            $this->runEventLoopFor($eventLoop, 0.01);
            gc_collect_cycles();

            $this->assertNull($weakReference->get(), 'closed connection should be collectable after destroy() and one event-loop tick');
        } finally {
            Timer::delAll();
            @fclose($peer);
        }
    }

    public function testConnectionTimeoutStillClosesIdleConnections(): void
    {
        $eventLoop = new Select();
        $worker = $this->createStartedWorkerForTimerTests('ows-connection-timeout', 1, 5, $eventLoop);

        [$connection, $peer] = $this->createRealConnection($eventLoop);
        $this->bindConnectionToWorker($connection, $worker);

        try {
            $onConnect = $worker->onConnect;
            $this->assertNotNull($onConnect);
            $onConnect($connection);

            $this->runEventLoopFor($eventLoop, 2.2);

            $this->assertSame(TcpConnection::STATUS_CLOSED, $connection->getStatus());
            $this->assertNull($connection->context);
            $this->assertSame(0, $eventLoop->getTimerCount(), 'stopping the test event loop clears its timers');
        } finally {
            $connection->destroy();
            Timer::delAll();
            @fclose($peer);
        }
    }

    public function testSweeperLeavesConnectionsWithoutContextOrLastActivityOpen(): void
    {
        $eventLoop = new Select();
        $worker = $this->createStartedWorkerForTimerTests('ows-sweeper-skips', 1, 1, $eventLoop);

        [$withoutContext, $firstPeer] = $this->createRealConnection($eventLoop);
        [$withoutActivity, $secondPeer] = $this->createRealConnection($eventLoop);
        $this->bindConnectionToWorker($withoutContext, $worker);
        $this->bindConnectionToWorker($withoutActivity, $worker);

        try {
            $onConnect = $worker->onConnect;
            $this->assertNotNull($onConnect);
            $onConnect($withoutActivity);
            $this->assertInstanceOf(\stdClass::class, $withoutActivity->context);
            $withoutActivity->context->lastActivity = null;
            $withoutContext->context = null;
            (new \ReflectionProperty(TcpConnection::class, 'sendBuffer'))->setValue($withoutContext, 'pending');
            (new \ReflectionMethod(ServerWorker::class, 'sweepConnection'))->invoke(null, $withoutContext, time() + 10, 1, 1);
            $this->assertNull($withoutContext->context);

            $this->runEventLoopFor($eventLoop, 2.2);

            $this->assertSame(TcpConnection::STATUS_ESTABLISHED, $withoutContext->getStatus());
            $this->assertSame(TcpConnection::STATUS_ESTABLISHED, $withoutActivity->getStatus());
        } finally {
            $withoutContext->destroy();
            $withoutActivity->destroy();
            Timer::delAll();
            @fclose($firstPeer);
            @fclose($secondPeer);
        }
    }

    public function testKeepaliveTimeoutStillClosesInactiveConnections(): void
    {
        $eventLoop = new Select();
        $worker = $this->createStartedWorkerForTimerTests('ows-keepalive-timeout', 5, 1, $eventLoop);

        [$connection, $peer] = $this->createRealConnection($eventLoop);
        $this->bindConnectionToWorker($connection, $worker);

        try {
            $onConnect = $worker->onConnect;
            $onMessage = $worker->onMessage;
            $this->assertNotNull($onConnect);
            $this->assertNotNull($onMessage);

            $onConnect($connection);
            $onMessage($connection, new Request("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n"));

            $this->runEventLoopFor($eventLoop, 2.2);

            $this->assertSame(TcpConnection::STATUS_CLOSED, $connection->getStatus());
            $this->assertNull($connection->context);
            $this->assertSame(0, $eventLoop->getTimerCount(), 'stopping the test event loop clears its timers');
        } finally {
            $connection->destroy();
            Timer::delAll();
            @fclose($peer);
        }
    }

    public function testKeepaliveTimeoutDoesNotCloseConnectionThatKeepsSending(): void
    {
        $eventLoop = new Select();
        $worker = $this->createStartedWorkerForTimerTests('ows-keepalive-sending', 5, 1, $eventLoop);

        [$connection, $peer] = $this->createRealConnection($eventLoop);
        $this->bindConnectionToWorker($connection, $worker);
        stream_set_blocking($peer, false);

        try {
            $onConnect = $worker->onConnect;
            $onMessage = $worker->onMessage;
            $this->assertNotNull($onConnect);
            $this->assertNotNull($onMessage);

            $onConnect($connection);
            $onMessage($connection, new Request("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n"));
            $this->startBigFileDownload($connection);
            $this->assertGreaterThan(0, $connection->getSendBufferQueueSize());

            $eventLoop->repeat(0.2, static function () use ($peer): void {
                for ($i = 0; $i < 32; ++$i) {
                    fread($peer, 8192);
                }
            });

            $this->runEventLoopFor($eventLoop, 3.5);

            $this->assertSame(TcpConnection::STATUS_ESTABLISHED, $connection->getStatus());
        } finally {
            $connection->destroy();
            Timer::delAll();
            @fclose($peer);
        }
    }

    public function testKeepaliveTimeoutDestroysConnectionWhoseSendIsStalled(): void
    {
        $eventLoop = new Select();
        $worker = $this->createStartedWorkerForTimerTests('ows-keepalive-stalled', 5, 1, $eventLoop);

        [$connection, $peer] = $this->createRealConnection($eventLoop);
        $this->bindConnectionToWorker($connection, $worker);

        try {
            $fileHandleId = $this->startStalledDownload($worker, $connection);

            $this->runEventLoopFor($eventLoop, 5.5);

            $this->assertConnectionWasDestroyed($worker, $connection, $fileHandleId);
        } finally {
            $connection->destroy();
            Timer::delAll();
            @fclose($peer);
        }
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function provideTimeoutsForClosedConnection(): iterable
    {
        yield 'keepalive_timeout' => [5, 1];
        yield 'keepalive_timeout turned off' => [1, 0];
    }

    #[DataProvider('provideTimeoutsForClosedConnection')]
    public function testStalledConnectionClosedByTheApplicationIsDestroyed(int $connectionTimeout, int $keepaliveTimeout): void
    {
        $eventLoop = new Select();
        $worker = $this->createStartedWorkerForTimerTests(
            sprintf('ows-closing-stalled-%d-%d', $connectionTimeout, $keepaliveTimeout),
            $connectionTimeout,
            $keepaliveTimeout,
            $eventLoop,
        );

        [$connection, $peer] = $this->createRealConnection($eventLoop);
        $this->bindConnectionToWorker($connection, $worker);

        try {
            $fileHandleId = $this->startStalledDownload($worker, $connection);
            $connection->close();

            $this->runEventLoopFor($eventLoop, 3.5);

            $this->assertConnectionWasDestroyed($worker, $connection, $fileHandleId);
        } finally {
            $connection->destroy();
            Timer::delAll();
            @fclose($peer);
        }
    }

    public function testClosedConnectionThatKeepsSendingIsNotDestroyed(): void
    {
        $eventLoop = new Select();
        $worker = $this->createStartedWorkerForTimerTests('ows-closing-sending', 5, 1, $eventLoop);

        [$connection, $peer] = $this->createRealConnection($eventLoop);
        $this->bindConnectionToWorker($connection, $worker);
        stream_set_blocking($peer, false);

        try {
            $this->startStalledDownload($worker, $connection);
            $connection->close();

            $eventLoop->repeat(0.2, static function () use ($peer): void {
                for ($i = 0; $i < 8; ++$i) {
                    fread($peer, 8192);
                }
            });

            $this->runEventLoopFor($eventLoop, 3.5);

            $this->assertSame(TcpConnection::STATUS_CLOSING, $connection->getStatus());
        } finally {
            $connection->destroy();
            Timer::delAll();
            @fclose($peer);
        }
    }

    private function startStalledDownload(Worker $worker, TcpConnection $connection): int
    {
        $onConnect = $worker->onConnect;
        $onMessage = $worker->onMessage;
        $this->assertNotNull($onConnect);
        $this->assertNotNull($onMessage);

        $onConnect($connection);
        $onMessage($connection, new Request("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n"));
        $streamsBefore = get_resources('stream');
        $this->startBigFileDownload($connection);
        $this->assertGreaterThan(0, $connection->getSendBufferQueueSize());

        $openedIds = array_keys(array_diff_key(get_resources('stream'), $streamsBefore));
        $this->assertCount(1, $openedIds);

        return $openedIds[0];
    }

    private function assertConnectionWasDestroyed(Worker $worker, TcpConnection $connection, int $fileHandleId): void
    {
        $this->assertSame(TcpConnection::STATUS_CLOSED, $connection->getStatus());
        $this->assertNull($connection->context);
        $this->assertArrayNotHasKey($connection->id, $worker->connections);
        $this->assertArrayNotHasKey($fileHandleId, get_resources('stream'), 'the file handle of the download must be released');
    }

    public function testSlowSecondRequestGetsConnectionTimeoutNotKeepaliveTimeout(): void
    {
        $eventLoop = new Select();
        $worker = $this->createStartedWorkerForTimerTests('ows-slow-second-request', 5, 1, $eventLoop);

        [$connection, $peer] = $this->createRealConnection($eventLoop);
        $this->bindConnectionToWorker($connection, $worker);
        $connection->protocol = Http::class;

        try {
            $this->startSlowSecondRequest($worker, $connection, $peer, $eventLoop);

            $this->runEventLoopFor($eventLoop, 2.5);

            $this->assertSame(TcpConnection::STATUS_ESTABLISHED, $connection->getStatus());
        } finally {
            $connection->destroy();
            Timer::delAll();
            @fclose($peer);
        }
    }

    public function testSlowSecondRequestIsClosedAfterConnectionTimeout(): void
    {
        $eventLoop = new Select();
        $worker = $this->createStartedWorkerForTimerTests('ows-slow-second-request-stalled', 2, 1, $eventLoop);

        [$connection, $peer] = $this->createRealConnection($eventLoop);
        $this->bindConnectionToWorker($connection, $worker);
        $connection->protocol = Http::class;

        try {
            $this->startSlowSecondRequest($worker, $connection, $peer, $eventLoop);

            $this->runEventLoopFor($eventLoop, 4.5);

            $this->assertSame(TcpConnection::STATUS_CLOSED, $connection->getStatus());
        } finally {
            $connection->destroy();
            Timer::delAll();
            @fclose($peer);
        }
    }

    /**
     * @param resource $peer
     */
    private function startSlowSecondRequest(Worker $worker, TcpConnection $connection, $peer, Select $eventLoop): void
    {
        $onConnect = $worker->onConnect;
        $onMessage = $worker->onMessage;
        $this->assertNotNull($onConnect);
        $this->assertNotNull($onMessage);

        $onConnect($connection);
        $onMessage($connection, new Request("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n"));

        $head = "POST /upload HTTP/1.1\r\nHost: localhost\r\nContent-Length: 102400\r\n\r\n";
        $eventLoop->repeat(0.3, static function () use ($peer, &$head): void {
            @fwrite($peer, $head . str_repeat('x', 1024));
            $head = '';
        });
    }

    public function testKeepaliveTimeoutZeroKeepsOnlySweeperTimer(): void
    {
        $eventLoop = new Select();
        $worker = $this->createStartedWorkerForTimerTests('ows-keepalive-zero', 5, 0, $eventLoop);

        [$connection, $peer] = $this->createRealConnection($eventLoop);
        $this->bindConnectionToWorker($connection, $worker);

        try {
            $onConnect = $worker->onConnect;
            $onMessage = $worker->onMessage;
            $this->assertNotNull($onConnect);
            $this->assertNotNull($onMessage);

            $onConnect($connection);
            $this->assertSame(1, $eventLoop->getTimerCount(), 'the shared sweeper should be armed before the first request');

            $onMessage($connection, new Request("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n"));
            $this->assertSame(1, $eventLoop->getTimerCount(), 'keepaliveTimeout=0 must not add a per-connection timer');

            $this->runEventLoopFor($eventLoop, 0.05);

            $this->assertSame(TcpConnection::STATUS_ESTABLISHED, $connection->getStatus(), 'keepaliveTimeout=0 should not close active keep-alive connections');
        } finally {
            $connection->destroy();
            Timer::delAll();
            @fclose($peer);
        }
    }

    public function testZeroTimeoutsDoNotArmSweeper(): void
    {
        $eventLoop = new Select();
        $worker = $this->createStartedWorkerForTimerTests('ows-zero-timeouts', 0, 0, $eventLoop);

        [$connection, $peer] = $this->createRealConnection($eventLoop);
        $this->bindConnectionToWorker($connection, $worker);

        try {
            $onConnect = $worker->onConnect;
            $this->assertNotNull($onConnect);
            $onConnect($connection);

            $this->assertSame(0, $eventLoop->getTimerCount(), 'zero/negative timeouts must not arm the sweeper');
        } finally {
            $connection->destroy();
            Timer::delAll();
            @fclose($peer);
        }
    }

    public function testRepeatedRequestsDoNotGrowSelectTimerHeap(): void
    {
        $eventLoop = new Select();
        $worker = $this->createStartedWorkerForTimerTests('ows-bounded-timers', 120, 30, $eventLoop);

        [$connection, $peer] = $this->createRealConnection($eventLoop);
        $this->bindConnectionToWorker($connection, $worker);

        try {
            $onConnect = $worker->onConnect;
            $onMessage = $worker->onMessage;
            $this->assertNotNull($onConnect);
            $this->assertNotNull($onMessage);
            $onConnect($connection);

            for ($requestNumber = 0; $requestNumber < 100_000; ++$requestNumber) {
                $onMessage($connection, new Request("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n"));
            }

            $scheduler = (new \ReflectionProperty(Select::class, 'scheduler'))->getValue($eventLoop);
            assert($scheduler instanceof \SplPriorityQueue);
            $this->assertSame(1, $eventLoop->getTimerCount());
            $this->assertSame(1, $scheduler->count(), 'the persistent sweeper must be the only Select heap entry');
        } finally {
            $connection->destroy();
            Timer::delAll();
            @fclose($peer);
        }
    }

    private function findWorkerByName(string $name): ?Worker
    {
        foreach (Worker::getAllWorkers() as $worker) {
            if ($worker->name === $name) {
                return $worker;
            }
        }

        return null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getWorkerSocketContextOptions(Worker $worker): array
    {
        $context = (new \ReflectionProperty(Worker::class, 'socketContext'))->getValue($worker);
        if (!\is_resource($context)) {
            $this->fail('The Worker must have a stream context when a listen address is configured');
        }

        return stream_context_get_options($context);
    }

    private function startBigFileDownload(TcpConnection $connection): void
    {
        $file = $this->tempDir . '/big_download.bin';
        file_put_contents($file, str_repeat('x', 6 * 1024 * 1024));

        $response = (new \Workerman\Protocols\Http\Response(200))->withFile($file);
        Http::encode($response, $connection);
    }

    private function createStartedWorkerForTimerTests(string $name, int $connectionTimeout, int $keepaliveTimeout, Select $eventLoop): Worker
    {
        $handler = $this->getMockBuilder(StaticFileHandlerInterface::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['withStaticFileConfig', 'withRootDirectory'])
            ->addMethods(['__invoke'])
            ->getMock();
        $handler->method('withStaticFileConfig')->willReturnSelf();
        $handler->method('withRootDirectory')->willReturnSelf();
        $handler->method('__invoke')->willReturn(null);

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with('workerman.http_request_handler')->willReturn($handler);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('boot');
        $kernel->method('getContainer')->willReturn($container);

        Timer::init($eventLoop);

        new ServerWorker(
            new KernelFactory(fn(): KernelInterface => $kernel, []),
            null,
            null,
            [
                'name' => $name,
                'listen' => 'http://127.0.0.1:0',
            ],
            connectionTimeout: $connectionTimeout,
            keepaliveTimeout: $keepaliveTimeout,
        );

        $worker = $this->findWorkerByName('[Server] ' . $name);
        $this->assertNotNull($worker);

        $onWorkerStart = $worker->onWorkerStart;
        $this->assertNotNull($onWorkerStart);
        $onWorkerStart($worker);

        return $worker;
    }

    /**
     * @return array{0: TcpConnection, 1: resource}
     */
    private function createRealConnection(Select $eventLoop): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        if ($pair === false) {
            $this->fail('Failed to create socket pair for TcpConnection test');
        }

        [$serverSocket, $peerSocket] = $pair;

        return [
            new TcpConnection($eventLoop, $serverSocket, '127.0.0.1:12345'),
            $peerSocket,
        ];
    }

    private function bindConnectionToWorker(TcpConnection $connection, Worker $worker): void
    {
        $connection->worker = $worker;
        $worker->connections[$connection->id] = $connection;
        $connection->onClose = $worker->onClose;
        $connection->onMessage = $worker->onMessage;
        $connection->onError = $worker->onError;
        $connection->onBufferDrain = $worker->onBufferDrain;
        $connection->onBufferFull = $worker->onBufferFull;
    }

    private function runEventLoopFor(Select $eventLoop, float $seconds): void
    {
        $eventLoop->delay($seconds, static function () use ($eventLoop): void {
            $eventLoop->stop();
        });
        $eventLoop->run();
    }

    public function testConfigureHandlerKeysThePathHashWithTheKernelSecret(): void
    {
        $container = $this->createMock(Container::class);
        $container->method('get')->willReturn(static function (): void {
        });
        $container->method('hasParameter')->willReturnCallback(static fn(string $name): bool => $name === 'kernel.secret');
        $container->method('getParameter')->willReturn('the secret');
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        $serverWorker = (new \ReflectionClass(ServerWorker::class))->newInstanceWithoutConstructor();

        $keyed = static fn(string $secret): string => substr(hash_hmac('sha256', "workerman-bundle:path\0/a/file", $secret), 0, 16);

        try {
            PathHash::useSecret(null);

            $this->invokeConfigureHandler($serverWorker, $kernel, ['name' => 'test'], null);

            self::assertSame($keyed('the secret'), PathHash::of('/a/file'));
            self::assertNotSame($keyed('another secret'), PathHash::of('/a/file'));
        } finally {
            PathHash::useSecret(null);
        }
    }

    public function testAConnectionThatSomethingElsePausedIsNotResumed(): void
    {
        [$connection, $peer] = $this->pairedConnection();
        (new \ReflectionProperty(TcpConnection::class, 'sendBuffer'))->setValue($connection, 'waiting');
        $connection->pauseRecv();
        $serverWorker = (new \ReflectionClass(ServerWorker::class))->newInstanceWithoutConstructor();
        $handler = (new \ReflectionMethod(ServerWorker::class, 'messageHandler'))->invoke($serverWorker, static function (): void {
        });

        $handler($connection, new \CrazyGoat\WorkermanBundle\Http\Request("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n"));

        self::assertNull($connection->onBufferDrain);
        self::assertTrue((new \ReflectionProperty(TcpConnection::class, 'isPaused'))->getValue($connection));
        fclose($peer);
    }

    #[TestWith(['[::1]:5', '::1:5'])]
    #[TestWith(['[::ffff:10.0.0.1]:5', '10.0.0.1:5'])]
    #[TestWith(['[fe80::1%eth0]:5', 'fe80::1:5'])]
    #[TestWith(['10.0.0.1:5', '10.0.0.1:5'])]
    public function testThePeerAddressLosesBracketsMappedFormAndZone(string $peer, string $expected): void
    {
        [$connection, $other] = $this->pairedConnection();
        (new \ReflectionProperty(TcpConnection::class, 'remoteAddress'))->setValue($connection, $peer);
        $serverWorker = (new \ReflectionClass(ServerWorker::class))->newInstanceWithoutConstructor();

        (new \ReflectionMethod(ServerWorker::class, 'usePlainPeerAddress'))->invoke($serverWorker, $connection);

        self::assertSame($expected, $connection->getRemoteAddress());
        fclose($other);
    }

    #[TestWith(["-\xC0:\x7F"])]
    #[TestWith(["\xB5\x65\xFE\x7F"])]
    #[TestWith(['10.0.0.1:5'])]
    public function testAUnixSocketClientHasNoPeerAddress(string $peer): void
    {
        [$connection, $other] = $this->pairedConnection();
        $connection->transport = 'unix';
        (new \ReflectionProperty(TcpConnection::class, 'remoteAddress'))->setValue($connection, $peer);
        $serverWorker = (new \ReflectionClass(ServerWorker::class))->newInstanceWithoutConstructor();

        (new \ReflectionMethod(ServerWorker::class, 'connectHandler'))->invoke($serverWorker, null, null, null)($connection);

        self::assertSame('', $connection->getRemoteAddress());
        self::assertSame('', $connection->getRemoteIp());
        self::assertSame(0, $connection->getRemotePort());
        fclose($other);
    }

    /**
     * @return array{TcpConnection, resource}
     */
    private function pairedConnection(): array
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);

        return [new TcpConnection(new Select(), $pair[0]), $pair[1]];
    }

    /**
     * @param mixed[] $serverConfig
     */
    private function invokeConfigureHandler(ServerWorker $serverWorker, KernelInterface $kernel, array $serverConfig, ?string $rootDir): mixed
    {
        $reflection = new \ReflectionMethod(ServerWorker::class, 'configureHandler');

        return $reflection->invoke($serverWorker, $kernel, $serverConfig, $rootDir);
    }

    private function generateSelfSignedCert(string $certFile, string $keyFile): void
    {
        $dn = ['countryName' => 'US', 'stateOrProvinceName' => 'Test', 'localityName' => 'TestCity', 'organizationName' => 'Test Org'];

        $privkey = \openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($privkey === false) {
            throw new \RuntimeException('Failed to generate private key');
        }

        $cert = \openssl_csr_new($dn, $privkey, ['digest_alg' => 'sha256']);
        if ($cert === false || $cert === true) {
            throw new \RuntimeException('Failed to generate CSR');
        }

        $x509 = \openssl_csr_sign($cert, null, $privkey, 365);
        if ($x509 === false) {
            throw new \RuntimeException('Failed to sign certificate');
        }

        if (!\openssl_pkey_export_to_file($privkey, $keyFile)) {
            throw new \RuntimeException('Failed to export private key');
        }

        if (!\openssl_x509_export_to_file($x509, $certFile)) {
            throw new \RuntimeException('Failed to export certificate');
        }
    }

    private function generatePrivateKey(string $keyFile): void
    {
        $privkey = \openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($privkey === false) {
            throw new \RuntimeException('Failed to generate private key');
        }

        if (!\openssl_pkey_export_to_file($privkey, $keyFile)) {
            throw new \RuntimeException('Failed to export private key');
        }
    }
}

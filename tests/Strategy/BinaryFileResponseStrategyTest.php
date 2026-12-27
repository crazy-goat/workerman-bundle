<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Strategy;

use CrazyGoat\WorkermanBundle\Http\Response\Strategy\BinaryFileResponseStrategy;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\HeadResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Workerman\Connection\TcpConnection;

final class BinaryFileResponseStrategyTest extends TestCase
{
    private string $testFile;
    private TcpConnection $connection;

    protected function setUp(): void
    {
        $this->testFile = sys_get_temp_dir() . '/test_binary_file_' . uniqid() . '.txt';
        file_put_contents($this->testFile, 'Hello World from binary file!');
        $this->connection = new class extends TcpConnection {
            public function __construct()
            {
            }
        };
    }

    protected function tearDown(): void
    {
        if (file_exists($this->testFile)) {
            unlink($this->testFile);
        }
    }

    public function testSupportsReturnsTrueForBinaryFileResponse(): void
    {
        $strategy = new BinaryFileResponseStrategy();
        $binaryResponse = new BinaryFileResponse($this->testFile);

        $this->assertTrue($strategy->supports($binaryResponse));
    }

    public function testSupportsReturnsFalseForRegularResponse(): void
    {
        $strategy = new BinaryFileResponseStrategy();
        $regularResponse = new Response('Hello');

        $this->assertFalse($strategy->supports($regularResponse));
    }

    public function testConvertReturnsWorkermanResponseWithFile(): void
    {
        $strategy = new BinaryFileResponseStrategy();
        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_OK, [
            'Content-Type' => 'text/plain',
        ]);

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Content-Type' => ['text/plain'],
        ], $this->connection, '1.1');

        $this->assertSame(200, $workermanResponse->getStatusCode());
        $this->assertNotNull($workermanResponse->file);
    }

    public function testConvertHandlesFileWithCustomHeaders(): void
    {
        $strategy = new BinaryFileResponseStrategy();
        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="report.pdf"',
        ]);

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Content-Type' => ['application/pdf'],
            'Content-Disposition' => ['attachment; filename="report.pdf"'],
        ], $this->connection, '1.1');

        $this->assertSame(200, $workermanResponse->getStatusCode());
        $this->assertNotNull($workermanResponse->file);
    }

    public function testConvertHandlesNotFoundResponse(): void
    {
        $strategy = new BinaryFileResponseStrategy();
        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_NOT_FOUND);
        $binaryResponse->prepare(Request::create('/', Request::METHOD_GET));

        $workermanResponse = $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $this->assertSame(404, $workermanResponse->getStatusCode());
        $this->assertNull($workermanResponse->file, 'a 404 must not attach a file (no withFile())');

        $wire = (string) $workermanResponse;
        $this->assertStringContainsString('HTTP/1.1 404 Not Found', $wire);
        $this->assertSame(1, substr_count($wire, 'Content-Length:'), 'the bodyless response must emit exactly one Content-Length');
        $this->assertStringContainsString('Content-Length: 0', $wire, 'an error status must not advertise the file size');
        $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'a 404 must not emit a body');
    }

    public function testConvertHandlesUnsatisfiableRangeAsBodyless416(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_OK, ['Content-Type' => 'text/plain']);
        $binaryResponse->prepare(Request::create('/', Request::METHOD_GET, [], [], [], ['HTTP_RANGE' => 'bytes=999999-1999999']));

        $this->assertSame(Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE, $binaryResponse->getStatusCode(), 'prepare() must answer 416 for the unsatisfiable range');

        $contentRange = $binaryResponse->headers->get('Content-Range');
        $this->assertNotNull($contentRange, 'prepare() must set Content-Range on the 416');

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Content-Range' => [$contentRange],
        ], $this->connection, '1.1');

        $this->assertSame(416, $workermanResponse->getStatusCode());
        $this->assertNull($workermanResponse->file, 'a 416 must not attach a file (no withFile())');

        $wire = (string) $workermanResponse;
        $this->assertStringContainsString('HTTP/1.1 416 Range Not Satisfiable', $wire);
        $this->assertStringContainsString(
            'Content-Range: ' . $contentRange,
            $wire,
            'the 416 keeps its prepared Content-Range',
        );
        $this->assertSame(1, substr_count($wire, 'Content-Length:'), 'the bodyless response must emit exactly one Content-Length');
        $this->assertStringContainsString('Content-Length: 0', $wire, 'an error status must not advertise the file size');
        $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'a 416 must not emit a body');
    }

    public function testConvertHandlesTempFileObject(): void
    {
        if (!property_exists(BinaryFileResponse::class, 'tempFileObject')) {
            $this->markTestSkipped('BinaryFileResponse::$tempFileObject is not available in the installed symfony/http-foundation version.');
        }

        $strategy = new BinaryFileResponseStrategy();

        $tempFile = new \SplTempFileObject();
        $tempFile->fwrite('Temp file content');

        $binaryResponse = new BinaryFileResponse($this->testFile);

        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('tempFileObject');
        $property->setValue($binaryResponse, $tempFile);

        $workermanResponse = $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $this->assertSame(200, $workermanResponse->getStatusCode());
        $this->assertSame('Temp file content', $workermanResponse->rawBody());
    }

    public function testConvertHonoursRangeOnTempFileObject(): void
    {
        if (!property_exists(BinaryFileResponse::class, 'tempFileObject')) {
            $this->markTestSkipped('BinaryFileResponse::$tempFileObject is not available in the installed symfony/http-foundation version.');
        }

        $strategy = new BinaryFileResponseStrategy();

        $tempFile = new \SplTempFileObject();
        $tempFile->fwrite('0123456789ABCDEFGHIJ');

        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_PARTIAL_CONTENT, [
            'Content-Range' => 'bytes 5-9/20',
        ]);

        $reflection = new \ReflectionClass($binaryResponse);
        $reflection->getProperty('tempFileObject')->setValue($binaryResponse, $tempFile);
        $reflection->getProperty('offset')->setValue($binaryResponse, 5);
        $reflection->getProperty('maxlen')->setValue($binaryResponse, 5);

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Content-Range' => ['bytes 5-9/20'],
        ], $this->connection, '1.1');

        $this->assertSame(206, $workermanResponse->getStatusCode());
        $this->assertSame('56789', $workermanResponse->rawBody());
    }

    public function testConvertHonoursOpenRangeOnTempFileObject(): void
    {
        if (!property_exists(BinaryFileResponse::class, 'tempFileObject')) {
            $this->markTestSkipped('BinaryFileResponse::$tempFileObject is not available in the installed symfony/http-foundation version.');
        }

        $strategy = new BinaryFileResponseStrategy();

        $tempFile = new \SplTempFileObject();
        $tempFile->fwrite('0123456789ABCDEFGHIJ');

        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_PARTIAL_CONTENT, [
            'Content-Range' => 'bytes 15-/20',
        ]);

        $reflection = new \ReflectionClass($binaryResponse);
        $reflection->getProperty('tempFileObject')->setValue($binaryResponse, $tempFile);
        $reflection->getProperty('offset')->setValue($binaryResponse, 15);
        $reflection->getProperty('maxlen')->setValue($binaryResponse, -1);

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Content-Range' => ['bytes 15-/20'],
        ], $this->connection, '1.1');

        $this->assertSame(206, $workermanResponse->getStatusCode());
        $this->assertSame('FGHIJ', $workermanResponse->rawBody());
    }

    public function testConvertHandlesRangeRequest(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_OK, [
            'Content-Range' => 'bytes 0-4/29',
        ]);

        $reflection = new \ReflectionClass($binaryResponse);
        $offsetProperty = $reflection->getProperty('offset');
        $offsetProperty->setValue($binaryResponse, 0);
        $maxlenProperty = $reflection->getProperty('maxlen');
        $maxlenProperty->setValue($binaryResponse, 5);

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Content-Range' => ['bytes 0-4/29'],
        ], $this->connection, '1.1');

        $this->assertSame(200, $workermanResponse->getStatusCode());
        $this->assertNotNull($workermanResponse->file);
    }

    public function testConvertMapsDefaultMaxlenToZeroLength(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $workermanResponse = $strategy->convert(new BinaryFileResponse($this->testFile), [], $this->connection, '1.1');

        $this->assertIsArray($workermanResponse->file);
        $this->assertSame(0, $workermanResponse->file['offset']);
        $this->assertSame(0, $workermanResponse->file['length']);
    }

    public function testConvertMapsOpenRangeMaxlenToZeroLength(): void
    {
        $strategy = new BinaryFileResponseStrategy();
        $binaryResponse = new BinaryFileResponse($this->testFile);

        $reflection = new \ReflectionClass($binaryResponse);
        $reflection->getProperty('offset')->setValue($binaryResponse, 5);
        $reflection->getProperty('maxlen')->setValue($binaryResponse, -1);

        $workermanResponse = $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $this->assertIsArray($workermanResponse->file);
        $this->assertSame(5, $workermanResponse->file['offset']);
        $this->assertSame(0, $workermanResponse->file['length']);
    }

    public function testConvertKeepsClosedRangeLength(): void
    {
        $strategy = new BinaryFileResponseStrategy();
        $binaryResponse = new BinaryFileResponse($this->testFile);

        $reflection = new \ReflectionClass($binaryResponse);
        $reflection->getProperty('offset')->setValue($binaryResponse, 2);
        $reflection->getProperty('maxlen')->setValue($binaryResponse, 5);

        $workermanResponse = $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $this->assertIsArray($workermanResponse->file);
        $this->assertSame(2, $workermanResponse->file['offset']);
        $this->assertSame(5, $workermanResponse->file['length']);
    }

    public function testConvertHandlesDeleteFileAfterSendViaBufferDrain(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/delete_me_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'Delete me after send!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK, [
            'Content-Type' => 'text/plain',
        ]);

        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $this->assertFileExists($tempFile);

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Content-Type' => ['text/plain'],
        ], $this->connection, '1.1');

        $this->assertSame(200, $workermanResponse->getStatusCode());
        $this->assertFileExists($tempFile);
        $this->assertNotNull($workermanResponse->file);

        $onBufferDrain = $this->connection->onBufferDrain;
        $this->assertNotNull($onBufferDrain, 'onBufferDrain callback should be registered');
        assert(is_callable($onBufferDrain));
        $onBufferDrain($this->connection);

        $this->assertFileDoesNotExist($tempFile);
    }

    public function testConvertHandlesDeleteFileAfterSendViaOnCloseFallback(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/delete_fallback_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'Fallback delete!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK, [
            'Content-Type' => 'text/plain',
        ]);

        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $strategy->convert($binaryResponse, [
            'Content-Type' => ['text/plain'],
        ], $this->connection, '1.1');

        $onCloseCallback = $this->connection->onClose;
        $this->assertNotNull($onCloseCallback, 'onClose fallback callback should be registered');
        assert(is_callable($onCloseCallback));
        $onCloseCallback($this->connection);

        $this->assertFileDoesNotExist($tempFile);
    }

    public function testConvertPreservesExistingOnCloseCallback(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/delete_chain_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'Chain me!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $existingCalled = false;
        $this->connection->onClose = function (TcpConnection $conn) use (&$existingCalled): void {
            $existingCalled = true;
        };

        $strategy->convert($binaryResponse, [
            'Content-Type' => ['text/plain'],
        ], $this->connection, '1.1');

        $onCloseCallback = $this->connection->onClose;
        $onCloseCallback($this->connection);

        $this->assertTrue($existingCalled, 'Previous onClose callback must be invoked');
        $this->assertFileDoesNotExist($tempFile);
    }

    public function testBufferDrainPreservesExistingOnCloseCallback(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/drain_preserve_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'Drain preserve!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $existingOnClose = function (TcpConnection $conn): void {
        };
        $this->connection->onClose = $existingOnClose;

        $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $onBufferDrain = $this->connection->onBufferDrain;
        assert(is_callable($onBufferDrain));
        $onBufferDrain($this->connection);

        $this->assertSame(
            $existingOnClose,
            $this->connection->onClose,
            'onClose must be restored to original after buffer drain fires',
        );
        $this->assertFileDoesNotExist($tempFile);
    }

    public function testBufferDrainRestoresWorkerLevelOnCloseChain(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/drain_worker_base_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'Drain worker base!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $workerOnCloseCalled = false;
        $this->connection->context = new \stdClass();
        $this->connection->onClose = function (TcpConnection $conn) use (&$workerOnCloseCalled): void {
            $workerOnCloseCalled = true;
            $conn->context = null;
        };

        $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $onBufferDrain = $this->connection->onBufferDrain;
        $this->assertNotNull($onBufferDrain);
        assert(is_callable($onBufferDrain));
        $onBufferDrain($this->connection);

        $this->assertFileDoesNotExist($tempFile);
        $this->assertNotNull($this->connection->onClose, 'worker-level onClose should be restored after buffer drain');

        $restoredOnClose = $this->connection->onClose;
        $restoredOnClose($this->connection);

        $this->assertTrue($workerOnCloseCalled, 'restored worker-level onClose callback must still run');
        $this->assertNull($this->connection->context, 'restored worker-level onClose should still be able to clear context');
    }

    public function testBufferDrainPreservesExistingOnBufferDrainCallback(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/drain_chain_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'Drain chain!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $existingDrainCalled = false;
        $existingOnBufferDrain = function (TcpConnection $conn) use (&$existingDrainCalled): void {
            $existingDrainCalled = true;
        };
        $this->connection->onBufferDrain = $existingOnBufferDrain;

        $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $onBufferDrain = $this->connection->onBufferDrain;
        $onBufferDrain($this->connection);

        $this->assertTrue($existingDrainCalled, 'Previous onBufferDrain callback must be invoked');
        $this->assertFileDoesNotExist($tempFile);
    }

    public function testBufferDrainSelfRemovesAfterFiring(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/drain_selfremove_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'Self-remove!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $onBufferDrain = $this->connection->onBufferDrain;
        $this->assertNotNull($onBufferDrain);
        assert(is_callable($onBufferDrain));

        $onBufferDrain($this->connection);

        $this->assertNull(
            $this->connection->onBufferDrain,
            'onBufferDrain must self-remove after firing to avoid persisting on keep-alive connections',
        );
    }

    public function testOnCloseSelfRemovesAfterFiring(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/close_selfremove_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'Self-remove close!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $onCloseCallback = $this->connection->onClose;
        $this->assertNotNull($onCloseCallback);
        assert(is_callable($onCloseCallback));

        $onCloseCallback($this->connection);

        $this->assertNull(
            $this->connection->onClose,
            'onClose must self-remove after firing',
        );
    }

    public function testBufferDrainRemovesOnCloseToo(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/drain_removes_close_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'Drain removes close!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $onBufferDrain = $this->connection->onBufferDrain;
        assert(is_callable($onBufferDrain));
        $onBufferDrain($this->connection);

        $this->assertNull($this->connection->onBufferDrain);
        $this->assertNull(
            $this->connection->onClose,
            'onClose fallback must be removed when buffer drain fires first',
        );
        $this->assertFileDoesNotExist($tempFile);
    }

    public function testOnCloseRemovesBufferDrainToo(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/close_removes_drain_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'Close removes drain!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $onCloseCallback = $this->connection->onClose;
        assert(is_callable($onCloseCallback));
        $onCloseCallback($this->connection);

        $this->assertNull($this->connection->onClose);
        $this->assertNull(
            $this->connection->onBufferDrain,
            'onBufferDrain must be removed when onClose fires first',
        );
        $this->assertFileDoesNotExist($tempFile);
    }

    public function testOnCloseFallbackChainsWorkerLevelOnClose(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/close_worker_base_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'Close worker base!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $workerOnCloseCalled = false;
        $this->connection->context = new \stdClass();
        $this->connection->onClose = function (TcpConnection $conn) use (&$workerOnCloseCalled): void {
            $workerOnCloseCalled = true;
            $conn->context = null;
        };

        $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $onCloseCallback = $this->connection->onClose;
        $onCloseCallback($this->connection);

        $this->assertTrue($workerOnCloseCalled, 'early-disconnect cleanup must chain to the worker-level onClose callback');
        $this->assertNull($this->connection->context, 'worker-level onClose should still run during early disconnect cleanup');
        $this->assertNull($this->connection->onBufferDrain, 'buffer-drain callback must be removed when onClose fires first');
        $this->assertFileDoesNotExist($tempFile);
    }

    public function testNoDoubleDeleteWhenBothDrainAndCloseFire(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $strategy = new BinaryFileResponseStrategy(logger: $logger);

        $tempFile = sys_get_temp_dir() . '/no_double_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'No double delete!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $onBufferDrain = $this->connection->onBufferDrain;
        assert(is_callable($onBufferDrain));
        $onBufferDrain($this->connection);

        $this->assertFileDoesNotExist($tempFile);

        $this->assertNull($this->connection->onClose);
    }

    public function testConvertWorksForNormalBinaryFileResponse(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_OK);

        $workermanResponse = $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $this->assertSame(200, $workermanResponse->getStatusCode());
        $this->assertNotNull($workermanResponse->file);
    }

    public function testConvertHandlesFileDeletedAfterConstruction(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/vanishing_file_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'I will disappear!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);

        unlink($tempFile);

        $workermanResponse = $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $this->assertSame(404, $workermanResponse->getStatusCode());
    }

    public function testConvertHandlesDeleteFileAfterSendWithMissingFile(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/delete_missing_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'Delete me!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK, [
            'Content-Type' => 'text/plain',
        ]);

        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        unlink($tempFile);

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Content-Type' => ['text/plain'],
        ], $this->connection, '1.1');

        $this->assertSame(404, $workermanResponse->getStatusCode());
    }

    public function testConvertLogsWarningWhenUnlinkFails(): void
    {
        if (\function_exists('posix_getuid') && \posix_getuid() === 0) {
            $this->markTestSkipped('Permission test cannot work as root');
        }

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                'Failed to delete temporary file after send',
                $this->callback(fn(array $context): bool => isset($context['path']) && is_string($context['path'])),
            );

        $strategy = new BinaryFileResponseStrategy(logger: $logger);

        $dir = sys_get_temp_dir() . '/unlink_test_' . uniqid();
        mkdir($dir, 0777);
        $tempFile = $dir . '/file.txt';
        file_put_contents($tempFile, 'should fail to unlink');
        chmod($dir, 0555);

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $onCloseCallback = $this->connection->onClose;
        assert(is_callable($onCloseCallback));

        set_error_handler(static fn(): true => true);
        try {
            $onCloseCallback($this->connection);
        } finally {
            restore_error_handler();
        }

        chmod($dir, 0777);
        @unlink($tempFile);
        rmdir($dir);
    }

    public function testConvertDoesNotLogWhenUnlinkSucceeds(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $strategy = new BinaryFileResponseStrategy(logger: $logger);

        $tempFile = sys_get_temp_dir() . '/unlink_success_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'should unlink fine');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $strategy->convert($binaryResponse, [], $this->connection, '1.1');

        $onBufferDrain = $this->connection->onBufferDrain;
        assert(is_callable($onBufferDrain));
        $onBufferDrain($this->connection);

        $this->assertFileDoesNotExist($tempFile);
    }

    public function testDeleteFileAfterSendDoesNotCreateReferenceCycles(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/gc_probe_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'gc probe');

        $deleteFlag = new \ReflectionProperty(BinaryFileResponse::class, 'deleteFileAfterSend');
        $convert = static function () use ($strategy, $tempFile, $deleteFlag): void {
            $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
            $deleteFlag->setValue($binaryResponse, true);

            $connection = new class extends TcpConnection {
                public function __construct()
                {
                }
            };

            $strategy->convert($binaryResponse, [], $connection, '1.1');
        };

        try {
            gc_disable();

            $convert();
            $baselineMemory = memory_get_usage();
            $baselineRoots = gc_status()['roots'];

            for ($i = 0; $i < 3000; $i++) {
                $convert();
            }

            $this->assertSame($baselineRoots, gc_status()['roots'], 'no new GC roots may accumulate per download');
            $this->assertLessThan($baselineMemory + 131072, memory_get_usage(), 'memory must not grow linearly per download');
        } finally {
            gc_enable();
            gc_collect_cycles();
            @unlink($tempFile);
        }
    }

    public function testMultiplePendingDownloadsDoNotNestCallbacks(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFiles = [];
        try {
            $firstDrain = null;
            $firstClose = null;
            for ($i = 0; $i < 5; $i++) {
                $tempFile = sys_get_temp_dir() . '/pending_batch_' . uniqid() . '.txt';
                file_put_contents($tempFile, 'pending ' . $i);
                $tempFiles[] = $tempFile;

                $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
                $reflection = new \ReflectionClass($binaryResponse);
                $property = $reflection->getProperty('deleteFileAfterSend');
                $property->setValue($binaryResponse, true);

                $strategy->convert($binaryResponse, [], $this->connection, '1.1');

                if ($i === 0) {
                    $firstDrain = $this->connection->onBufferDrain;
                    $firstClose = $this->connection->onClose;
                } else {
                    $this->assertSame($firstDrain, $this->connection->onBufferDrain);
                    $this->assertSame($firstClose, $this->connection->onClose);
                }
            }

            $this->assertNotNull($firstDrain);
            $this->assertNotNull($firstClose);
            assert(is_callable($firstDrain));
            $firstDrain($this->connection);

            foreach ($tempFiles as $tempFile) {
                $this->assertFileDoesNotExist($tempFile);
            }
            $this->assertNull($this->connection->onBufferDrain, 'handlers must self-remove after the batch drain');
            $this->assertNull($this->connection->onClose, 'onClose fallback must be removed after the batch drain');
        } finally {
            foreach ($tempFiles as $tempFile) {
                if (is_file($tempFile)) {
                    unlink($tempFile);
                }
            }
        }
    }

    public function testStaleHandlerFromPreviousDownloadIsInert(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $firstFile = sys_get_temp_dir() . '/stale_first_' . uniqid() . '.txt';
        $secondFile = sys_get_temp_dir() . '/stale_second_' . uniqid() . '.txt';
        file_put_contents($firstFile, 'first');
        file_put_contents($secondFile, 'second');

        $reflection = new \ReflectionClass(BinaryFileResponse::class);
        $deleteFlag = $reflection->getProperty('deleteFileAfterSend');

        $responses = [new BinaryFileResponse($firstFile, Response::HTTP_OK), new BinaryFileResponse($secondFile, Response::HTTP_OK)];
        foreach ($responses as $response) {
            $deleteFlag->setValue($response, true);
        }

        $strategy->convert($responses[0], [], $this->connection, '1.1');
        $staleDrain = $this->connection->onBufferDrain;
        assert(is_callable($staleDrain));
        $staleDrain($this->connection);
        $this->assertFileDoesNotExist($firstFile);

        $strategy->convert($responses[1], [], $this->connection, '1.1');
        $currentDrain = $this->connection->onBufferDrain;
        $this->assertNotNull($currentDrain);

        $staleDrain($this->connection);
        $this->assertSame($currentDrain, $this->connection->onBufferDrain, 'stale handler must not clobber the active one');
        $this->assertFileExists($secondFile, 'stale handler must not delete a newer download\'s pending file');

        assert(is_callable($currentDrain));
        $currentDrain($this->connection);
        $this->assertFileDoesNotExist($secondFile);
    }

    public function testCleanupStateDetachesFromContextAfterFiring(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/detach_state_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'detach me');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $this->assertNull($this->connection->context);
        $strategy->convert($binaryResponse, [], $this->connection, '1.1');
        $this->assertInstanceOf(\stdClass::class, $this->connection->context);
        $this->assertTrue(
            isset($this->connection->context->pendingCleanup),
            'cleanup state must be attached while a download is pending',
        );

        $onBufferDrain = $this->connection->onBufferDrain;
        assert(is_callable($onBufferDrain));
        $onBufferDrain($this->connection);

        $this->assertFalse(
            isset($this->connection->context->pendingCleanup),
            'spent cleanup state must be detached from keep-alive connections',
        );
        $this->assertFileDoesNotExist($tempFile);
    }

    public function testCloseAfterMultiplePendingDownloadsDeletesAllFiles(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFiles = [];
        try {
            for ($i = 0; $i < 3; $i++) {
                $tempFile = sys_get_temp_dir() . '/pending_close_' . uniqid() . '.txt';
                file_put_contents($tempFile, 'pending close ' . $i);
                $tempFiles[] = $tempFile;

                $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
                $reflection = new \ReflectionClass($binaryResponse);
                $property = $reflection->getProperty('deleteFileAfterSend');
                $property->setValue($binaryResponse, true);

                $strategy->convert($binaryResponse, [], $this->connection, '1.1');
            }

            $onClose = $this->connection->onClose;
            $this->assertNotNull($onClose);
            assert(is_callable($onClose));
            $onClose($this->connection);

            foreach ($tempFiles as $tempFile) {
                $this->assertFileDoesNotExist($tempFile);
            }
            $this->assertNull($this->connection->onClose, 'onClose must self-remove after firing');
            $this->assertNull($this->connection->onBufferDrain, 'buffer-drain callback must be removed when onClose fires first');
        } finally {
            foreach ($tempFiles as $tempFile) {
                if (is_file($tempFile)) {
                    unlink($tempFile);
                }
            }
        }
    }

    public function testHeadRequestEmitsBodylessResponseWithFileSizeContentLength(): void
    {
        $strategy = new BinaryFileResponseStrategy();
        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_OK, [
            'Content-Type' => 'text/plain',
        ]);

        $fileSize = (int) filesize($this->testFile);

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Content-Type' => ['text/plain'],
            'Content-Length' => (string) $fileSize,
        ], $this->connection, '1.1', 'HEAD');

        $this->assertInstanceOf(HeadResponse::class, $workermanResponse);
        $this->assertSame(200, $workermanResponse->getStatusCode());
        $this->assertNull($workermanResponse->file, 'HEAD must not attach a file (no withFile())');

        $wire = (string) $workermanResponse;
        $this->assertSame(1, substr_count($wire, 'Content-Length:'), 'HEAD must emit exactly one Content-Length');
        $this->assertStringContainsString('Content-Length: ' . $fileSize, $wire, 'HEAD Content-Length must be the file size');
        $this->assertStringContainsString('Accept-Ranges: bytes', $wire, 'HEAD must carry the same Accept-Ranges as the GET file path (RFC 9110 §9.3.2)');
        $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'HEAD must not emit a body');
    }

    public function testHeadRequestWithTempFileDoesNotReadBodyAndEmitsTempSize(): void
    {
        if (!property_exists(BinaryFileResponse::class, 'tempFileObject')) {
            $this->markTestSkipped('BinaryFileResponse::$tempFileObject is not available in the installed symfony/http-foundation version.');
        }

        $strategy = new BinaryFileResponseStrategy();

        $tempFile = new \SplTempFileObject();
        $tempFile->fwrite('Temp file content');

        $binaryResponse = new BinaryFileResponse($this->testFile);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('tempFileObject');
        $property->setValue($binaryResponse, $tempFile);

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Content-Length' => '16',
        ], $this->connection, '1.1', 'HEAD');

        $this->assertInstanceOf(HeadResponse::class, $workermanResponse);
        $this->assertNull($workermanResponse->file);
        $this->assertSame('', $workermanResponse->rawBody(), 'HEAD must not read the temp file into memory');

        $wire = (string) $workermanResponse;
        $this->assertStringContainsString('Content-Length: 16', $wire);
        $this->assertStringNotContainsString('Accept-Ranges', $wire, 'Temp files get no Accept-Ranges on the GET path either (withBody(), not withFile())');
        $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'HEAD must not emit a body');
    }

    public function testHeadRequestWithDeleteFileAfterSendDeletesImmediately(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/head_delete_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'Delete me on HEAD!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('deleteFileAfterSend');
        $property->setValue($binaryResponse, true);

        $this->assertFileExists($tempFile);

        $fileSize = (int) filesize($tempFile);

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Content-Length' => (string) $fileSize,
        ], $this->connection, '1.1', 'HEAD');

        $this->assertInstanceOf(HeadResponse::class, $workermanResponse);
        $this->assertFileDoesNotExist($tempFile, 'HEAD + deleteFileAfterSend must delete the file immediately');
        $this->assertNull($this->connection->onBufferDrain, 'HEAD must not install the async buffer-drain cleanup');
        $this->assertNull($this->connection->onClose, 'HEAD must not install the async onClose cleanup');
    }

    public function testHeadRequestWithMissingFileReturns404HeadResponse(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/head_missing_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'I will vanish!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
        unlink($tempFile);

        $workermanResponse = $strategy->convert($binaryResponse, [], $this->connection, '1.1', 'HEAD');

        $this->assertInstanceOf(HeadResponse::class, $workermanResponse);
        $this->assertSame(404, $workermanResponse->getStatusCode());
        $this->assertNull($workermanResponse->file);

        $wire = (string) $workermanResponse;
        $this->assertSame(1, substr_count($wire, 'Content-Length:'));
        $this->assertStringContainsString('Content-Length: 0', $wire);
        $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'HEAD 404 must not emit a body');
    }

    public function testHeadRequestFallsBackToFileSizeWhenContentLengthHeaderAbsent(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_OK, [
            'Content-Type' => 'text/plain',
        ]);

        $fileSize = (int) filesize($this->testFile);

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Content-Type' => ['text/plain'],
        ], $this->connection, '1.1', 'HEAD');

        $this->assertInstanceOf(HeadResponse::class, $workermanResponse);
        $wire = (string) $workermanResponse;
        $this->assertStringContainsString('Content-Length: ' . $fileSize, $wire, 'Fallback must compute the file size');
        $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'HEAD must not emit a body');
    }

    public function testHeadRequestWithTempFileFallsBackToFstatWhenContentLengthAbsent(): void
    {
        if (!property_exists(BinaryFileResponse::class, 'tempFileObject')) {
            $this->markTestSkipped('BinaryFileResponse::$tempFileObject is not available in the installed symfony/http-foundation version.');
        }

        $strategy = new BinaryFileResponseStrategy();

        $content = 'Temp fallback content';
        $tempFile = new \SplTempFileObject();
        $tempFile->fwrite($content);

        $binaryResponse = new BinaryFileResponse($this->testFile);
        $reflection = new \ReflectionClass($binaryResponse);
        $property = $reflection->getProperty('tempFileObject');
        $property->setValue($binaryResponse, $tempFile);

        $workermanResponse = $strategy->convert($binaryResponse, [], $this->connection, '1.1', 'HEAD');

        $this->assertInstanceOf(HeadResponse::class, $workermanResponse);
        $wire = (string) $workermanResponse;
        $this->assertStringContainsString('Content-Length: ' . strlen($content), $wire, 'Fallback must read the temp file fstat size');
        $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'HEAD must not emit a body');
    }

    public function testHeadRequestDeleteFileAfterSendLogsWarningWhenUnlinkFails(): void
    {
        if (\function_exists('posix_getuid') && \posix_getuid() === 0) {
            $this->markTestSkipped('Permission test cannot work as root');
        }

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                'Failed to delete temporary file after send',
                $this->callback(fn(array $context): bool => isset($context['path']) && is_string($context['path'])),
            );

        $strategy = new BinaryFileResponseStrategy(logger: $logger);

        $dir = sys_get_temp_dir() . '/head_unlink_test_' . uniqid();
        mkdir($dir, 0777);
        $tempFile = $dir . '/file.txt';
        file_put_contents($tempFile, 'should fail to unlink on HEAD');
        chmod($dir, 0555);

        try {
            $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK);
            $reflection = new \ReflectionClass($binaryResponse);
            $property = $reflection->getProperty('deleteFileAfterSend');
            $property->setValue($binaryResponse, true);

            set_error_handler(static fn(): true => true);
            try {
                $strategy->convert($binaryResponse, [
                    'Content-Length' => (string) filesize($tempFile),
                ], $this->connection, '1.1', 'HEAD');
            } finally {
                restore_error_handler();
            }
        } finally {
            chmod($dir, 0777);
            @unlink($tempFile);
            rmdir($dir);
        }
    }

    public function testNotModifiedResponseSendsNoFileAndNoBody(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_NOT_MODIFIED, [
            'ETag' => '"abc"',
        ]);
        $binaryResponse->prepare(Request::create('/', Request::METHOD_GET));

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Cache-Control' => 'public',
            'ETag' => '"abc"',
        ], $this->connection, '1.1', 'GET');

        $this->assertNull($workermanResponse->file, 'a 304 must not attach a file (no withFile())');
        $this->assertSame(304, $workermanResponse->getStatusCode());

        $wire = (string) $workermanResponse;
        $this->assertStringContainsString('HTTP/1.1 304 Not Modified', $wire);
        $this->assertStringContainsString('ETag: "abc"', $wire, 'a 304 repeats the cached response header fields');
        $this->assertStringNotContainsString('Content-Length', $wire, 'a 304 must not advertise the file size or a zero length');
        $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'a 304 must not emit a body');
    }

    #[DataProvider('emptyStatusProvider')]
    public function testHeadRequestWithEmptyStatusEmitsNoFileLength(int $status, int $lengthHeaders): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $binaryResponse = new BinaryFileResponse($this->testFile, $status, [
            'ETag' => '"abc"',
        ]);
        $binaryResponse->prepare(Request::create('/', Request::METHOD_HEAD));

        $workermanResponse = $strategy->convert($binaryResponse, [
            'ETag' => '"abc"',
        ], $this->connection, '1.1', 'HEAD');

        $this->assertInstanceOf(HeadResponse::class, $workermanResponse);
        $this->assertSame($status, $workermanResponse->getStatusCode());
        $this->assertNull($workermanResponse->file, 'HEAD bodyless must not attach a file (no withFile())');

        $wire = (string) $workermanResponse;
        $this->assertSame($lengthHeaders, substr_count($wire, 'Content-Length:'));
        $this->assertSame($lengthHeaders, substr_count($wire, 'Content-Length: 0'));
        $this->assertStringNotContainsString('Accept-Ranges', $wire, 'prepare() returns early for empty statuses before setting Accept-Ranges (issue #948 review R2-01)');
        $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'a bodyless HEAD must not emit a body');
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function emptyStatusProvider(): iterable
    {
        yield 'early hints' => [Response::HTTP_EARLY_HINTS, 1];
        yield 'not modified' => [Response::HTTP_NOT_MODIFIED, 0];
        yield 'no content' => [Response::HTTP_NO_CONTENT, 0];
    }

    public function testNoContentResponseSendsNoFileAndNoBody(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_NO_CONTENT);
        $binaryResponse->prepare(Request::create('/', Request::METHOD_GET));

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Cache-Control' => 'public',
        ], $this->connection, '1.1', 'GET');

        $this->assertNull($workermanResponse->file, 'a 204 must not attach a file (no withFile())');
        $this->assertSame(204, $workermanResponse->getStatusCode());

        $wire = (string) $workermanResponse;
        $this->assertStringContainsString('HTTP/1.1 204 No Content', $wire);
        $this->assertStringNotContainsString('Content-Length', $wire);
        $this->assertStringNotContainsString('Accept-Ranges', $wire, 'prepare() returns early for empty statuses before setting Accept-Ranges (issue #948 review R2-01)');
        $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'a 204 must not emit a body');
    }

    public function testBodylessResponseWithTempFileDoesNotReadBody(): void
    {
        if (!property_exists(BinaryFileResponse::class, 'tempFileObject')) {
            $this->markTestSkipped('BinaryFileResponse::$tempFileObject is not available in the installed symfony/http-foundation version.');
        }

        $strategy = new BinaryFileResponseStrategy();

        $tempFile = new \SplTempFileObject();
        $tempFile->fwrite('Temp file content');

        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_NOT_MODIFIED);
        $binaryResponse->prepare(Request::create('/', Request::METHOD_GET));

        $reflection = new \ReflectionClass($binaryResponse);
        $reflection->getProperty('tempFileObject')->setValue($binaryResponse, $tempFile);

        $workermanResponse = $strategy->convert($binaryResponse, [], $this->connection, '1.1', 'GET');

        $this->assertSame('', $workermanResponse->rawBody(), 'a bodyless response must not read the temp file');
        $this->assertNull($workermanResponse->file);

        $wire = (string) $workermanResponse;
        $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'a bodyless response must not emit a body');
    }

    #[DataProvider('handOffHeaderProvider')]
    public function testHandOffKeepsADeleteFileAfterSendFile(string $header): void
    {
        $flag = new \ReflectionProperty(BinaryFileResponse::class, 'trustXSendfileTypeHeader');
        $previous = $flag->getValue();
        $tempFile = sys_get_temp_dir() . '/sendfile_delete_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'The front-end server reads me after the response!');

        try {
            BinaryFileResponse::trustXSendfileTypeHeader();
            $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK, ['Content-Type' => 'text/plain']);
            $binaryResponse->deleteFileAfterSend(true);

            $request = Request::create('/', Request::METHOD_GET);
            $request->headers->set('X-Sendfile-Type', $header);
            $request->headers->set('X-Accel-Mapping', \dirname((string) realpath($tempFile)) . '=/files');
            $binaryResponse->prepare($request);
            $this->assertTrue($binaryResponse->headers->has($header));

            $workermanResponse = (new BinaryFileResponseStrategy())->convert($binaryResponse, [
                'Content-Type' => ['text/plain'],
                $header => (string) $binaryResponse->headers->get($header),
            ], $this->connection, '1.1', 'GET');

            $this->assertNull($workermanResponse->file);
            $this->assertSame(200, $workermanResponse->getStatusCode());
            $this->assertFileExists($tempFile);
            $this->assertNull($this->connection->onBufferDrain);
            $this->assertNull($this->connection->onClose);
        } finally {
            $flag->setValue(null, $previous);
            @unlink($tempFile);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function handOffHeaderProvider(): iterable
    {
        yield 'X-Sendfile' => ['X-Sendfile'];
        yield 'X-Accel-Redirect' => ['X-Accel-Redirect'];
    }

    public function testXSendfileResponseHandsTheFileOverWithoutSendingIt(): void
    {
        $flag = new \ReflectionProperty(BinaryFileResponse::class, 'trustXSendfileTypeHeader');
        $previous = $flag->getValue();

        $strategy = new BinaryFileResponseStrategy();
        $fileSize = (int) filesize($this->testFile);

        try {
            BinaryFileResponse::trustXSendfileTypeHeader();

            $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_OK, [
                'Content-Type' => 'text/plain',
            ]);

            $request = Request::create('/', Request::METHOD_GET);
            $request->headers->set('X-Sendfile-Type', 'X-Sendfile');
            $binaryResponse->prepare($request);

            $sendfilePath = strval($binaryResponse->headers->get('X-Sendfile'));
            $this->assertSame(realpath($this->testFile), $sendfilePath, 'prepare() must set the hand-off header');

            $workermanResponse = $strategy->convert($binaryResponse, [
                'Content-Type' => ['text/plain'],
                'X-Sendfile' => $sendfilePath,
            ], $this->connection, '1.1', 'GET');

            $this->assertNull($workermanResponse->file, 'X-Sendfile must not attach a file (no withFile())');
            $this->assertSame(200, $workermanResponse->getStatusCode());

            $wire = (string) $workermanResponse;
            $this->assertStringContainsString('X-Sendfile: ' . $sendfilePath, $wire, 'the hand-off header must reach the front-end server');
            $this->assertSame(1, substr_count($wire, 'Content-Length:'), 'the prepared length must appear exactly once');
            $this->assertStringContainsString('Content-Length: ' . $fileSize, $wire, 'prepare() keeps the file size for the hand-off');
            $this->assertStringContainsString('Accept-Ranges: bytes', $wire, 'the hand-off reply must keep Accept-Ranges like the file path does');
            $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'X-Sendfile must not emit a body');
        } finally {
            $flag->setValue(null, $previous);
        }
    }

    public function testXAccelRedirectResponseHandsTheFileOverWithoutSendingIt(): void
    {
        $flag = new \ReflectionProperty(BinaryFileResponse::class, 'trustXSendfileTypeHeader');
        $previous = $flag->getValue();

        $strategy = new BinaryFileResponseStrategy();
        $fileSize = (int) filesize($this->testFile);
        $realPath = (string) realpath($this->testFile);
        $expectedUri = rawurlencode('/protected/' . basename($realPath));

        try {
            BinaryFileResponse::trustXSendfileTypeHeader();

            $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_OK, [
                'Content-Type' => 'text/plain',
            ]);

            $request = Request::create('/', Request::METHOD_GET);
            $request->headers->set('X-Sendfile-Type', 'x-accel-redirect');
            $request->headers->set('X-Accel-Mapping', \dirname($realPath) . '/=/protected/');
            $binaryResponse->prepare($request);

            $accelPath = strval($binaryResponse->headers->get('X-Accel-Redirect'));
            $this->assertSame($expectedUri, $accelPath, 'prepare() must map the file path to the protected URI');

            $workermanResponse = $strategy->convert($binaryResponse, [
                'Content-Type' => ['text/plain'],
                'X-Accel-Redirect' => $accelPath,
            ], $this->connection, '1.1', 'GET');

            $this->assertNull($workermanResponse->file, 'X-Accel-Redirect must not attach a file (no withFile())');
            $this->assertSame(200, $workermanResponse->getStatusCode());

            $wire = (string) $workermanResponse;
            $this->assertStringContainsString('X-Accel-Redirect: ' . $accelPath, $wire, 'the hand-off header must reach the front-end server');
            $this->assertSame(1, substr_count($wire, 'Content-Length:'), 'the prepared length must appear exactly once');
            $this->assertStringContainsString('Content-Length: ' . $fileSize, $wire, 'prepare() keeps the file size for the hand-off');
            $this->assertStringContainsString('Accept-Ranges: bytes', $wire, 'the hand-off reply must keep Accept-Ranges like the file path does');
            $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'X-Accel-Redirect must not emit a body');
        } finally {
            $flag->setValue(null, $previous);
        }
    }

    public function testXAccelRedirectWithoutMappingThrowsLogicException(): void
    {
        $flag = new \ReflectionProperty(BinaryFileResponse::class, 'trustXSendfileTypeHeader');
        $previous = $flag->getValue();

        try {
            BinaryFileResponse::trustXSendfileTypeHeader();

            $binaryResponse = new BinaryFileResponse($this->testFile);

            $request = Request::create('/', Request::METHOD_GET);
            $request->headers->set('X-Sendfile-Type', 'x-accel-redirect');

            $this->expectException(\LogicException::class);
            $binaryResponse->prepare($request);
        } finally {
            $flag->setValue(null, $previous);
        }
    }

    public function testEarlyHintsResponseSendsNoFileAndNoBody(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_EARLY_HINTS);
        $binaryResponse->prepare(Request::create('/', Request::METHOD_GET));

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Cache-Control' => ['public'],
        ], $this->connection, '1.1', 'GET');

        $this->assertNull($workermanResponse->file, 'a 103 must not attach a file (no withFile())');
        $this->assertSame(103, $workermanResponse->getStatusCode());

        $wire = (string) $workermanResponse;
        $this->assertStringContainsString('HTTP/1.1 103 Early Hints', $wire);
        $this->assertSame(1, substr_count($wire, 'Content-Length:'));
        $this->assertStringContainsString('Content-Length: 0', $wire);
        $this->assertStringNotContainsString('Accept-Ranges', $wire, 'a bodyless 103 carries no Accept-Ranges');
        $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'a 103 must not emit a body');
    }

    public function testBodylessResponseWithDeleteFileAfterSendDeletesImmediately(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/bodyless_delete_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'Delete me on a bodyless response!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_NOT_MODIFIED);
        $binaryResponse->prepare(Request::create('/', Request::METHOD_GET));

        $reflection = new \ReflectionClass($binaryResponse);
        $reflection->getProperty('deleteFileAfterSend')->setValue($binaryResponse, true);

        $this->assertFileExists($tempFile);

        $workermanResponse = $strategy->convert($binaryResponse, [], $this->connection, '1.1', 'GET');

        $this->assertNull($workermanResponse->file);
        $this->assertFileDoesNotExist($tempFile, 'a bodyless response + deleteFileAfterSend must delete the file immediately');
        $this->assertNull($this->connection->onBufferDrain, 'no async buffer-drain cleanup may be installed');
        $this->assertNull($this->connection->onClose, 'no async onClose cleanup may be installed');
    }

    public function testBodylessResponseWithMissingFileKeepsPreparedStatus(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/bodyless_missing_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'I will vanish!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_NOT_MODIFIED);
        $binaryResponse->prepare(Request::create('/', Request::METHOD_GET));

        unlink($tempFile);

        $workermanResponse = $strategy->convert($binaryResponse, [], $this->connection, '1.1', 'GET');

        $this->assertSame(304, $workermanResponse->getStatusCode());
        $this->assertNull($workermanResponse->file);

        $wire = (string) $workermanResponse;
        $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'a bodyless response must not emit a body');
    }

    public function testPreparedHeadRequestWithMissingFileReturns404(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $tempFile = sys_get_temp_dir() . '/head_prepared_missing_' . uniqid() . '.txt';
        file_put_contents($tempFile, 'I will vanish after prepare!');

        $binaryResponse = new BinaryFileResponse($tempFile, Response::HTTP_OK, [
            'Content-Type' => 'text/plain',
        ]);
        $binaryResponse->prepare(Request::create('/', Request::METHOD_HEAD));

        unlink($tempFile);

        $workermanResponse = $strategy->convert($binaryResponse, [], $this->connection, '1.1', 'HEAD');

        $this->assertInstanceOf(HeadResponse::class, $workermanResponse);
        $this->assertSame(404, $workermanResponse->getStatusCode());
        $this->assertNull($workermanResponse->file);

        $wire = (string) $workermanResponse;
        $this->assertSame(1, substr_count($wire, 'Content-Length:'));
        $this->assertStringContainsString('Content-Length: 0', $wire);
        $this->assertSame('', explode("\r\n\r\n", $wire, 2)[1] ?? '', 'HEAD 404 must not emit a body');
    }

    public function testPreparedRangeRequestStillSendsTheRange(): void
    {
        $strategy = new BinaryFileResponseStrategy();

        $binaryResponse = new BinaryFileResponse($this->testFile, Response::HTTP_OK, [
            'Content-Type' => 'text/plain',
        ]);

        $request = Request::create('/', Request::METHOD_GET);
        $request->headers->set('Range', 'bytes=0-4');
        $binaryResponse->prepare($request);

        $workermanResponse = $strategy->convert($binaryResponse, [
            'Content-Type' => ['text/plain'],
            'Content-Range' => ['bytes 0-4/29'],
        ], $this->connection, '1.1', 'GET');

        $this->assertIsArray($workermanResponse->file, 'a ranged GET response still attaches the file');
        $this->assertSame(5, $workermanResponse->file['length']);
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Strategy;

use CrazyGoat\WorkermanBundle\Http\Response\Strategy\StreamedResponseStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Workerman\Connection\TcpConnection;
use Workerman\Events\Select;

final class StreamedResponseStrategyTest extends TestCase
{
    private TcpConnection&\PHPUnit\Framework\MockObject\MockObject $connection;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(TcpConnection::class);
    }

    public function testSupportsReturnsTrueForStreamedResponse(): void
    {
        $strategy = new StreamedResponseStrategy();

        $this->assertTrue($strategy->supports(new StreamedResponse()));
    }

    public function testSupportsReturnsFalseForRegularResponse(): void
    {
        $strategy = new StreamedResponseStrategy();

        $this->assertFalse($strategy->supports(new Response()));
    }

    public function testConvertSendsHeadersThenBodyChunk(): void
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(3))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $strategy = new StreamedResponseStrategy();

        $streamedResponse = new StreamedResponse(function (): void {
            echo 'chunk1';
            echo 'chunk2';
            echo 'chunk3';
        });

        $workermanResponse = $strategy->convert($streamedResponse, [], $this->connection, '1.1');

        $this->assertSame('', $workermanResponse->rawBody());
        $this->assertSame(200, $workermanResponse->getStatusCode());

        $this->assertCount(3, $sendCalls);
        $this->assertStringStartsWith('HTTP/1.1 200 OK', $sendCalls[0]['data']);
        $this->assertStringContainsString('Transfer-Encoding: chunked', $sendCalls[0]['data']);
        $this->assertTrue($sendCalls[0]['raw']);

        $expectedChunk = dechex(18) . "\r\nchunk1chunk2chunk3\r\n";
        $this->assertSame($expectedChunk, $sendCalls[1]['data']);
        $this->assertTrue($sendCalls[1]['raw']);

        $this->assertSame("0\r\n\r\n", $sendCalls[2]['data']);
        $this->assertTrue($sendCalls[2]['raw']);

        $this->assertInstanceOf(\stdClass::class, $this->connection->context);
        $this->assertTrue($this->connection->context->responseSentDirectly);
    }

    public function testConvertHttp10UsesCloseDelimitedRawStream(): void
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(2))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $strategy = new StreamedResponseStrategy();

        $streamedResponse = new StreamedResponse(function (): void {
            echo 'chunk1';
            echo 'chunk2';
        });

        $workermanResponse = $strategy->convert($streamedResponse, ['Connection' => 'keep-alive'], $this->connection, '1.0');

        $this->assertSame('', $workermanResponse->rawBody());
        $this->assertSame(200, $workermanResponse->getStatusCode());

        $this->assertCount(2, $sendCalls, 'HTTP/1.0 must send head + raw body, no chunk framing, no terminator');
        $this->assertStringStartsWith('HTTP/1.0 200 OK', $sendCalls[0]['data']);
        $this->assertStringContainsString("Connection: close\r\n", $sendCalls[0]['data']);
        $this->assertStringNotContainsString('Connection: keep-alive', $sendCalls[0]['data'], 'App-provided Connection must not duplicate the strategy-owned close header');
        $this->assertStringNotContainsString('Transfer-Encoding', $sendCalls[0]['data']);
        $this->assertTrue($sendCalls[0]['raw']);

        $this->assertSame('chunk1chunk2', $sendCalls[1]['data'], 'Body must be streamed raw for HTTP/1.0');
        $this->assertTrue($sendCalls[1]['raw']);

        $this->assertInstanceOf(\stdClass::class, $this->connection->context);
        $this->assertTrue($this->connection->context->responseSentDirectly);
    }

    public function testConvertChunksOnExplicitFlush(): void
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(5))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $strategy = new StreamedResponseStrategy(1);

        $streamedResponse = new StreamedResponse(function (): void {
            echo 'a';
            ob_flush();
            flush();
            echo 'b';
            ob_flush();
            flush();
            echo 'c';
            ob_flush();
            flush();
        });

        $workermanResponse = $strategy->convert($streamedResponse, [], $this->connection, '1.1');

        $this->assertSame('', $workermanResponse->rawBody());
        $this->assertSame(200, $workermanResponse->getStatusCode());

        $this->assertCount(5, $sendCalls);
        $this->assertStringStartsWith('HTTP/1.1 200 OK', $sendCalls[0]['data']);
        $this->assertStringContainsString('Transfer-Encoding: chunked', $sendCalls[0]['data']);
        $this->assertTrue($sendCalls[0]['raw']);

        $this->assertSame(dechex(1) . "\r\na\r\n", $sendCalls[1]['data']);
        $this->assertTrue($sendCalls[1]['raw']);
        $this->assertSame(dechex(1) . "\r\nb\r\n", $sendCalls[2]['data']);
        $this->assertTrue($sendCalls[2]['raw']);
        $this->assertSame(dechex(1) . "\r\nc\r\n", $sendCalls[3]['data']);
        $this->assertTrue($sendCalls[3]['raw']);

        $this->assertSame("0\r\n\r\n", $sendCalls[4]['data']);
        $this->assertTrue($sendCalls[4]['raw']);

        $this->assertInstanceOf(\stdClass::class, $this->connection->context);
        $this->assertTrue($this->connection->context->responseSentDirectly);
    }

    public function testConvertPreservesStatusCode(): void
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(3))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $strategy = new StreamedResponseStrategy();

        $streamedResponse = new StreamedResponse(function (): void {
            echo 'content';
        }, Response::HTTP_CREATED);

        $workermanResponse = $strategy->convert($streamedResponse, [], $this->connection, '1.1');

        $this->assertSame(201, $workermanResponse->getStatusCode());
        $this->assertStringStartsWith('HTTP/1.1 201 Created', $sendCalls[0]['data']);
    }

    public function testConvertPreservesHeaders(): void
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(3))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $headers = ['Content-Type' => ['text/plain'], 'X-Custom' => ['custom-value']];

        $strategy = new StreamedResponseStrategy();

        $streamedResponse = new StreamedResponse(function (): void {
            echo 'content';
        }, Response::HTTP_OK, $headers);

        $workermanResponse = $strategy->convert($streamedResponse, $headers, $this->connection, '1.1');

        $this->assertSame(200, $workermanResponse->getStatusCode());
        $this->assertStringContainsString('Content-Type: text/plain', $sendCalls[0]['data']);
        $this->assertStringContainsString('X-Custom: custom-value', $sendCalls[0]['data']);
        $this->assertStringContainsString('Transfer-Encoding: chunked', $sendCalls[0]['data']);
    }

    public function testConvertDropsHeaderValueWithCrlf(): void
    {
        $head = $this->convertAndGetHead([
            'X-Evil' => ["a\r\nSet-Cookie: x=1"],
            'X-Keep' => ['yes'],
        ]);

        $this->assertStringNotContainsString('X-Evil', $head);
        $this->assertStringNotContainsString('Set-Cookie', $head);
        $this->assertStringContainsString("X-Keep: yes\r\n", $head);
        $this->assertSame(1, substr_count($head, "\r\n\r\n"), 'The head must have exactly one blank-line separator');
    }

    public function testConvertDropsHeaderValueWithBareLf(): void
    {
        $head = $this->convertAndGetHead([
            'X-Evil' => ["a\nSet-Cookie: x=1"],
            'X-Keep' => ['yes'],
        ]);

        $this->assertStringNotContainsString('X-Evil', $head);
        $this->assertStringNotContainsString('Set-Cookie', $head);
        $this->assertStringContainsString("X-Keep: yes\r\n", $head);
        $this->assertSame(1, substr_count($head, "\r\n\r\n"), 'The head must have exactly one blank-line separator');
    }

    public function testConvertDropsHeaderNameWithColonOrCrlf(): void
    {
        $head = $this->convertAndGetHead([
            'X-Bad: name' => ['value'],
            "X-Crlf\r\nInjected" => ['value'],
            "X-BareLf\nInjected" => ['value'],
            'X-Keep' => ['yes'],
        ]);

        $this->assertStringNotContainsString('X-Bad', $head);
        $this->assertStringNotContainsString('Injected', $head);
        $this->assertStringContainsString("X-Keep: yes\r\n", $head);
        $this->assertSame(1, substr_count($head, "\r\n\r\n"), 'The head must have exactly one blank-line separator');
    }

    public function testConvertDropsAppContentLengthAndTransferEncoding(): void
    {
        $head = $this->convertAndGetHead([
            'content-length' => ['123'],
            'transfer-encoding' => ['gzip'],
            'X-Keep' => ['yes'],
        ]);

        $this->assertStringNotContainsStringIgnoringCase('Content-Length', $head);
        $this->assertStringNotContainsStringIgnoringCase('Transfer-Encoding: gzip', $head);
        $this->assertSame(1, substr_count(strtolower($head), 'transfer-encoding:'));
        $this->assertStringContainsString("Transfer-Encoding: chunked\r\n", $head);
        $this->assertStringContainsString("X-Keep: yes\r\n", $head);
    }

    /**
     * @param array<string, string|list<string|null>> $headers
     */
    private function convertAndGetHead(array $headers): string
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(3))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $strategy = new StreamedResponseStrategy();
        $streamedResponse = new StreamedResponse(function (): void {
            echo 'content';
        });

        $strategy->convert($streamedResponse, $headers, $this->connection, '1.1');

        return (string) $sendCalls[0]['data'];
    }

    public function testConvertHandlesEmptyContent(): void
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(2))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $strategy = new StreamedResponseStrategy();

        $streamedResponse = new StreamedResponse(function (): void {
        });

        $workermanResponse = $strategy->convert($streamedResponse, [], $this->connection, '1.1');

        $this->assertSame('', $workermanResponse->rawBody());
        $this->assertSame(200, $workermanResponse->getStatusCode());

        $this->assertCount(2, $sendCalls);
        $this->assertStringStartsWith('HTTP/1.1 200 OK', $sendCalls[0]['data']);
        $this->assertStringContainsString('Transfer-Encoding: chunked', $sendCalls[0]['data']);
        $this->assertSame("0\r\n\r\n", $sendCalls[1]['data']);
    }

    public function testConvertCallbackExceptionCleansOB(): void
    {
        $this->connection->context = new \stdClass();

        $this->connection
            ->expects($this->atLeastOnce())
            ->method('send');

        $initialLevel = ob_get_level();

        $streamedResponse = new StreamedResponse(function (): never {
            echo 'partial';
            throw new \RuntimeException('intentional error');
        });

        $strategy = new StreamedResponseStrategy();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('intentional error');

        $strategy->convert($streamedResponse, [], $this->connection, '1.1');

        $this->assertSame($initialLevel, ob_get_level(), 'OB level should be restored after exception');
    }

    public function testHeadRequestSendsHeadOnlyWithNoBody(): void
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(1))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $callbackRan = false;
        $streamedResponse = new StreamedResponse(function () use (&$callbackRan): void {
            $callbackRan = true;
            echo 'must not run for HEAD';
        });

        $strategy = new StreamedResponseStrategy();

        $workermanResponse = $strategy->convert($streamedResponse, [], $this->connection, '1.1', 'HEAD');

        $this->assertFalse($callbackRan, 'HEAD must not execute the stream callback');
        $this->assertSame('', $workermanResponse->rawBody());
        $this->assertSame(200, $workermanResponse->getStatusCode());

        $this->assertCount(1, $sendCalls, 'HEAD must send only the head — no chunks, no chunked terminator');
        $this->assertStringStartsWith('HTTP/1.1 200 OK', $sendCalls[0]['data']);
        $this->assertStringContainsString('Transfer-Encoding: chunked', $sendCalls[0]['data']);
        $this->assertTrue($sendCalls[0]['raw']);
        $this->assertStringNotContainsString("0\r\n\r\n", $sendCalls[0]['data'], 'HEAD must not emit the chunked terminator body');
        $this->assertSame('', explode("\r\n\r\n", (string) $sendCalls[0]['data'], 2)[1] ?? '', 'HEAD must not emit a body after the head terminator');

        $this->assertInstanceOf(\stdClass::class, $this->connection->context);
        $this->assertTrue($this->connection->context->responseSentDirectly);
    }

    public function testHeadRequestHttp10SendsHeadOnlyWithNoBody(): void
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(1))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $callbackRan = false;
        $streamedResponse = new StreamedResponse(function () use (&$callbackRan): void {
            $callbackRan = true;
            echo 'must not run for HEAD';
        });

        $strategy = new StreamedResponseStrategy();

        $workermanResponse = $strategy->convert($streamedResponse, [], $this->connection, '1.0', 'HEAD');

        $this->assertFalse($callbackRan, 'HEAD must not execute the stream callback');
        $this->assertSame('', $workermanResponse->rawBody());
        $this->assertSame(200, $workermanResponse->getStatusCode());

        $this->assertCount(1, $sendCalls, 'HEAD must send only the head — no body bytes');
        $this->assertStringStartsWith('HTTP/1.0 200 OK', $sendCalls[0]['data']);
        $this->assertStringContainsString('Connection: close', $sendCalls[0]['data']);
        $this->assertStringNotContainsString('Transfer-Encoding', $sendCalls[0]['data']);
        $this->assertTrue($sendCalls[0]['raw']);
        $this->assertSame('', explode("\r\n\r\n", (string) $sendCalls[0]['data'], 2)[1] ?? '', 'HEAD must not emit a body after the head terminator');

        $this->assertInstanceOf(\stdClass::class, $this->connection->context);
        $this->assertTrue($this->connection->context->responseSentDirectly);
    }

    public function testBodylessStatus304SendsHeadOnlyWithNoTransferEncoding(): void
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(1))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $callbackRan = false;
        $streamedResponse = new StreamedResponse(function () use (&$callbackRan): void {
            $callbackRan = true;
            echo 'must not run for 304';
        }, Response::HTTP_NOT_MODIFIED);

        $strategy = new StreamedResponseStrategy();

        $workermanResponse = $strategy->convert($streamedResponse, [], $this->connection, '1.1');

        $this->assertFalse($callbackRan, '304 must not execute the stream callback');
        $this->assertSame('', $workermanResponse->rawBody());
        $this->assertSame(304, $workermanResponse->getStatusCode());

        $this->assertCount(1, $sendCalls, '304 must send only the head — no chunks, no chunked terminator');
        $this->assertStringStartsWith('HTTP/1.1 304 Not Modified', $sendCalls[0]['data']);
        $this->assertStringNotContainsString('Transfer-Encoding', $sendCalls[0]['data']);
        $this->assertTrue($sendCalls[0]['raw']);
        $this->assertSame('', explode("\r\n\r\n", (string) $sendCalls[0]['data'], 2)[1] ?? '', '304 must not emit a body after the head terminator');

        $this->assertInstanceOf(\stdClass::class, $this->connection->context);
        $this->assertTrue($this->connection->context->responseSentDirectly);
    }

    public function testBodylessStatus204SendsHeadOnlyWithNoTransferEncoding(): void
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(1))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $callbackRan = false;
        $streamedResponse = new StreamedResponse(function () use (&$callbackRan): void {
            $callbackRan = true;
            echo 'must not run for 204';
        }, Response::HTTP_NO_CONTENT);

        $strategy = new StreamedResponseStrategy();

        $workermanResponse = $strategy->convert($streamedResponse, [], $this->connection, '1.1');

        $this->assertFalse($callbackRan, '204 must not execute the stream callback');
        $this->assertSame('', $workermanResponse->rawBody());
        $this->assertSame(204, $workermanResponse->getStatusCode());

        $this->assertCount(1, $sendCalls, '204 must send only the head — no chunks, no chunked terminator');
        $this->assertStringStartsWith('HTTP/1.1 204 No Content', $sendCalls[0]['data']);
        $this->assertStringNotContainsString('Transfer-Encoding', $sendCalls[0]['data']);
        $this->assertTrue($sendCalls[0]['raw']);
        $this->assertSame('', explode("\r\n\r\n", (string) $sendCalls[0]['data'], 2)[1] ?? '', '204 must not emit a body after the head terminator');

        $this->assertInstanceOf(\stdClass::class, $this->connection->context);
        $this->assertTrue($this->connection->context->responseSentDirectly);
    }

    public function testConvertHttp11WithShouldCloseEchoesConnectionClose(): void
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(3))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $strategy = new StreamedResponseStrategy();

        $streamedResponse = new StreamedResponse(function (): void {
            echo 'chunk';
        });

        $workermanResponse = $strategy->convert($streamedResponse, [], $this->connection, '1.1', 'GET', true);

        $this->assertSame('', $workermanResponse->rawBody());
        $this->assertSame(200, $workermanResponse->getStatusCode());

        $this->assertCount(3, $sendCalls);
        $this->assertStringStartsWith('HTTP/1.1 200 OK', $sendCalls[0]['data']);
        $this->assertStringContainsString('Transfer-Encoding: chunked', $sendCalls[0]['data']);
        $this->assertStringContainsString("Connection: close\r\n", $sendCalls[0]['data'], 'HTTP/1.1 close reply must echo Connection: close');
        $this->assertTrue($sendCalls[0]['raw']);
    }

    public function testConvertHttp11KeepAliveDoesNotEmitConnectionClose(): void
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(3))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $strategy = new StreamedResponseStrategy();

        $streamedResponse = new StreamedResponse(function (): void {
            echo 'chunk';
        });

        $workermanResponse = $strategy->convert($streamedResponse, [], $this->connection, '1.1', 'GET', false);

        $this->assertSame('', $workermanResponse->rawBody());
        $this->assertSame(200, $workermanResponse->getStatusCode());

        $this->assertStringStartsWith('HTTP/1.1 200 OK', $sendCalls[0]['data']);
        $this->assertStringContainsString('Transfer-Encoding: chunked', $sendCalls[0]['data']);
        $this->assertStringNotContainsString('Connection:', $sendCalls[0]['data'], 'Keep-alive HTTP/1.1 must not emit a Connection header');
    }

    public function testConvertHttp11SuppressesAppConnectionKeepAliveHeader(): void
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(3))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $strategy = new StreamedResponseStrategy();

        $streamedResponse = new StreamedResponse(function (): void {
            echo 'chunk';
        });

        $strategy->convert($streamedResponse, ['Connection' => 'keep-alive'], $this->connection, '1.1', 'GET', true);

        $this->assertStringNotContainsString('Connection: keep-alive', $sendCalls[0]['data'], 'App-provided Connection must not duplicate the strategy-owned close header');
        $this->assertStringContainsString("Connection: close\r\n", $sendCalls[0]['data']);
        $this->assertSame(1, substr_count($sendCalls[0]['data'], 'Connection:'));
    }

    public function testHeadRequestHttp11WithShouldCloseEchoesConnectionClose(): void
    {
        $this->connection->context = new \stdClass();

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(1))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): void {
                $sendCalls[] = ['data' => $data, 'raw' => $raw];
            });

        $callbackRan = false;
        $streamedResponse = new StreamedResponse(function () use (&$callbackRan): void {
            $callbackRan = true;
        });

        $strategy = new StreamedResponseStrategy();

        $strategy->convert($streamedResponse, [], $this->connection, '1.1', 'HEAD', true);

        $this->assertFalse($callbackRan, 'HEAD must not execute the stream callback');
        $this->assertCount(1, $sendCalls);
        $this->assertStringStartsWith('HTTP/1.1 200 OK', $sendCalls[0]['data']);
        $this->assertStringContainsString('Transfer-Encoding: chunked', $sendCalls[0]['data']);
        $this->assertStringContainsString("Connection: close\r\n", $sendCalls[0]['data'], 'HTTP/1.1 HEAD close reply must echo Connection: close');
    }

    public function testConvertStopsAndDestroysConnectionWhenSendIsRefused(): void
    {
        $context = new \stdClass();
        $this->connection->context = $context;

        $sendCalls = [];
        $this->connection
            ->expects($this->exactly(2))
            ->method('send')
            ->willReturnCallback(function (mixed $data, bool $raw = false) use (&$sendCalls): bool {
                $sendCalls[] = $data;

                return count($sendCalls) === 1;
            });
        $this->connection->expects($this->once())->method('destroy');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $strategy = new StreamedResponseStrategy(1, $logger);

        $streamedResponse = new StreamedResponse(function (): void {
            foreach (['a', 'b', 'c'] as $part) {
                echo $part;
                ob_flush();
                flush();
            }
        });

        $strategy->convert($streamedResponse, [], $this->connection, '1.1');

        $this->assertCount(2, $sendCalls, 'No data is sent after the first refused chunk, not even the terminator');
        $this->assertStringNotContainsString("0\r\n\r\n", implode('', $sendCalls));
        $this->assertTrue($context->responseSentDirectly);
    }

    public function testFlagIsSetAfterHeadWhenCallbackThrows(): void
    {
        $context = new \stdClass();
        $this->connection->context = $context;
        $this->connection->method('send')->willReturn(true);

        $strategy = new StreamedResponseStrategy(1);

        $streamedResponse = new StreamedResponse(function (): never {
            echo 'first';
            ob_flush();
            flush();

            throw new \RuntimeException('callback boom');
        });

        try {
            $strategy->convert($streamedResponse, [], $this->connection, '1.1');
            $this->fail('The exception must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('callback boom', $e->getMessage());
        }

        $this->assertTrue($context->responseSentDirectly, 'The head is sent, so no error response may follow');
    }

    public function testConvertDoesNotDestroyConnectionWhenAllSendsSucceed(): void
    {
        $this->connection->context = new \stdClass();
        $this->connection->method('send')->willReturn(true);
        $this->connection->expects($this->never())->method('destroy');

        $strategy = new StreamedResponseStrategy();
        $strategy->convert(new StreamedResponse(static function (): void {
            echo 'ok';
        }), [], $this->connection, '1.1');
    }

    public function testBigStreamToStalledClientDestroysRealConnection(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertNotFalse($pair);
        [$serverSocket, $peer] = $pair;

        $connection = new TcpConnection(new Select(), $serverSocket, '127.0.0.1:12345');
        $connection->context = new \stdClass();

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        try {
            $loops = 0;
            $streamedResponse = new StreamedResponse(static function () use (&$loops): void {
                for ($i = 0; $i < 1024; ++$i) {
                    ++$loops;
                    echo str_repeat('x', 8192);
                    flush();
                }
            });

            (new StreamedResponseStrategy(8192, $logger))->convert($streamedResponse, [], $connection, '1.1');

            $this->assertSame(TcpConnection::STATUS_CLOSED, $connection->getStatus());
            $this->assertLessThan(1024, $loops, 'The callback stops after the refused chunk');
        } finally {
            @fclose($peer);
        }
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function answerKinds(): iterable
    {
        yield 'streamed' => [200, 'GET'];
        yield 'HEAD' => [200, 'HEAD'];
        yield '204' => [204, 'GET'];
        yield '304' => [304, 'GET'];
    }

    #[DataProvider('answerKinds')]
    public function testSessionCookieGoesOnceToTheClientOfTheRequest(int $status, string $method): void
    {
        $first = $this->recordingConnection($firstSent);
        $second = $this->recordingConnection($secondSent);
        $strategy = new StreamedResponseStrategy();
        $headers = ['Set-Cookie' => ['app=1'], 'X-App' => 'yes', 'Content-Length' => '9', 'Connection' => 'close', 'Transfer-Encoding' => 'chunked'];
        $answer = static fn(): StreamedResponse => new StreamedResponse(static function (): void {
        }, $status);

        $first->headers = ['Set-Cookie' => ['PHPSID=first; Path=/'], 'X-Other' => 'left'];
        $strategy->convert($answer(), $headers, $first, '1.1', $method, true);
        $head = $firstSent[0];
        $firstSent = [];
        $strategy->convert($answer(), [], $first, '1.1', $method);
        $strategy->convert($answer(), [], $second, '1.1', $method);

        self::assertStringContainsString("Set-Cookie: app=1\r\nSet-Cookie: PHPSID=first; Path=/\r\n", $head);
        self::assertSame(1, substr_count($head, 'PHPSID='));
        self::assertStringNotContainsString('X-Other', $head);
        self::assertStringNotContainsString('Content-Length', $head);
        self::assertSame(1, substr_count($head, "Connection: close\r\n"));
        self::assertSame($status === 200 ? 1 : 0, substr_count($head, "Transfer-Encoding: chunked\r\n"));
        self::assertStringNotContainsString('Set-Cookie', implode('', [...$firstSent, ...$secondSent]));
    }

    /**
     * @param-out list<string> $sent
     */
    private function recordingConnection(mixed &$sent): TcpConnection
    {
        $sent = [];
        $connection = $this->createMock(TcpConnection::class);
        $connection->context = new \stdClass();
        $connection->method('send')->willReturnCallback(static function (mixed $data) use (&$sent): void {
            $sent[] = (string) $data;
        });

        return $connection;
    }
}

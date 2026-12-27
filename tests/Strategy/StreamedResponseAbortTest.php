<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Strategy;

use CrazyGoat\WorkermanBundle\Http\Response\Strategy\StreamedResponseStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\ServerEvent;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Workerman\Connection\TcpConnection;

final class StreamedResponseAbortTest extends TestCase
{
    private const ITEMS = 1000;

    private int $produced = 0;

    /** @var list<array{string, string}> */
    private array $logs = [];

    private int $level = 0;

    /** @var list<array<mixed>> */
    private array $contexts = [];

    protected function setUp(): void
    {
        $this->produced = 0;
        $this->logs = [];
        $this->contexts = [];
        $this->level = ob_get_level();
    }

    /**
     * @return iterable<string, array{\Closure(self): StreamedResponse, string}>
     */
    public static function longResponses(): iterable
    {
        yield 'echo and flush' => [static fn(self $test): StreamedResponse => new StreamedResponse(static function () use ($test): void {
            foreach ($test->items() as $item) {
                echo $item;
                flush();
            }
        }), '1.1'];

        yield 'ob_flush for each small item' => [static fn(self $test): StreamedResponse => new StreamedResponse(static function () use ($test): void {
            foreach ($test->items(10) as $item) {
                echo $item;
                ob_flush();
            }
        }), '1.1'];

        yield 'echo, ob_flush and flush on HTTP/1.0' => [static fn(self $test): StreamedResponse => new StreamedResponse(static function () use ($test): void {
            foreach ($test->items() as $item) {
                echo $item;
                @ob_flush();
                flush();
            }
        }), '1.0'];

        yield 'nested buffer of the application' => [static fn(self $test): StreamedResponse => new StreamedResponse(static function () use ($test): void {
            foreach ($test->items() as $item) {
                ob_start();
                echo $item;
                ob_end_flush();
            }
        }), '1.1'];

        yield 'nested buffer that stays open' => [static fn(self $test): StreamedResponse => new StreamedResponse(static function () use ($test): void {
            ob_start(null, 16384);
            foreach ($test->items() as $item) {
                echo $item;
            }
        }), '1.1'];

        yield from self::streamWriterResponses();

        yield from self::indirectResponses();

        yield from self::symfonyResponses();
    }

    /**
     * @return iterable<string, array{\Closure(self): StreamedResponse, string}>
     */
    private static function streamWriterResponses(): iterable
    {
        yield 'CSV export with fputcsv' => [static fn(self $test): StreamedResponse => new StreamedResponse(static function () use ($test): void {
            $output = fopen('php://output', 'w');
            assert($output !== false);
            foreach ($test->items() as $item) {
                fputcsv($output, [$item], ',', '"', '');
            }
        }), '1.1'];

        yield 'fwrite to php://output' => [static fn(self $test): StreamedResponse => new StreamedResponse(static function () use ($test): void {
            $output = fopen('php://output', 'w');
            assert($output !== false);
            foreach ($test->items() as $item) {
                fwrite($output, $item);
            }
        }), '1.1'];

        yield 'printf' => [static fn(self $test): StreamedResponse => new StreamedResponse(static function () use ($test): void {
            foreach ($test->items() as $item) {
                printf('<%s>', $item);
            }
        }), '1.1'];

    }

    /**
     * @return iterable<string, array{\Closure(self): StreamedResponse, string}>
     */
    private static function symfonyResponses(): iterable
    {
        if (class_exists(StreamedJsonResponse::class)) {
            yield 'StreamedJsonResponse' => [static fn(self $test): StreamedResponse => new StreamedJsonResponse(['rows' => $test->items()]), '1.1'];
        }

        if (class_exists(EventStreamResponse::class)) {
            yield 'server-sent events' => [static fn(self $test): StreamedResponse => new EventStreamResponse(static function () use ($test): iterable {
                foreach ($test->items() as $item) {
                    yield new ServerEvent($item);
                }
            }), '1.1'];
        }
    }

    /**
     * @return iterable<string, array{\Closure(self): StreamedResponse, string}>
     */
    private static function indirectResponses(): iterable
    {
        yield 'echo in a callback that array_map() calls' => [static fn(self $test): StreamedResponse => new StreamedResponse(static function () use ($test): void {
            array_map(static function () use ($test): void {
                foreach ($test->items() as $item) {
                    echo $item;
                }
            }, [null]);
        }), '1.1'];

        yield 'echo in a Fiber' => [static fn(self $test): StreamedResponse => new StreamedResponse(static function () use ($test): void {
            (new \Fiber(static function () use ($test): void {
                foreach ($test->items() as $item) {
                    echo $item;
                }
            }))->start();
        }), '1.1'];

        if (function_exists('curl_init')) {
            yield 'echo in CURLOPT_WRITEFUNCTION' => [static fn(self $test): StreamedResponse => new StreamedResponse(static function () use ($test): void {
                $path = (string) tempnam(sys_get_temp_dir(), 'wmb');
                file_put_contents($path, str_repeat('x', 16 * 1024 * 1024));

                try {
                    $curl = curl_init('file://' . $path);
                    assert($curl !== false);
                    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 5);
                    curl_setopt($curl, CURLOPT_TIMEOUT, 30);
                    curl_setopt($curl, CURLOPT_WRITEFUNCTION, static function (\CurlHandle $curl, string $data) use ($test): int {
                        $test->countItem();
                        echo $data;

                        return strlen($data);
                    });
                    curl_exec($curl);
                } finally {
                    unlink($path);
                }
            }), '1.1'];
        }
    }

    /**
     * @param \Closure(self): StreamedResponse $factory
     */
    #[DataProvider('longResponses')]
    public function testRefusedChunkStopsTheCallback(\Closure $factory, string $protocolVersion): void
    {
        $this->assertSame('', $this->convert($factory($this), $protocolVersion));

        $this->assertLessThan(10, $this->produced);
        $this->assertCutAndQuiet();
    }

    /**
     * @return iterable<string, array{\Closure(resource): void}>
     */
    public static function multiWriteFunctions(): iterable
    {
        yield 'fpassthru' => [static function ($source): void {
            fpassthru($source);
        }];

        yield 'stream_copy_to_stream' => [static function ($source): void {
            $output = fopen('php://output', 'w');
            assert($output !== false);
            stream_copy_to_stream($source, $output);
        }];

        yield 'file_put_contents from a stream' => [static function ($source): void {
            file_put_contents('php://output', $source);
        }];

        yield 'SplFileObject::fpassthru' => [static function ($source): void {
            $file = new \SplTempFileObject(-1);
            $file->fwrite((string) stream_get_contents($source));
            $file->rewind();
            $file->fpassthru();
        }];
    }

    /**
     * @param \Closure(resource): void $write
     */
    #[DataProvider('multiWriteFunctions')]
    public function testMultiWriteFunctionRunsToItsEndAndTheNextEchoStops(\Closure $write): void
    {
        $source = tmpfile();
        $this->assertNotFalse($source);
        fwrite($source, str_repeat('x', 20 * 1024 * 1024));
        rewind($source);
        stream_filter_append($source, 'string.rot13', STREAM_FILTER_READ);

        $finished = false;
        $output = $this->convert(new StreamedResponse(function () use ($write, $source, &$finished): void {
            $write($source);
            $finished = true;

            foreach ($this->items() as $item) {
                echo $item;
            }
        }));

        $this->assertSame('', substr($output, 0, 100), strlen($output) . ' bytes escaped');
        $this->assertTrue($finished);
        $this->assertLessThan(10, $this->produced);
        $this->assertCutAndQuiet();
    }

    public function testDestructorOfAnArgumentOfTheCutCallWritesNothing(): void
    {
        $ignoreArgs = (string) ini_set('zend.exception_ignore_args', '0');

        try {
            $output = $this->convert(new StreamedResponse(function (): void {
                $this->writeItemsWithPrefix(new class implements \Stringable {
                    public function __toString(): string
                    {
                        return 'prefix';
                    }

                    public function __destruct()
                    {
                        echo 'destructed';
                    }
                });
            }));
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArgs);
        }

        $this->assertSame('', $output);
        $this->assertCutAndQuiet();
    }

    #[RequiresPhpExtension('zlib')]
    public function testCompressedCsvExportWritesNothingAfterTheCut(): void
    {
        $ignoreArgs = (string) ini_set('zend.exception_ignore_args', '0');

        try {
            $output = $this->convert(new StreamedResponse(function (): void {
                $stream = fopen('php://output', 'w');
                assert($stream !== false);
                stream_filter_append($stream, 'zlib.deflate', STREAM_FILTER_WRITE);
                $this->writeCsv($stream);
            }));
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArgs);
        }

        $this->assertSame(0, strlen($output), 'Bytes of the response body that escaped');
        $this->assertLessThan(20, $this->produced);
        $this->assertCutAndQuiet();
    }

    public function testCutResponseWritesNothingToStdout(): void
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../Fixtures/streamed_abort_stdout.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        $this->assertSame(0, proc_close($process), $stderr);
        $this->assertSame(0, strlen($stdout), 'Bytes of the response body on stdout');
        $this->assertSame('done', $stderr);
    }

    public function testFinallyBlocksRunAndTheirOutputIsDropped(): void
    {
        $finished = false;
        $output = $this->convert(new StreamedResponse(function () use (&$finished): void {
            try {
                foreach ($this->items() as $item) {
                    echo $item;
                }
            } finally {
                echo 'tail';
                $finished = true;
            }
        }));

        $this->assertTrue($finished);
        $this->assertSame('', $output);
        $this->assertCutAndQuiet();
    }

    public function testCallbackThatCatchesTheAbortDoesNotLeakOrGrowMemory(): void
    {
        $growth = 0;
        $output = $this->convert(new StreamedResponse(function () use (&$growth): void {
            $start = null;
            foreach ($this->items() as $item) {
                try {
                    echo str_repeat($item, 8);
                } catch (\Throwable) {
                    $start = memory_get_usage();
                }
                if ($start !== null) {
                    $growth = max($growth, memory_get_usage() - $start);
                }
            }
        }));

        $this->assertSame('', $output);
        $this->assertSame(self::ITEMS, $this->produced);
        $this->assertLessThan(16 * 1024 * 1024, $growth, '64 MB were written after the abort');
        $this->assertCutAndQuiet();
    }

    public function testHugeChunkDelaysTheAbortAndDoesNotLeak(): void
    {
        $output = $this->convert(new StreamedResponse(function (): void {
            echo str_repeat('x', 8 * 1024 * 1024);
            echo str_repeat('x', 8 * 1024 * 1024);
            foreach ($this->items() as $item) {
                echo $item;
            }
        }));

        $this->assertSame('', $output);
        $this->assertLessThan(10, $this->produced);
        $this->assertCutAndQuiet();
    }

    public function testExceptionThatWrapsTheAbortIsLoggedAsWarningAndNotThrown(): void
    {
        $this->convert(new StreamedResponse(function (): void {
            try {
                foreach ($this->items() as $item) {
                    echo $item;
                }
            } catch (\Throwable $e) {
                throw new \RuntimeException('wrapped', 0, $e);
            }
        }));

        $this->assertSame(['warning', 'warning'], array_column($this->logs, 0));
        $this->assertSame($this->level, ob_get_level());
    }

    public function testUnrelatedExceptionAfterACaughtAbortStillReachesTheCaller(): void
    {
        $response = new StreamedResponse(function (): void {
            try {
                foreach ($this->items() as $item) {
                    echo $item;
                }
            } catch (\Throwable) {
            }

            throw new \RuntimeException('application bug');
        });

        try {
            $this->convert($response);
            $this->fail('The exception must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('application bug', $e->getMessage());
        }

        $this->assertSame($this->level, ob_get_level());
    }

    /**
     * @return iterable<string, array{\Closure(): void, string}>
     */
    public static function bufferedCallbacks(): iterable
    {
        yield 'ob_clean()' => [static function (): void {
            echo 'SECRET';
            ob_clean();
            echo 'ok';
        }, 'ok'];
        yield 'ob_get_clean() of an own buffer' => [static function (): void {
            ob_start();
            echo 'ko';
            echo strrev((string) ob_get_clean());
        }, 'ok'];
        yield 'ob_get_clean() of the buffer of the bundle' => [static function (): void {
            echo 'SECRET';
            ob_get_clean();
        }, ''];
        yield 'nested buffers, the inner one is discarded' => [static function (): void {
            ob_start();
            echo 'o';
            ob_start();
            echo 'SECRET';
            ob_end_clean();
            echo 'k';
            ob_end_flush();
        }, 'ok'];
        yield 'nested buffer that stays open and is cleaned' => [static function (): void {
            ob_start();
            echo 'SECRET';
            ob_clean();
            echo 'ok';
        }, 'ok'];
    }

    /**
     * @param \Closure(): void $callback
     */
    #[DataProvider('bufferedCallbacks')]
    public function testOnlyTheOutputThatTheCallbackKeepsIsSent(\Closure $callback, string $body): void
    {
        foreach (['1.0', '1.1'] as $version) {
            $sent = '';
            $this->sendTo(new StreamedResponse($callback), $sent, $version);

            $frames = $body === '' ? '' : dechex(strlen($body)) . "\r\n{$body}\r\n";
            $this->assertSame($version === '1.0' ? $body : $frames . "0\r\n\r\n", substr($sent, (int) strpos($sent, "\r\n\r\n") + 4));
            $this->assertSame($this->level, ob_get_level());
        }
    }

    public function testAHeadRequestDoesNotRunTheCallback(): void
    {
        $sent = '';
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('send')->willReturnCallback(static function (string $data) use (&$sent): bool {
            $sent .= $data;

            return true;
        });

        (new StreamedResponseStrategy())->convert(new StreamedResponse(function (): never {
            $this->fail('The callback must not run');
        }), [], $connection, '1.1', 'HEAD');

        $this->assertStringEndsWith("\r\n\r\n", $sent);
        $this->assertSame($this->level, ob_get_level());
    }

    public function testBufferedOutputIsNotSentWhenTheCallbackThrows(): void
    {
        $sent = '';

        try {
            $this->sendTo(new StreamedResponse(static function (): never {
                echo 'SECRET';

                throw new \RuntimeException('application bug');
            }), $sent);
            $this->fail('The exception must reach the caller');
        } catch (\RuntimeException) {
        }

        $this->assertStringNotContainsString('SECRET', $sent);
    }

    public function testACutIsReportedWhenTheCallbackThenThrowsAnUnrelatedError(): void
    {
        try {
            $this->convert(new StreamedResponse(function (): void {
                try {
                    foreach ($this->items() as $item) {
                        echo $item;
                    }
                } catch (\Throwable) {
                }

                throw new \RuntimeException('application bug');
            }));
            $this->fail('The exception must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('application bug', $e->getMessage());
        }

        $this->assertSame(['warning', 'destroy'], array_column($this->logs, 0));
        $this->assertStringContainsString('Streamed response was cut', $this->logs[0][1]);
        $this->assertSame($this->level, ob_get_level());
    }

    public function testTheLoggerDoesNotGetTheWrappedExceptionObject(): void
    {
        $this->convert(new StreamedResponse(function (): void {
            try {
                foreach ($this->items() as $item) {
                    echo $item;
                }
            } catch (\Throwable $e) {
                throw new \RuntimeException('wrapped', 0, $e);
            }
        }));

        $context = $this->contexts[0];
        $this->assertSame(\RuntimeException::class, $context['exception_class']);
        $this->assertSame('wrapped', $context['exception_message']);
        $this->assertSame([], array_filter($context, is_object(...)));
    }

    public function testNextResponseIsSentAfterAnAbort(): void
    {
        $this->convert(new StreamedResponse(function (): void {
            foreach ($this->items() as $item) {
                echo $item;
            }
        }));

        $sent = '';
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('send')->willReturnCallback(static function (string $data) use (&$sent): bool {
            $sent .= $data;

            return true;
        });
        $connection->expects($this->never())->method('destroy');

        (new StreamedResponseStrategy())->convert(new StreamedResponse(static function (): void {
            echo 'next';
        }), [], $connection, '1.1');

        $this->assertStringEndsWith("\r\n\r\n4\r\nnext\r\n0\r\n\r\n", $sent);
        $this->assertSame($this->level, ob_get_level());
    }

    public function countItem(): void
    {
        ++$this->produced;
    }

    private function writeItemsWithPrefix(\Stringable $prefix): void
    {
        foreach ($this->items() as $item) {
            echo $prefix . $item;
        }
    }

    /**
     * @param resource $stream
     */
    private function writeCsv($stream): void
    {
        foreach ($this->items() as $item) {
            fputcsv($stream, [base64_encode($item . random_bytes(8192))], ',', '"', '');
        }
    }

    /**
     * @return \Generator<int, string>
     */
    public function items(int $size = 8192): \Generator
    {
        for ($i = 0; $i < self::ITEMS; ++$i) {
            ++$this->produced;

            yield str_repeat('x', $size);
        }
    }

    private function sendTo(StreamedResponse $response, string &$sent, string $protocolVersion = '1.1'): void
    {
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('send')->willReturnCallback(static function (string $data) use (&$sent): bool {
            $sent .= $data;

            return true;
        });

        (new StreamedResponseStrategy())->convert($response, [], $connection, $protocolVersion);
    }

    private function convert(StreamedResponse $response, string $protocolVersion = '1.1'): string
    {
        $sends = 0;
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('send')->willReturnCallback(static function () use (&$sends): bool {
            return ++$sends <= 2;
        });
        $connection->method('destroy')->willReturnCallback(function (): void {
            $this->logs[] = ['destroy', ''];
        });

        $logger = new class (function (string $level, string $message, array $context): void {
            $this->logs[] = [$level, $message];
            $this->contexts[] = $context;
        }) extends AbstractLogger {
            public function __construct(private readonly \Closure $record)
            {
            }

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                ($this->record)((string) $level, (string) $message, $context);
            }
        };

        ob_start();
        try {
            (new StreamedResponseStrategy(8192, $logger))->convert($response, [], $connection, $protocolVersion);
        } finally {
            $output = (string) ob_get_clean();
        }

        $this->logs = array_values(array_filter($this->logs, static fn(array $log): bool => $log[0] !== 'destroy'));

        return $output;
    }

    private function assertCutAndQuiet(): void
    {
        $this->assertSame(['warning'], array_column($this->logs, 0));
        $this->assertStringContainsString('Streamed response was cut', $this->logs[0][1]);
        $this->assertSame($this->level, ob_get_level());
    }
}

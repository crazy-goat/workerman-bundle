<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Http\AccessLog;
use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Middleware\CompressionMiddleware;
use CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware;
use CrazyGoat\WorkermanBundle\Middleware\StaticFilesRealPathCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Response;

final class StaticFilesRangeTest extends TestCase
{
    private const CONTENT = '0123456789';

    private const MTIME = 1_700_000_000;

    private string $root;

    protected function setUp(): void
    {
        $this->root = __DIR__ . '/data/range';
        if (!is_dir($this->root)) {
            mkdir($this->root, 0o777, true);
        }
        foreach (['file.txt' => self::CONTENT, 'file.txt.gz' => 'compressed', 'empty.txt' => ''] as $name => $content) {
            file_put_contents($this->root . '/' . $name, $content);
            touch($this->root . '/' . $name, self::MTIME);
        }
        StaticFilesRealPathCache::resetCache();
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->root . '/*') ?: []);
        rmdir($this->root);
    }

    /**
     * @return iterable<string, array{string, int, int, string}>
     */
    public static function satisfiableRanges(): iterable
    {
        yield 'first bytes' => ['bytes=0-3', 0, 4, 'bytes 0-3/10'];
        yield 'open end' => ['bytes=4-', 4, 6, 'bytes 4-9/10'];
        yield 'suffix' => ['bytes=-4', 6, 4, 'bytes 6-9/10'];
        yield 'suffix longer than the file' => ['bytes=-40', 0, 10, 'bytes 0-9/10'];
        yield 'end after the file' => ['bytes=8-99999999999999999999', 8, 2, 'bytes 8-9/10'];
        yield 'whole file' => ['bytes=0-', 0, 10, 'bytes 0-9/10'];
        yield 'unit in upper case' => ['Bytes=1-1', 1, 1, 'bytes 1-1/10'];
    }

    #[DataProvider('satisfiableRanges')]
    public function testARangeSendsAPartOfTheFile(string $range, int $offset, int $length, string $contentRange): void
    {
        $wire = $this->wire($this->get('/file.txt', "Range: {$range}\r\n"));

        self::assertStringStartsWith('HTTP/1.1 206 ', $wire);
        self::assertStringContainsString("\r\nContent-Range: {$contentRange}\r\n", $wire);
        self::assertStringContainsString("\r\nContent-Length: {$length}\r\n", $wire);
        self::assertStringContainsString("\r\nAccept-Ranges: bytes\r\n", $wire);
        self::assertStringEndsWith("\r\n\r\n" . substr(self::CONTENT, $offset, $length), $wire);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unsatisfiableRanges(): iterable
    {
        yield 'start at the end' => ['/file.txt', 'bytes=10-'];
        yield 'start after the end' => ['/file.txt', 'bytes=99999999999999999999-'];
        yield 'empty suffix' => ['/file.txt', 'bytes=-0'];
        yield 'empty file' => ['/empty.txt', 'bytes=0-'];
        yield 'empty suffix of an empty file' => ['/empty.txt', 'bytes=-0'];
        yield 'huge start and end' => ['/file.txt', 'bytes=99999999999999999998-99999999999999999999'];
    }

    #[DataProvider('unsatisfiableRanges')]
    public function testARangeAfterTheEndIs416(string $path, string $range): void
    {
        $response = $this->get($path, "Range: {$range}\r\n");

        self::assertSame(416, $response->getStatusCode());
        self::assertSame($path === '/empty.txt' ? 'bytes */0' : 'bytes */10', $response->getHeader('Content-Range'));
        self::assertNull($response->file);
        self::assertSame('', $response->rawBody());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ignoredRanges(): iterable
    {
        foreach (['', 'bytes=', 'bytes=-', 'bytes=3-1', 'bytes=a-b', 'bytes=0-1,3-4', 'items=0-3', 'bytes 0-3', 'bytes=+1-3'] as $range) {
            yield '"' . $range . '"' => ["Range: {$range}\r\n"];
        }
        yield 'end before the start, above PHP_INT_MAX' => ["Range: bytes=99999999999999999999-99999999999999999998\r\n"];
        yield 'end with fewer digits than the start' => ["Range: bytes=100000000000000000000-0099999999999999999999\r\n"];
        yield 'two header lines' => ["Range: bytes=0-1\r\nRange: bytes=3-4\r\n"];
    }

    #[DataProvider('ignoredRanges')]
    public function testAWrongRangeSendsTheWholeFile(string $headers): void
    {
        $wire = $this->wire($this->get('/file.txt', $headers));

        self::assertStringStartsWith('HTTP/1.1 200 ', $wire);
        self::assertStringNotContainsString('Content-Range', $wire);
        self::assertStringEndsWith("\r\n\r\n" . self::CONTENT, $wire);
    }

    public function testASuffixRangeOfAnEmptyFileSendsTheEmptyFile(): void
    {
        $wire = $this->wire($this->get('/empty.txt', "Range: bytes=-4\r\n"));

        self::assertStringStartsWith('HTTP/1.1 200 ', $wire);
        self::assertStringContainsString("\r\nContent-Length: 0\r\n", $wire);
        self::assertStringNotContainsString('Content-Range', $wire);
    }

    public function testIfRangeComparesStrongly(): void
    {
        $full = $this->get('/file.txt', '');
        $etag = $this->header($full, 'ETag');
        $date = $this->header($full, 'Last-Modified');
        $sent = fn(string $ifRange): string => substr($this->wire($this->get('/file.txt', "Range: bytes=0-3\r\nIf-Range: {$ifRange}\r\n")), 9, 3);

        self::assertSame('206', $sent($etag));
        self::assertSame('206', $sent($date));
        self::assertSame('200', $sent('W/' . $etag));
        self::assertSame('200', $sent('"old"'));
        self::assertSame('200', $sent(gmdate('D, d M Y H:i:s', self::MTIME + 1) . ' GMT'));
        self::assertSame('200', $sent(gmdate('D, d M Y H:i:s', self::MTIME - 1) . ' GMT'));
        self::assertSame('200', $sent('nonsense'));
        self::assertSame(200, $this->get('/file.txt', "Range: bytes=50-\r\nIf-Range: \"old\"\r\n")->getStatusCode());
    }

    public function testAMatchingIfNoneMatchStillGives304(): void
    {
        $etag = $this->header($this->get('/file.txt', ''), 'ETag');

        self::assertSame(304, $this->get('/file.txt', "Range: bytes=0-3\r\nIf-None-Match: {$etag}\r\n")->getStatusCode());
        self::assertSame(304, $this->get('/file.txt', "Range: bytes=50-\r\nIf-None-Match: {$etag}\r\n")->getStatusCode());
    }

    public function testHeadIgnoresTheRange(): void
    {
        $response = $this->get('/file.txt', "Range: bytes=50-\r\n", 'HEAD');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('bytes', $response->getHeader('Accept-Ranges'));
        self::assertNull($response->getHeader('Content-Range'));
        self::assertStringContainsString("\r\nContent-Length: 10\r\n", (string) $response);
    }

    public function testARangeAppliesToThePrecompressedFile(): void
    {
        $headers = "Accept-Encoding: gzip\r\nRange: bytes=-4\r\n";
        $response = $this->get('/file.txt', $headers, precompressed: ['gzip']);
        $etag = $this->header($response, 'ETag');
        $date = $this->header($response, 'Last-Modified');
        $wire = $this->wire($response);

        self::assertStringContainsString("\r\nContent-Range: bytes 6-9/10\r\n", $wire);
        self::assertStringContainsString("\r\nContent-Encoding: gzip\r\n", $wire);
        self::assertStringEndsWith("\r\n\r\nssed", $wire);
        self::assertSame('206', substr($this->wire($this->get('/file.txt', $headers . "If-Range: {$etag}\r\n", precompressed: ['gzip'])), 9, 3));
        self::assertSame('200', substr($this->wire($this->get('/file.txt', $headers . "If-Range: {$date}\r\n", precompressed: ['gzip'])), 9, 3));

        $unsatisfiable = $this->get('/file.txt', "Accept-Encoding: gzip\r\nRange: bytes=50-\r\n", precompressed: ['gzip']);
        self::assertSame('Accept-Encoding', $unsatisfiable->getHeader('Vary'));
        self::assertNull($unsatisfiable->getHeader('Content-Encoding'));
    }

    public function testCompressionLeavesRangeAnswersAsTheyAre(): void
    {
        file_put_contents($this->root . '/page.html', str_repeat('a', 4096));
        foreach (['bytes=0-3999' => 206, 'bytes=9999-' => 416] as $range => $status) {
            $request = $this->request('/page.html', "Range: {$range}\r\nAccept-Encoding: gzip\r\n");
            $static = new StaticFilesMiddleware($this->root);

            $response = (new CompressionMiddleware())($request, fn(Request $input): Response => $static($input, fn(): Response => new Response(404)));

            self::assertNull($response->getHeader('Content-Encoding'));
            self::assertSame($status === 416 ? 416 : 200, $response->getStatusCode());
        }
    }

    public function testTheAccessLogCountsTheBytesOfTheRange(): void
    {
        $log = $this->root . '/access.log';
        $accessLog = new AccessLog($log, 'test');
        $connection = $this->createMock(TcpConnection::class);
        $connection->context = new \stdClass();
        $response = $this->get('/file.txt', "Range: bytes=2-4\r\n");
        $accessLog->begin($connection);
        $this->wire($response);

        $accessLog->record($response);
        $accessLog->write($connection, $this->request('/file.txt', ''));

        self::assertStringContainsString('"GET /file.txt" 206 3 ', (string) file_get_contents($log));
    }

    private function header(Response $response, string $name): string
    {
        $value = $response->getHeader($name);
        self::assertIsString($value);

        return $value;
    }

    /**
     * @param string[] $precompressed
     */
    private function get(string $path, string $headers, string $method = 'GET', array $precompressed = []): Response
    {
        $middleware = new StaticFilesMiddleware($this->root, precompressed: $precompressed);

        return $middleware($this->request($path, $headers, $method), fn(): Response => new Response(404));
    }

    private function request(string $path, string $headers, string $method = 'GET'): Request
    {
        return new Request("{$method} {$path} HTTP/1.1\r\nHost: localhost\r\n{$headers}\r\n");
    }

    private function wire(Response $response): string
    {
        $sent = '';
        $connection = $this->createMock(TcpConnection::class);
        $connection->method('send')->willReturnCallback(function (mixed $data) use (&$sent): bool {
            $sent .= (string) $data;

            return true;
        });

        return \Workerman\Protocols\Http::encode($response, $connection) . $sent;
    }
}

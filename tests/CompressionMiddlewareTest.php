<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Exception\CompressionMiddlewareException;
use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Http\Response\ResponseConverter;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\BinaryFileResponseStrategy;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\DefaultResponseStrategy;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\HeadResponse;
use CrazyGoat\WorkermanBundle\Http\Response\Strategy\StreamedResponseStrategy;
use CrazyGoat\WorkermanBundle\Middleware\CompressionMiddleware;
use CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware;
use CrazyGoat\WorkermanBundle\Protocol\Http\Response\StreamedBinaryFileResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Response;

#[CoversClass(CompressionMiddleware::class)]
final class CompressionMiddlewareTest extends TestCase
{
    private const BODY_SIZE = 2000;

    public function testCompressesAndSetsHeaders(): void
    {
        $body = $this->body();
        $response = $this->handle(new Response(200, ['Content-Type' => 'application/json', 'Content-Length' => (string) self::BODY_SIZE], $body));

        self::assertSame('gzip', $response->getHeader('Content-Encoding'));
        self::assertSame('Accept-Encoding', $response->getHeader('Vary'));
        self::assertSame($body, gzdecode($response->rawBody()));
        self::assertNull($response->getHeader('Content-Length'));

        $wire = (string) $response;
        self::assertSame(1, substr_count($wire, 'Content-Length:'));
        self::assertStringContainsString("\r\nContent-Length: " . strlen($response->rawBody()) . "\r\n", $wire);
    }

    /**
     * @return iterable<string, array{string|null, bool}>
     */
    public static function acceptEncodingProvider(): iterable
    {
        yield 'none' => [null, false];
        yield 'empty' => ['', false];
        yield 'gzip' => ['gzip', true];
        yield 'upper case' => ['GZip', true];
        yield 'list' => ['br, gzip;q=0.5', true];
        yield 'gzip refused' => ['gzip;q=0', false];
        yield 'gzip refused, upper case q' => ['gzip;Q=0', false];
        yield 'gzip refused despite star' => ['*, gzip;q=0', false];
        yield 'star' => ['*', true];
        yield 'star refused' => ['*;q=0', false];
        yield 'other only' => ['br, deflate', false];
        yield 'identity only' => ['identity', false];
        yield 'identity preferred' => ['gzip;q=0.5, identity', false];
        yield 'identity less preferred' => ['gzip, identity;q=0.5', true];
        yield 'identity refused' => ['gzip, identity;q=0', true];
    }

    #[DataProvider('acceptEncodingProvider')]
    public function testAcceptEncoding(?string $header, bool $compressed): void
    {
        $response = $this->handle(new Response(200, ['Content-Type' => 'text/html'], $this->body()), $header);

        self::assertSame($compressed ? 'gzip' : null, $response->getHeader('Content-Encoding'));
        self::assertSame('Accept-Encoding', $response->getHeader('Vary'));
    }

    public function testBodyNotBiggerThanMinSizeStaysPlain(): void
    {
        $body = str_repeat('a', 1024);
        $response = $this->handle(new Response(200, ['Content-Type' => 'text/html'], $body));

        self::assertNull($response->getHeader('Content-Encoding'));
        self::assertSame($body, $response->rawBody());
        self::assertSame('Accept-Encoding', $response->getHeader('Vary'));

        self::assertSame('gzip', $this->handle(new Response(200, ['Content-Type' => 'text/html'], $body . 'a'))->getHeader('Content-Encoding'));
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function contentTypeProvider(): iterable
    {
        yield 'parameters and case' => [['Content-Type' => 'Text/HTML; charset=UTF-8'], true];
        yield 'header name case' => [['content-type' => 'application/json'], true];
        yield 'no content type is html on the wire' => [[], true];
        yield 'image' => [['Content-Type' => 'image/png'], false];
        yield 'prefix only' => [['Content-Type' => 'application/jsonx'], false];
        yield 'event stream' => [['Content-Type' => 'text/event-stream'], false];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('contentTypeProvider')]
    public function testContentTypes(array $headers, bool $compressed): void
    {
        $response = $this->handle(new Response(200, $headers, $this->body()));

        self::assertSame($compressed ? 'gzip' : null, $response->getHeader('Content-Encoding'));
        self::assertSame($compressed ? 'Accept-Encoding' : null, $response->getHeader('Vary'));
    }

    public function testEventStreamIsSkippedEvenWhenListed(): void
    {
        $middleware = new CompressionMiddleware(types: ['text/event-stream']);
        $response = $this->handle(new Response(200, ['Content-Type' => 'text/event-stream'], $this->body()), middleware: $middleware);

        self::assertNull($response->getHeader('Content-Encoding'));
    }

    public function testConfiguredTypesAreCaseInsensitive(): void
    {
        $middleware = new CompressionMiddleware(types: [' Application/Problem+JSON ']);
        $response = $this->handle(new Response(200, ['Content-Type' => 'application/problem+json'], $this->body()), middleware: $middleware);

        self::assertSame('gzip', $response->getHeader('Content-Encoding'));
    }

    /**
     * @return iterable<string, array{int, array<string, string>}>
     */
    public static function untouchedProvider(): iterable
    {
        yield 'already encoded' => [200, ['Content-Encoding' => 'br', 'ETag' => '"a"']];
        yield 'already encoded, other case' => [200, ['content-encoding' => 'gzip', 'ETag' => '"a"']];
        yield 'partial content' => [206, ['ETag' => '"a"']];
        yield 'content range' => [200, ['Content-Range' => 'bytes 0-1999/4000', 'ETag' => '"a"']];
        yield 'no-transform' => [200, ['Cache-Control' => 'public, No-Transform', 'ETag' => '"a"']];
        yield 'no content' => [204, ['ETag' => '"a"']];
        yield 'informational' => [103, ['ETag' => '"a"']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('untouchedProvider')]
    public function testResponseIsUntouched(int $status, array $headers): void
    {
        $headers = ['Content-Type' => 'text/html'] + $headers;
        $body = $this->body();
        $response = $this->handle(new Response($status, $headers, $body));

        self::assertSame($headers, $response->getHeaders());
        self::assertSame($body, $response->rawBody());
    }

    public function testChunkedResponseIsNotCompressed(): void
    {
        $response = $this->handle(new Response(200, ['Transfer-Encoding' => 'chunked'], $this->body()));

        self::assertNull($response->getHeader('Content-Encoding'));
    }

    public function testHeadIsNotCompressed(): void
    {
        $head = new HeadResponse(200, ['Content-Type' => 'text/html', 'ETag' => '"a"'], 5000);
        $response = $this->handle($head, method: 'HEAD');

        self::assertNull($response->getHeader('Content-Encoding'));
        self::assertSame('Accept-Encoding', $response->getHeader('Vary'));
        self::assertSame('"a"', $response->getHeader('ETag'));
        self::assertStringContainsString("Content-Length: 5000\r\n", (string) $response);
    }

    public function testHeadWithBodyIsNotCompressed(): void
    {
        $response = $this->handle(new Response(200, ['Content-Type' => 'text/html'], $this->body()), method: 'head');

        self::assertNull($response->getHeader('Content-Encoding'));
    }

    /**
     * @return iterable<string, array{string|array<int, string>, string}>
     */
    public static function varyProvider(): iterable
    {
        yield 'merged' => ['Cookie', 'Cookie, Accept-Encoding'];
        yield 'present' => ['Cookie, accept-encoding', 'Cookie, accept-encoding'];
        yield 'list' => [['Cookie', 'Origin, Cookie'], 'Cookie, Origin, Accept-Encoding'];
        yield 'star' => ['*', '*'];
    }

    /**
     * @param string|array<int, string> $vary
     */
    #[DataProvider('varyProvider')]
    public function testVaryIsMerged(string|array $vary, string $expected): void
    {
        $response = $this->handle(new Response(200, ['Content-Type' => 'text/html', 'vary' => $vary], $this->body()));

        $varyHeaders = array_filter($response->getHeaders(), static fn(string $name): bool => strcasecmp($name, 'Vary') === 0, ARRAY_FILTER_USE_KEY);
        self::assertSame([$expected], array_values($varyHeaders));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function etagProvider(): iterable
    {
        yield 'strong' => ['"abc"', 'W/"abc"'];
        yield 'weak' => ['W/"abc"', 'W/"abc"'];
    }

    #[DataProvider('etagProvider')]
    public function testEtagIsWeakOnCompressedResponse(string $etag, string $expected): void
    {
        $response = $this->handle(new Response(200, ['Content-Type' => 'text/html', 'Etag' => $etag], $this->body()));

        self::assertSame($expected, $response->getHeader('ETag') ?? $response->getHeader('Etag'));
    }

    public function testEtagStaysStrongOnPlainResponse(): void
    {
        $response = $this->handle(new Response(200, ['Content-Type' => 'text/html', 'ETag' => '"abc"'], $this->body()), null);

        self::assertSame('"abc"', $response->getHeader('ETag'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function notModifiedProvider(): iterable
    {
        yield 'client holds the compressed variant' => ['W/"abc"', '"abc"', 'W/"abc"'];
        yield 'compressed variant in a list' => ['"x", W/"abc"', '"abc"', 'W/"abc"'];
        yield 'client holds the plain variant' => ['"abc"', '"abc"', '"abc"'];
        yield 'weak etag' => ['W/"abc"', 'W/"abc"', 'W/"abc"'];
        yield 'tag with a comma' => ['W/"a,b"', '"a,b"', 'W/"a,b"'];
        yield 'tag with a comma in a list' => ['"x,y", W/"a,b"', '"a,b"', 'W/"a,b"'];
        yield 'part of a tag with a comma' => ['"x,W/"', '"a"', '"a"'];
    }

    #[DataProvider('notModifiedProvider')]
    public function testNotModifiedKeepsTheValidatorOfTheClient(string $ifNoneMatch, string $etag, string $expected): void
    {
        $response = $this->handle(new Response(304, ['ETag' => $etag]), headers: ['If-None-Match' => $ifNoneMatch]);

        self::assertSame($expected, $response->getHeader('ETag'));
        self::assertSame('Accept-Encoding', $response->getHeader('Vary'));
        self::assertNull($response->getHeader('Content-Encoding'));
        self::assertSame('', $response->rawBody());
    }

    public function testNotModifiedWithoutEtagIsUntouched(): void
    {
        $response = $this->handle(new Response(304, ['Cache-Control' => 'public']));

        self::assertSame(['Cache-Control' => 'public'], $response->getHeaders());
    }

    public function testConditionalRequestWithTheWeakEtagGives304(): void
    {
        $etag = $this->handle(new Response(200, ['Content-Type' => 'text/html', 'ETag' => '"abc"'], $this->body()))->getHeader('ETag');
        self::assertIsString($etag);

        $request = SymfonyRequest::create('/');
        $request->headers->set('If-None-Match', $etag);
        $symfonyResponse = (new SymfonyResponse($this->body()))->setEtag('abc');

        self::assertTrue($symfonyResponse->isNotModified($request));
    }

    public function testFileResponseIsUntouched(): void
    {
        $file = (new Response(200, ['Content-Type' => 'text/plain']))->withFile(__FILE__);
        $response = $this->handle($file);

        self::assertSame(['Content-Type' => 'text/plain'], $response->getHeaders());
        self::assertNotNull($response->file);
    }

    public function testAReusedResponseObjectIsNotChanged(): void
    {
        $body = $this->body();
        $headers = ['Content-Type' => 'text/html', 'ETag' => '"abc"', 'Content-Length' => (string) self::BODY_SIZE];
        $shared = new Response(200, $headers, $body);

        $first = $this->handle($shared);
        $second = $this->handle($shared, null);

        self::assertSame('gzip', $first->getHeader('Content-Encoding'));
        self::assertNull($second->getHeader('Content-Encoding'));
        self::assertSame($body, $second->rawBody());
        self::assertSame('"abc"', $second->getHeader('ETag'));
        self::assertSame($headers, $shared->getHeaders());
        self::assertSame($body, $shared->rawBody());
    }

    public function testAReused304ResponseObjectIsNotChanged(): void
    {
        $shared = new Response(304, ['ETag' => '"abc"']);

        $first = $this->handle($shared, headers: ['If-None-Match' => 'W/"abc"']);
        $second = $this->handle($shared, null, headers: ['If-None-Match' => '"abc"']);

        self::assertSame('W/"abc"', $first->getHeader('ETag'));
        self::assertSame('"abc"', $second->getHeader('ETag'));
        self::assertSame(['ETag' => '"abc"'], $shared->getHeaders());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fileMethodProvider(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'HEAD' => ['HEAD'];
    }

    #[DataProvider('fileMethodProvider')]
    public function testStaticFileGetsNoVary(string $method): void
    {
        $static = new StaticFilesMiddleware(__DIR__ . '/Fixtures');
        $response = (new CompressionMiddleware())(
            new Request("{$method} /test_download.txt HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: gzip\r\n\r\n"),
            static fn(Request $request): Response => $static($request, static fn(): Response => new Response(404)),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertNull($response->getHeader('Vary'));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function staticNotModifiedProvider(): iterable
    {
        yield 'strong tag' => [[], ''];
        yield 'weak tag' => [[], 'W/'];
        yield 'precompressed on' => [['gzip'], ''];
        yield 'precompressed on, weak tag' => [['gzip'], 'W/'];
    }

    /**
     * @param list<string> $precompressed
     */
    #[DataProvider('staticNotModifiedProvider')]
    public function testStaticNotModifiedAgreesWithTheOkResponse(array $precompressed, string $prefix): void
    {
        $static = new StaticFilesMiddleware(__DIR__ . '/Fixtures', precompressed: $precompressed);
        $next = static fn(Request $request): Response => $static($request, static fn(): Response => new Response(404));
        $head = "GET /test_download.txt HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: gzip\r\n";

        $ok = (new CompressionMiddleware())(new Request("{$head}\r\n"), $next);
        $etag = $ok->getHeader('ETag');
        self::assertIsString($etag);
        $notModified = (new CompressionMiddleware())(new Request("{$head}If-None-Match: {$prefix}{$etag}\r\n\r\n"), $next);

        self::assertSame(304, $notModified->getStatusCode());
        self::assertSame($etag, $notModified->getHeader('ETag'));
        self::assertSame($ok->getHeader('Vary'), $notModified->getHeader('Vary'));
        self::assertStringNotContainsString('Content-', (string) $notModified);
    }

    #[DataProvider('fileMethodProvider')]
    public function testBinaryFileResponseGetsNoVary(string $method): void
    {
        $converter = new ResponseConverter([new BinaryFileResponseStrategy(), new DefaultResponseStrategy()]);
        $file = new BinaryFileResponse(__FILE__, \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['Content-Type' => 'text/plain']);
        $converted = $converter->convert($file, $this->createMock(TcpConnection::class), '1.1', $method);

        self::assertNull($this->handle($converted, method: $method)->getHeader('Vary'));
    }

    /**
     * @return iterable<string, array{\Closure(): SymfonyResponse}>
     */
    public static function symfonyResponseProvider(): iterable
    {
        yield 'streamed' => [static fn(): SymfonyResponse => new StreamedResponse(static function (): void {
            echo str_repeat('a', 5000);
        }, \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['Content-Type' => 'text/html'])];
        yield 'binary file' => [static fn(): SymfonyResponse => new BinaryFileResponse(__FILE__, \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['Content-Type' => 'text/plain'])];
        yield 'streamed binary file' => [static fn(): SymfonyResponse => new StreamedBinaryFileResponse(__FILE__, \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['Content-Type' => 'text/plain'])];
    }

    /**
     * @param \Closure(): SymfonyResponse $factory
     */
    #[DataProvider('symfonyResponseProvider')]
    public function testStreamedAndFileResponsesAreNotCompressed(\Closure $factory): void
    {
        $converter = new ResponseConverter([new StreamedResponseStrategy(), new BinaryFileResponseStrategy(), new DefaultResponseStrategy()]);
        $connection = $this->createMock(TcpConnection::class);
        $converted = $converter->convert($factory(), $connection, '1.1', 'GET');

        $body = $converted->rawBody();
        $file = $converted->file;
        $response = $this->handle($converted);

        self::assertNull($response->getHeader('Content-Encoding'));
        self::assertSame($body, $response->rawBody());
        self::assertSame($file, $response->file);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidArgumentProvider(): iterable
    {
        yield 'negative min size' => [['minSize' => -1], '$minSize'];
        yield 'level too low' => [['level' => 0], '$level'];
        yield 'level too high' => [['level' => 10], '$level'];
        yield 'no types' => [['types' => []], '$types'];
        yield 'wildcard type' => [['types' => ['text/*']], '"text/*"'];
        yield 'type with parameter' => [['types' => ['text/html; charset=utf-8']], 'text/html; charset=utf-8'];
        yield 'not a media type' => [['types' => ['json']], '"json"'];
        yield 'not a string' => [['types' => [5]], 'int'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidArgumentProvider')]
    public function testInvalidArgumentsAreRejected(array $arguments, string $message): void
    {
        $this->expectException(CompressionMiddlewareException::class);
        $this->expectExceptionMessage($message);

        new CompressionMiddleware(...$arguments);
    }

    public function testMissingZlibIsReported(): void
    {
        $code = sprintf(
            'require %s; try { new %s(); } catch (%s $e) { echo $e->getMessage(); }',
            var_export(\dirname(__DIR__) . '/vendor/autoload.php', true),
            CompressionMiddleware::class,
            CompressionMiddlewareException::class,
        );
        $process = proc_open([PHP_BINARY, '-d', 'disable_functions=gzencode', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($process);

        self::assertStringContainsString('ext-zlib', $output);
    }

    public function testInstanceKeepsNoStateBetweenRequests(): void
    {
        $middleware = new CompressionMiddleware();

        $first = $this->handle(new Response(200, ['Content-Type' => 'text/html'], $this->body()), middleware: $middleware);
        $second = $this->handle(new Response(200, ['Content-Type' => 'text/html'], $this->body()), null, middleware: $middleware);

        self::assertSame('gzip', $first->getHeader('Content-Encoding'));
        self::assertNull($second->getHeader('Content-Encoding'));
        self::assertTrue((new \ReflectionClass($middleware))->isReadOnly());
    }

    /**
     * @param array<string, string> $headers
     */
    private function handle(
        Response $response,
        ?string $acceptEncoding = 'gzip',
        string $method = 'GET',
        array $headers = [],
        ?CompressionMiddleware $middleware = null,
    ): Response {
        if ($acceptEncoding !== null) {
            $headers['Accept-Encoding'] = $acceptEncoding;
        }
        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= "{$name}: {$value}\r\n";
        }

        return ($middleware ?? new CompressionMiddleware())(
            new Request("{$method} / HTTP/1.1\r\nHost: localhost\r\n{$lines}\r\n"),
            static fn(): Response => $response,
        );
    }

    private function body(): string
    {
        return str_repeat('a', self::BODY_SIZE);
    }
}

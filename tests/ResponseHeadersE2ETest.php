<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('e2e')]
final class ResponseHeadersE2ETest extends TestCase
{
    private const DATE = '/^Date: \w{3}, \d{2} \w{3} \d{4} [\d:]{8} GMT\r$/m';

    /**
     * @return iterable<string, array{string, int, bool, bool}>
     */
    public static function emptyStatuses(): iterable
    {
        foreach ([204, 304] as $status) {
            foreach (['GET', 'HEAD'] as $method) {
                foreach (['' => false, ' file' => true] as $kind => $file) {
                    foreach (['' => false, ', Connection: close' => true] as $suffix => $close) {
                        yield $method . ' ' . $status . $kind . $suffix => [$method, $status, $file, $close];
                    }
                }
            }
        }
    }

    #[DataProvider('emptyStatuses')]
    public function testEmptyStatusHasNoDefaultContentHeaders(string $method, int $status, bool $file, bool $close): void
    {
        $client = $this->connect();
        $target = '/response_test_status?status=' . $status . '&file=' . (int) $file;

        $head = $this->head($client, $method, $target, $close ? "Connection: close\r\n" : '');

        self::assertStringStartsWith('HTTP/1.1 ' . $status . ' ', $head);
        self::assertStringNotContainsStringIgnoringCase('Content-Type:', $head);
        self::assertStringNotContainsStringIgnoringCase('Content-Length:', $head);
        self::assertStringContainsString("ETag: \"abc\"\r\n", $head);
        self::assertSame(1, preg_match_all('/^date:/mi', $head));

        if ($close) {
            self::assertSame('', stream_get_contents($client));
            self::assertTrue(feof($client));

            return;
        }

        self::assertStringStartsWith('HTTP/1.1 200 ', $this->head($client, 'GET', '/response_test'));
        self::assertSame('hello from test controller', fread($client, 26));
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function staticResponses(): iterable
    {
        yield 'file' => ['/readme.txt', '', 200];
        yield 'HEAD of a file' => ['/readme.txt', '', 200];
        yield 'file that did not change' => ['/readme.txt', "If-None-Match: *\r\n", 304];
        yield 'blocked file' => ['/date_probe.sql', '', 404];
    }

    #[DataProvider('staticResponses')]
    public function testStaticResponseHasOneDateHeader(string $path, string $headers, int $status): void
    {
        $probe = __DIR__ . '/data/date_probe.sql';
        file_put_contents($probe, 'x');

        try {
            $head = $this->head($this->connect(), $this->dataName() === 'HEAD of a file' ? 'HEAD' : 'GET', $path, $headers);
        } finally {
            unlink($probe);
        }

        self::assertStringStartsWith('HTTP/1.1 ' . $status . ' ', $head);
        self::assertSame(1, preg_match_all(self::DATE, $head));
    }

    public function testDateOfTheApplicationIsKept(): void
    {
        $date = 'Thu, 01 Jan 1970 00:00:00 GMT';

        $head = $this->head($this->connect(), 'GET', '/response_test_status?status=200&date=' . rawurlencode($date));

        self::assertSame(1, preg_match_all('/^date:/mi', $head));
        self::assertStringContainsString("\r\nDate: {$date}\r\n", $head);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function staticRangeRequests(): iterable
    {
        foreach (['GET', 'HEAD'] as $method) {
            yield $method => [$method, ''];
            yield $method . ' with a range' => [$method, "Range: bytes=0-3\r\n"];
            yield $method . ' with a range and an old If-Range' => [$method, "Range: bytes=0-3\r\nIf-Range: \"old\"\r\n"];
        }
    }

    /**
     * @see https://github.com/crazy-goat/workerman-bundle/issues/1346
     */
    #[DataProvider('staticRangeRequests')]
    public function testAStaticFileDoesNotAnnounceRanges(string $method, string $headers): void
    {
        $client = $this->connect();

        $head = $this->head($client, $method, '/readme.txt', $headers . "Connection: close\r\n");

        self::assertStringStartsWith('HTTP/1.1 200 ', $head);
        self::assertStringNotContainsStringIgnoringCase('Accept-Ranges', $head);
        self::assertStringNotContainsStringIgnoringCase('Content-Range', $head);
        preg_match('/^Content-Length: (\d+)\r$/m', $head, $match);
        $length = (int) ($match[1] ?? 0);
        self::assertGreaterThan(4, $length);
        self::assertSame($method === 'HEAD' ? 0 : $length, strlen((string) stream_get_contents($client)));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function closingResponses(): iterable
    {
        $streamed = str_repeat('0123456789abcdef', 4096);
        $file = str_repeat('0123456789abcdef', 196608);
        yield 'plain' => ['GET', 'value=close', 'closing body'];
        yield 'mixed case' => ['GET', 'value=Close', 'closing body'];
        yield 'list of options' => ['GET', 'value=keep-alive,%20close', 'closing body'];
        yield 'HEAD' => ['HEAD', 'value=close', ''];
        yield 'streamed' => ['GET', 'kind=streamed', dechex(strlen($streamed)) . "\r\n" . $streamed . "\r\n0\r\n\r\n"];
        yield 'HEAD of a streamed response' => ['HEAD', 'kind=streamed', ''];
        yield 'file download' => ['GET', 'kind=file', $file];
    }

    /**
     * @see https://github.com/crazy-goat/workerman-bundle/issues/1374
     */
    #[DataProvider('closingResponses')]
    public function testTheConnectionClosesAfterAResponseThatAsksForIt(string $method, string $query, string $body): void
    {
        $client = $this->connect();

        $head = $this->head($client, $method, '/response_test_close?' . $query);

        self::assertStringStartsWith('HTTP/1.1 200 ', $head);
        self::assertSame(1, preg_match_all('/^Connection: [^\r]*close\r$/mi', $head), $head);
        $received = (string) stream_get_contents($client);
        self::assertFalse(stream_get_meta_data($client)['timed_out'], 'The server did not close the connection');
        self::assertTrue(feof($client));
        self::assertSame(strlen($body), strlen($received));
        self::assertTrue($body === $received);
    }

    /**
     * @return resource
     */
    private function connect()
    {
        $client = stream_socket_client('tcp://' . TestPorts::connectHost() . ':' . TestPorts::http(), $code, $error, 5.0);
        self::assertIsResource($client, (string) $error);
        stream_set_timeout($client, 5);

        return $client;
    }

    /**
     * @param resource $client
     */
    private function head($client, string $method, string $target, string $headers = ''): string
    {
        fwrite($client, "{$method} {$target} HTTP/1.1\r\nHost: localhost\r\n{$headers}\r\n");
        $head = '';
        do {
            $line = (string) fgets($client);
            self::assertNotSame('', $line, 'No response: ' . $head);
            $head .= $line;
        } while ($line !== "\r\n");

        return $head;
    }
}

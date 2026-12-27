<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('e2e')]
final class StaticRangeE2ETest extends TestCase
{
    private const BLOCK = '0123456789abcdef';

    private const FILE = __DIR__ . '/data/range_probe.txt';

    protected function tearDown(): void
    {
        if (is_file(self::FILE)) {
            unlink(self::FILE);
        }
    }

    /**
     * @return iterable<string, array{int, string, int, int}>
     */
    public static function ranges(): iterable
    {
        $small = 16 * 1024;
        $big = 8 * 1024 * 1024;
        yield 'small file' => [$small, 'bytes=5-1004', 5, 1000];
        yield 'big file, small range' => [$big, 'bytes=-1000', $big - 1000, 1000];
        yield 'big file, big range' => [$big, 'bytes=7-' . (6 * 1024 * 1024), 7, 6 * 1024 * 1024 - 6];
        yield 'big file, rest of the file' => [$big, 'bytes=11-', 11, $big - 11];
    }

    #[DataProvider('ranges')]
    public function testARangeArrivesAndTheConnectionStaysUsable(int $size, string $range, int $offset, int $length): void
    {
        $content = str_repeat(self::BLOCK, $size >> 4);
        file_put_contents(self::FILE, $content);
        $client = $this->connect();

        foreach (['', "Connection: close\r\n"] as $headers) {
            $head = $this->send($client, "Range: {$range}\r\n{$headers}");
            $body = $this->read($client, $length);

            self::assertStringStartsWith('HTTP/1.1 206 ', $head);
            self::assertStringContainsString("\r\nContent-Length: {$length}\r\n", $head);
            self::assertStringContainsString(sprintf("\r\nContent-Range: bytes %d-%d/%d\r\n", $offset, $offset + $length - 1, $size), $head);
            self::assertSame(md5(substr($content, $offset, $length)), md5($body));
        }

        self::assertSame('', stream_get_contents($client));
        self::assertTrue(feof($client));
    }

    /**
     * @return resource
     */
    private function connect()
    {
        $client = stream_socket_client('tcp://' . TestPorts::connectHost() . ':' . TestPorts::http(), $errorCode, $errorMessage, 2);
        self::assertIsResource($client, (string) $errorMessage);
        stream_set_timeout($client, 10);

        return $client;
    }

    /**
     * @param resource $client
     */
    private function send($client, string $headers): string
    {
        fwrite($client, "GET /range_probe.txt HTTP/1.1\r\nHost: localhost\r\n{$headers}\r\n");
        $head = '';
        do {
            $line = (string) fgets($client);
            self::assertNotSame('', $line, 'No response: ' . $head);
            $head .= $line;
        } while ($line !== "\r\n");

        return $head;
    }

    /**
     * @param resource $client
     */
    private function read($client, int $length): string
    {
        $body = '';
        while (strlen($body) < $length) {
            $chunk = (string) fread($client, max(1, $length - strlen($body)));
            self::assertNotSame('', $chunk, sprintf('%d of %d bytes', strlen($body), $length));
            $body .= $chunk;
        }

        return $body;
    }
}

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

        if ($close) {
            self::assertSame('', stream_get_contents($client));
            self::assertTrue(feof($client));

            return;
        }

        self::assertStringStartsWith('HTTP/1.1 200 ', $this->head($client, 'GET', '/response_test'));
        self::assertSame('hello from test controller', fread($client, 26));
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

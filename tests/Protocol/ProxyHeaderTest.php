<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Protocol;

use CrazyGoat\WorkermanBundle\Exception\ProxyProtocolException;
use CrazyGoat\WorkermanBundle\Protocol\ProxyHeader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProxyHeader::class)]
final class ProxyHeaderTest extends TestCase
{
    private const SIGNATURE = "\r\n\r\n\0\r\nQUIT\n";

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function valid(): iterable
    {
        yield 'TCP4' => ["PROXY TCP4 192.0.2.1 198.51.100.1 0 65535\r\n", '192.0.2.1:0'];
        yield 'TCP6' => ["PROXY TCP6 2001:DB8::0001 ::1 80 443\r\n", '2001:db8::1:80'];
        yield 'the longest line' => ["PROXY UNKNOWN ffff:f...f:ffff " . \str_repeat('f', 75) . "\r\n", null];
        yield 'UNKNOWN' => ["PROXY UNKNOWN\r\n", null];
        yield 'LOCAL with a family that does not exist' => [self::v2(0x20, 0xFF, 'ab'), null];
        yield 'UNSPEC' => [self::v2(0x21, 0x00, ''), null];
        yield 'UNIX' => [self::v2(0x21, 0x31, \str_repeat("\0", 216)), null];
        yield 'INET without a protocol' => [self::v2(0x21, 0x10, \str_repeat("\1", 12)), null];
        yield 'INET DGRAM' => [self::v2(0x21, 0x12, "\xC0\0\2\1\xC0\0\2\2\0\x07\0\x08"), '192.0.2.1:7'];
        yield 'INET6 STREAM' => [self::v2(0x21, 0x21, \str_repeat("\0", 15) . "\1" . \str_repeat("\0", 16) . "\1\0\0\x50"), '::1:256'];
        yield 'the longest payload' => [self::v2(0x21, 0x00, \str_repeat('t', ProxyHeader::MAX_V2_PAYLOAD)), null];
    }

    #[DataProvider('valid')]
    public function testReadsAHeaderWithoutAByteOfTheRequest(string $header, ?string $address): void
    {
        $stream = $header . "GET / HTTP/1.1\r\n\r\n";
        $read = '';
        while (!($result = ProxyHeader::parse($read)) instanceof ProxyHeader) {
            self::assertGreaterThan(0, $result);
            $read .= \substr($stream, \strlen($read), $result);
        }

        self::assertSame($header, $read);
        self::assertSame($address, $result->address);
    }

    #[DataProvider('valid')]
    public function testEveryPrefixAsksForMoreBytes(string $header, ?string $address): void
    {
        for ($length = 0; $length < \strlen($header); $length += $length < 64 ? 1 : 97) {
            self::assertIsInt(ProxyHeader::parse(\substr($header, 0, $length)), (string) $length);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        yield 'HTTP' => ['GET / HTTP/1.1'];
        yield 'POST' => ['P0'];
        yield 'lower case' => ["proxy TCP4 192.0.2.1 192.0.2.2 1 2\r\n"];
        yield 'two spaces' => ["PROXY TCP4  192.0.2.1 192.0.2.2 1 2\r\n"];
        yield 'space at the end' => ["PROXY TCP4 192.0.2.1 192.0.2.2 1 2 \r\n"];
        yield 'UNKNOWN without a space' => ["PROXY UNKNOWNS\r\n"];
        yield 'UDP4' => ["PROXY UDP4 192.0.2.1 192.0.2.2 1 2\r\n"];
        yield 'leading zero in an address' => ["PROXY TCP4 192.0.2.01 192.0.2.2 1 2\r\n"];
        yield 'short address' => ["PROXY TCP4 127.1 192.0.2.2 1 2\r\n"];
        yield 'IPv6 as TCP4' => ["PROXY TCP4 ::1 192.0.2.2 1 2\r\n"];
        yield 'IPv4 as TCP6' => ["PROXY TCP6 192.0.2.1 ::1 1 2\r\n"];
        yield 'zone' => ["PROXY TCP6 fe80::1%eth0 ::1 1 2\r\n"];
        yield 'NUL' => ["PROXY TCP4 192.0.2.1\0 192.0.2.2 1 2\r\n"];
        yield 'bad destination' => ["PROXY TCP4 192.0.2.1 nowhere 1 2\r\n"];
        yield 'port too big' => ["PROXY TCP4 192.0.2.1 192.0.2.2 65536 2\r\n"];
        yield 'port with a leading zero' => ["PROXY TCP4 192.0.2.1 192.0.2.2 1 02\r\n"];
        yield 'port with a sign' => ["PROXY TCP4 192.0.2.1 192.0.2.2 +1 2\r\n"];
        yield 'line of 108 bytes' => ["PROXY UNKNOWN " . \str_repeat('f', 92) . "\r\n"];
        yield '107 bytes without the end' => ["PROXY UNKNOWN " . \str_repeat('f', 93)];
        yield 'version 3' => [self::v2(0x31, 0x11, \str_repeat("\0", 12))];
        yield 'command 2' => [self::v2(0x22, 0x11, \str_repeat("\0", 12))];
        yield 'family 4' => [self::v2(0x21, 0x41, '')];
        yield 'protocol 3' => [self::v2(0x21, 0x13, \str_repeat("\0", 12))];
        yield 'short INET' => [self::v2(0x21, 0x11, \str_repeat("\0", 11))];
        yield 'short INET6' => [self::v2(0x21, 0x21, \str_repeat("\0", 35))];
        yield 'short UNIX' => [self::v2(0x21, 0x31, \str_repeat("\0", 215))];
        yield 'too long' => [self::v2(0x21, 0x00, \str_repeat('t', ProxyHeader::MAX_V2_PAYLOAD + 1))];
        yield 'broken signature' => ["\r\n\r\n\0\r\nQUIT\r"];
    }

    #[DataProvider('invalid')]
    public function testRefusesAnInvalidHeader(string $bytes): void
    {
        $this->expectException(ProxyProtocolException::class);

        ProxyHeader::parse($bytes);
    }

    private static function v2(int $command, int $family, string $payload): string
    {
        return self::SIGNATURE . \chr($command) . \chr($family) . \pack('n', \strlen($payload)) . $payload;
    }
}

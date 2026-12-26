<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Exception\ProxyProtocolException;
use CrazyGoat\WorkermanBundle\Worker\ListenScheme;
use CrazyGoat\WorkermanBundle\Worker\ProxyProtocol;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProxyProtocol::class)]
final class ProxyProtocolTest extends TestCase
{
    public function testIsOffWithoutTheOption(): void
    {
        self::assertNull(ProxyProtocol::fromConfig(null, ListenScheme::Https, 'web'));
        self::assertNull(ProxyProtocol::fromConfig(['enabled' => false, 'trusted_sources' => []], ListenScheme::Https, 'web'));
    }

    /**
     * @return iterable<string, array{mixed, ListenScheme, string}>
     */
    public static function wrongConfig(): iterable
    {
        yield 'https' => [['127.0.0.1'], ListenScheme::Https, 'works only with http://, not with https://'];
        yield 'unix socket' => [['127.0.0.1'], ListenScheme::HttpUnix, 'not with http+unix://'];
        yield 'no sources' => [[], ListenScheme::Http, 'needs "trusted_sources"'];
        yield 'a string' => ['127.0.0.1', ListenScheme::Http, 'needs "trusted_sources"'];
        foreach ([null, '', 12, 'localhost', '10.0.0.0/33', '::1/129', '10.0.0.0/', '10.0.0.0/08', '10.0.0.0/8 ', '10.0.0/8', '[::1]', 'REMOTE_ADDR', '*'] as $entry) {
            yield 'entry ' . \var_export($entry, true) => [['127.0.0.1', $entry], ListenScheme::Http, 'has a wrong entry'];
        }
    }

    #[DataProvider('wrongConfig')]
    public function testRefusesAWrongConfig(mixed $sources, ListenScheme $scheme, string $message): void
    {
        $this->expectException(ProxyProtocolException::class);
        $this->expectExceptionMessage($message);

        ProxyProtocol::fromConfig(['enabled' => true, 'trusted_sources' => $sources], $scheme, 'web');
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function peers(): iterable
    {
        yield 'address' => ['10.0.0.1', '10.0.0.1', true];
        yield 'other address' => ['10.0.0.1', '10.0.0.2', false];
        yield 'range' => ['10.0.0.0/8', '10.255.0.1', true];
        yield 'outside the range' => ['10.0.0.0/8', '11.0.0.1', false];
        yield 'mapped peer, IPv4 range' => ['10.0.0.0/8', '[::ffff:10.0.0.1]', true];
        yield 'mapped peer outside the range' => ['10.0.0.0/8', '[::ffff:11.0.0.1]', false];
        yield 'mapped peer, mapped entry' => ['::ffff:10.0.0.1', '[::ffff:10.0.0.1]', true];
        yield 'IPv4 peer, mapped entry' => ['::ffff:10.0.0.1', '10.0.0.1', false];
        yield 'IPv6 range' => ['2001:db8::/32', '[2001:db8::5]', true];
        yield 'IPv6 outside the range' => ['2001:db8::/32', '[2001:db9::5]', false];
        yield 'IPv6 with a zone' => ['fe80::/10', '[fe80::1%en0]', true];
        yield 'all of IPv4 does not trust IPv6' => ['0.0.0.0/0', '[2001:db8::5]', false];
        yield 'all of IPv6 does not trust IPv4' => ['::/0', '10.0.0.1', false];
        yield 'compatible address is not mapped' => ['10.0.0.0/8', '[::10.0.0.1]', false];
        yield 'no peer address' => ['0.0.0.0/0', '', false];
    }

    #[DataProvider('peers')]
    public function testMatchesThePeer(string $source, string $peer, bool $trusted): void
    {
        $protocol = ProxyProtocol::fromConfig(['enabled' => true, 'trusted_sources' => [$source]], ListenScheme::Http, 'web');

        self::assertSame($trusted, $protocol?->isTrusted($peer));
    }
}

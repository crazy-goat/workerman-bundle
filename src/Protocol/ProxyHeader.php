<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Protocol;

use CrazyGoat\WorkermanBundle\Exception\ProxyProtocolException;

/**
 * @internal
 * @see https://www.haproxy.org/download/2.9/doc/proxy-protocol.txt
 */
final readonly class ProxyHeader
{
    public const MAX_V1_LENGTH = 107;

    public const MAX_V2_PAYLOAD = 4096;

    private const MIN_LENGTH = 15;

    private const V1_PREFIX = 'PROXY ';

    private const V2_SIGNATURE = "\r\n\r\n\0\r\nQUIT\n";

    private const V2_FIXED_LENGTH = 16;

    private const V2_ADDRESS_LENGTHS = [0, 12, 36, 216];

    private function __construct(public ?string $address)
    {
    }

    /**
     * @throws ProxyProtocolException
     */
    public static function parse(string $buffer): self|int
    {
        if ($buffer === '') {
            return self::MIN_LENGTH;
        }

        if (strncmp($buffer, self::V2_SIGNATURE, min(\strlen($buffer), \strlen(self::V2_SIGNATURE))) === 0) {
            return self::parseBinary($buffer);
        }

        if (strncmp($buffer, self::V1_PREFIX, min(\strlen($buffer), \strlen(self::V1_PREFIX))) === 0) {
            return self::parseText($buffer);
        }

        throw new ProxyProtocolException('no PROXY protocol header');
    }

    /**
     * @throws ProxyProtocolException
     */
    private static function parseText(string $buffer): self|int
    {
        $length = \strlen($buffer);
        $end = strpos($buffer, "\r\n");
        if ($end === false ? $length >= self::MAX_V1_LENGTH : $end + 2 > self::MAX_V1_LENGTH) {
            throw new ProxyProtocolException('the version 1 header is too long');
        }

        if ($end === false) {
            return $length < self::MIN_LENGTH ? self::MIN_LENGTH - $length : (str_ends_with($buffer, "\r") ? 1 : 2);
        }

        $line = substr($buffer, 0, $end);
        if ($line === 'PROXY UNKNOWN' || str_starts_with($line, 'PROXY UNKNOWN ')) {
            return new self(null);
        }

        $fields = explode(' ', $line);
        if (\count($fields) !== 6) {
            throw new ProxyProtocolException('bad version 1 header');
        }

        [, $protocol, $source, $destination, $sourcePort, $destinationPort] = $fields;
        $flag = match ($protocol) {
            'TCP4' => \FILTER_FLAG_IPV4,
            'TCP6' => \FILTER_FLAG_IPV6,
            default => throw new ProxyProtocolException('bad protocol in the version 1 header'),
        };
        foreach ([$source, $destination] as $ip) {
            if (filter_var($ip, \FILTER_VALIDATE_IP, $flag) === false) {
                throw new ProxyProtocolException('bad address in the version 1 header');
            }
        }
        foreach ([$sourcePort, $destinationPort] as $port) {
            if (preg_match('/^(?:0|[1-9][0-9]{0,4})$/D', $port) !== 1 || (int) $port > 65535) {
                throw new ProxyProtocolException('bad port in the version 1 header');
            }
        }

        return new self(inet_ntop((string) inet_pton($source)) . ':' . $sourcePort);
    }

    /**
     * @throws ProxyProtocolException
     */
    private static function parseBinary(string $buffer): self|int
    {
        $length = \strlen($buffer);
        if ($length < self::V2_FIXED_LENGTH) {
            return self::V2_FIXED_LENGTH - $length;
        }

        $command = \ord($buffer[12]);
        if ($command !== 0x20 && $command !== 0x21) {
            throw new ProxyProtocolException('bad version or command in the version 2 header');
        }

        $size = (\ord($buffer[14]) << 8) | \ord($buffer[15]);
        if ($size > self::MAX_V2_PAYLOAD) {
            throw new ProxyProtocolException('the version 2 header is too long');
        }

        $family = $command === 0x21 ? self::addressFamily(\ord($buffer[13]), $size) : 0;

        if ($length < self::V2_FIXED_LENGTH + $size) {
            return self::V2_FIXED_LENGTH + $size - $length;
        }

        if ($family !== 1 && $family !== 2) {
            return new self(null);
        }

        $bytes = $family === 1 ? 4 : 16;
        $ip = inet_ntop(substr($buffer, self::V2_FIXED_LENGTH, $bytes));
        $port = substr($buffer, self::V2_FIXED_LENGTH + 2 * $bytes, 2);

        return new self($ip . ':' . ((\ord($port[0]) << 8) | \ord($port[1])));
    }

    /**
     * @throws ProxyProtocolException
     */
    private static function addressFamily(int $byte, int $size): int
    {
        $family = $byte >> 4;
        $transport = $byte & 0x0F;
        if ($family > 3 || $transport > 2) {
            throw new ProxyProtocolException('bad address family or protocol in the version 2 header');
        }

        if ($size < self::V2_ADDRESS_LENGTHS[$family]) {
            throw new ProxyProtocolException('the version 2 header is too short for its address family');
        }

        return $transport === 0 ? 0 : $family;
    }
}

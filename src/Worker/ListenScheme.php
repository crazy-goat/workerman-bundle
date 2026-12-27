<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Exception\InvalidListenAddressException;
use CrazyGoat\WorkermanBundle\Exception\UnsupportedListenSchemeException;

/**
 * @see https://github.com/crazy-goat/workerman-bundle?tab=readme-ov-file
 */
enum ListenScheme: string
{
    case Http = 'http';
    case Https = 'https';
    case HttpUnix = 'http+unix';

    /**
     * @throws UnsupportedListenSchemeException
     */
    public static function fromListen(string $listen): self
    {
        return match (true) {
            str_starts_with($listen, 'https://') => self::Https,
            str_starts_with($listen, 'http+unix://') => self::HttpUnix,
            str_starts_with($listen, 'https+unix://') => throw new UnsupportedListenSchemeException(sprintf(
                'TLS is not supported on a Unix socket in "%s". Use http+unix:// and end TLS in the reverse proxy.',
                $listen,
            )),
            str_starts_with($listen, 'wss://'),
            str_starts_with($listen, 'ws://') => throw new UnsupportedListenSchemeException(sprintf(
                'WebSocket listeners (ws://, wss://) are not supported yet in "%s". Use http:// or https://.',
                $listen,
            )),
            str_starts_with($listen, 'http://')  => self::Http,
            default => throw new UnsupportedListenSchemeException(sprintf(
                'Unsupported listen scheme in "%s". Supported schemes: http://, https://, http+unix://',
                $listen,
            )),
        };
    }

    /**
     * @throws InvalidListenAddressException
     */
    public function assertValidAddress(
        string $listen,
        string $serverName,
        bool $allowZeroPort = true,
        bool $allowTrailingSlash = true,
        bool $allowIpv6Zone = true,
    ): void {
        if ($this === self::HttpUnix) {
            return;
        }

        $address = substr($listen, \strlen($this->value . '://'));
        $pattern = '#^(?:\[(?<ipv6>[0-9A-Fa-f:.]+(?:%[A-Za-z0-9._~-]+)?)\]|(?<host>[A-Za-z0-9._-]+)):(?<port>[0-9]+)(?<slash>/)?$#D';

        if (preg_match($pattern, $address, $matches) !== 1
            || (!$allowTrailingSlash && ($matches['slash'] ?? '') !== '')
            || (!$allowZeroPort && \strlen($matches['port']) > 5)
            || (int) $matches['port'] > 65535
            || (!$allowZeroPort && (int) $matches['port'] < 1)
            || !$this->isValidIpv6($matches['ipv6'], $allowIpv6Zone)
        ) {
            throw new InvalidListenAddressException(sprintf(
                'Invalid listen address "%s" for server "%s". Use a host and a port from %d to 65535, for example http://127.0.0.1:8080. Write an IPv6 address in brackets, for example http://[::1]:9000.',
                $listen,
                $serverName,
                $allowZeroPort ? 0 : 1,
            ));
        }
    }

    private function isValidIpv6(string $ipv6, bool $allowZone): bool
    {
        if ($ipv6 === '') {
            return true;
        }

        $zonePosition = strpos($ipv6, '%');
        if ($zonePosition !== false && !$allowZone) {
            return false;
        }

        $address = $zonePosition === false ? $ipv6 : substr($ipv6, 0, $zonePosition);

        return filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) !== false;
    }

    public function workermanPrefix(): string
    {
        return match ($this) {
            self::Http, self::Https => 'http://',
            self::HttpUnix => 'unix://',
        };
    }

    public function transport(): string
    {
        return match ($this) {
            self::Https    => 'ssl',
            self::Http     => 'tcp',
            self::HttpUnix => 'unix',
        };
    }

    public function requiresSslContext(): bool
    {
        return $this->transport() === 'ssl';
    }
}

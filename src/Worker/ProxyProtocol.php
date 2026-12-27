<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Exception\ProxyProtocolException;
use CrazyGoat\WorkermanBundle\Protocol\ProxyHeader;
use Symfony\Component\HttpFoundation\IpUtils;
use Workerman\Connection\TcpConnection;
use Workerman\Worker;

/**
 * @internal
 */
final class ProxyProtocol
{
    private const LOG_INTERVAL = 10;

    private int $loggedAt = 0;

    private int $notLogged = 0;

    /**
     * @param list<string> $trustedSources
     */
    private function __construct(private readonly array $trustedSources, private readonly string $serverName)
    {
    }

    /**
     * @throws ProxyProtocolException
     */
    public static function fromConfig(mixed $config, ListenScheme $scheme, string $serverName): ?self
    {
        if (!\is_array($config) || !($config['enabled'] ?? false)) {
            return null;
        }

        if ($scheme !== ListenScheme::Http) {
            throw new ProxyProtocolException(sprintf(
                'The "proxy_protocol" option of the server "%s" works only with http://, not with %s://.',
                $serverName,
                $scheme->value,
            ));
        }

        $sources = $config['trusted_sources'] ?? [];
        if (!\is_array($sources) || $sources === []) {
            throw new ProxyProtocolException(sprintf(
                'The "proxy_protocol" option of the server "%s" needs "trusted_sources": a list of the IP addresses or CIDR ranges of your load balancers.',
                $serverName,
            ));
        }

        return new self(array_values(array_map(
            static fn(mixed $source): string => self::isAddressOrRange($source) ? $source : throw new ProxyProtocolException(sprintf(
                'The "proxy_protocol.trusted_sources" option of the server "%s" has a wrong entry: %s. Use an IP address or a CIDR range.',
                $serverName,
                var_export($source, true),
            )),
            $sources,
        )), $serverName);
    }

    /**
     * @return list<string>
     */
    public static function startWarnings(mixed $config, mixed $connectionTimeout, string $serverName): array
    {
        if (!\is_array($config) || !($config['enabled'] ?? false)) {
            return [];
        }

        $warnings = [];
        if ($connectionTimeout === 0) {
            $warnings[] = sprintf('[WARN] The server "%s" uses "proxy_protocol" with "connection_timeout: 0": a connection that does not finish its header stays open without limit.', $serverName);
        }

        foreach (\is_array($config['trusted_sources'] ?? null) ? $config['trusted_sources'] : [] as $source) {
            if (self::isVeryWide($source)) {
                $warnings[] = sprintf('[WARN] The server "%s" has the very wide range "%s" in "proxy_protocol.trusted_sources": each client in this range can choose its own address.', $serverName, $source);
            }
        }

        return $warnings;
    }

    /**
     * @phpstan-assert-if-true string $source
     */
    private static function isVeryWide(mixed $source): bool
    {
        if (!self::isAddressOrRange($source) || !str_contains($source, '/')) {
            return false;
        }

        [$ip, $prefix] = explode('/', $source);
        if (!str_contains($ip, ':')) {
            return (int) $prefix < 8;
        }

        $canHoldIpv4 = str_starts_with((string) inet_pton($ip), str_repeat("\0", 10));

        return (int) $prefix < ($canHoldIpv4 ? 96 + 8 : 7);
    }

    public function accept(TcpConnection $connection): void
    {
        if (!$this->isTrusted($connection->getRemoteIp())) {
            $this->reject($connection, 'the peer is not in "trusted_sources"');

            return;
        }

        $connection->pauseRecv();
        $buffer = '';
        Worker::getEventLoop()->onReadable($connection->getSocket(), function () use ($connection, &$buffer): void {
            $this->read($connection, $buffer);
        });
    }

    public function isTrusted(string $peerIp): bool
    {
        $ip = explode('%', trim($peerIp, '[]'))[0];
        $packed = filter_var($ip, \FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        if (IpUtils::checkIp($ip, $this->trustedSources)) {
            return true;
        }

        return str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xFF\xFF")
            && IpUtils::checkIp((string) inet_ntop(substr($packed, 12)), $this->trustedSources);
    }

    /**
     * @phpstan-assert-if-true string $source
     */
    private static function isAddressOrRange(mixed $source): bool
    {
        if (!\is_string($source)) {
            return false;
        }

        $parts = explode('/', $source, 2);
        $ip = $parts[0];
        $prefix = $parts[1] ?? null;
        if (filter_var($ip, \FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return $prefix === null
            || (preg_match('/^(?:0|[1-9][0-9]{0,2})$/D', $prefix) === 1 && (int) $prefix <= (str_contains($ip, ':') ? 128 : 32));
    }

    private function read(TcpConnection $connection, string &$buffer): void
    {
        $socket = $connection->getSocket();

        try {
            while (!($header = ProxyHeader::parse($buffer)) instanceof ProxyHeader) {
                $chunk = @fread($socket, max(1, $header));
                if ($chunk === false || ($chunk === '' && feof($socket))) {
                    $connection->destroy();

                    return;
                }
                if ($chunk === '') {
                    return;
                }
                $buffer .= $chunk;
            }
        } catch (ProxyProtocolException $e) {
            $this->reject($connection, $e->getMessage());

            return;
        }

        $this->useClientAddress($connection, $header->address);
        Worker::getEventLoop()->offReadable($socket);
        $connection->resumeRecv();
    }

    private function useClientAddress(TcpConnection $connection, ?string $address): void
    {
        if ($connection->context instanceof \stdClass) {
            $connection->context->proxyPeerAddress = $connection->getRemoteAddress();
        }

        if ($address !== null) {
            $address = preg_replace('/^::ffff:(?=[0-9.]+:\d+$)/iD', '', $address) ?? $address;
            (function () use ($address): void {
                $this->remoteAddress = $address;
            })->call($connection);
        }
    }

    private function reject(TcpConnection $connection, string $reason): void
    {
        $now = time();
        if ($now - $this->loggedAt >= self::LOG_INTERVAL) {
            MasterWorker::log(sprintf(
                '[WARN] proxy_protocol of the server "%s": closed the connection from %s: %s%s',
                $this->serverName,
                $connection->getRemoteAddress(),
                $reason,
                $this->notLogged > 0 ? sprintf(' (%d more closed since the last line)', $this->notLogged) : '',
            ));
            $this->loggedAt = $now;
            $this->notLogged = 0;
        } else {
            ++$this->notLogged;
        }

        $connection->destroy();
    }
}

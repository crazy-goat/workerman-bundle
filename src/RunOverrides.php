<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Exception\InvalidListenAddressException;
use CrazyGoat\WorkermanBundle\Exception\InvalidRunOverrideException;
use CrazyGoat\WorkermanBundle\Exception\UnixSocketException;
use CrazyGoat\WorkermanBundle\Exception\UnsupportedListenSchemeException;
use CrazyGoat\WorkermanBundle\Worker\ListenScheme;
use CrazyGoat\WorkermanBundle\Worker\SslContext;
use CrazyGoat\WorkermanBundle\Worker\UnixSocketWorker;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

final readonly class RunOverrides
{
    public function __construct(
        public ?string $listen = null,
        public int|string|null $processes = null,
        public int|string|null $maxRequests = null,
        public ?string $server = null,
    ) {
    }

    /**
     * @param mixed[] $config
     * @return mixed[]
     * @throws InvalidRunOverrideException
     * @throws InvalidConfigurationException
     * @throws UnsupportedListenSchemeException
     * @throws UnixSocketException
     * @throws \InvalidArgumentException
     */
    public function applyTo(#[\SensitiveParameter] array $config): array
    {
        if ($this->listen !== null || $this->processes !== null) {
            $config = $this->applyToServer($config);
        } elseif ($this->server !== null) {
            throw new InvalidRunOverrideException('The "--server" option needs "--listen" or "--processes". "--max-requests" applies to all HTTP servers, so you cannot limit it to one server.');
        }

        return $this->maxRequests !== null ? $this->applyMaxRequests($config, $this->maxRequests) : $config;
    }

    /**
     * @param mixed[] $config
     * @return mixed[]
     */
    private function applyToServer(#[\SensitiveParameter] array $config): array
    {
        $servers = \is_array($config['servers'] ?? null) ? $config['servers'] : [];
        $index = $this->serverIndex($servers);
        $server = $servers[$index];
        \assert(\is_array($server));

        if ($this->listen !== null) {
            $this->assertListenAddress($this->listen);
            $server['listen'] = $this->listen;
        }

        if ($this->processes !== null) {
            $processed = $this->processWithConfigTree(['servers' => [$index => [
                'name' => $server['name'] ?? null,
                'processes' => $this->toInteger($this->processes),
            ]]]);
            $server['processes'] = $processed['servers'][$index]['processes'];
        }

        $this->assertServerCanListen($server, $config);
        $servers[$index] = $server;
        $config['servers'] = $servers;

        return $config;
    }

    private function assertListenAddress(string $listen): void
    {
        try {
            ListenScheme::fromListen($listen)->assertValidAddress(
                $listen,
                $this->server ?? '',
                allowZeroPort: false,
                allowTrailingSlash: false,
                allowIpv6Zone: false,
            );
        } catch (InvalidListenAddressException) {
            throw new InvalidRunOverrideException(sprintf('Invalid listen address "%s". Use a host and a port from 1 to 65535, for example http://127.0.0.1:8000. Write an IPv6 address in brackets, for example http://[::1]:9000.', $listen));
        }
    }

    /**
     * @param mixed[] $server
     * @param mixed[] $config
     */
    private function assertServerCanListen(#[\SensitiveParameter] array $server, #[\SensitiveParameter] array $config): void
    {
        $listen = \is_string($server['listen'] ?? null) ? $server['listen'] : '';
        $scheme = ListenScheme::fromListen($listen);

        if ($scheme->requiresSslContext()) {
            SslContext::fromServerConfig(
                $server,
                \is_string($config['user'] ?? null) ? $config['user'] : null,
                \is_string($config['group'] ?? null) ? $config['group'] : null,
            );
        } elseif ($scheme === ListenScheme::HttpUnix) {
            UnixSocketWorker::parseOptions(substr($listen, \strlen($scheme->value . '://')), $server);
        }
    }

    /**
     * @param mixed[] $servers
     */
    private function serverIndex(array $servers): int|string
    {
        if ($servers === []) {
            throw new InvalidRunOverrideException('"--listen" and "--processes" need a server, but no server is configured in "workerman.servers".');
        }

        $names = array_map(
            static fn(mixed $server): string => \is_array($server) && \is_scalar($server['name'] ?? null) ? (string) $server['name'] : '',
            $servers,
        );
        $matches = $this->server === null ? array_keys($names) : array_keys($names, $this->server, true);

        if (\count($matches) === 1) {
            return $matches[0];
        }

        $list = '"' . implode('", "', $names) . '"';

        throw new InvalidRunOverrideException(match (true) {
            $this->server === null => sprintf('%d servers are configured (%s). Add "--server=<name>" to choose the one for "--listen" and "--processes".', \count($names), $list),
            $matches === [] => sprintf('There is no server "%s". Configured servers: %s.', $this->server, $list),
            default => sprintf('More than one server has the name "%s". Give each server a unique name.', $this->server),
        });
    }

    /**
     * @param mixed[] $config
     * @return mixed[]
     */
    private function applyMaxRequests(array $config, int|string $requests): array
    {
        $processed = $this->processWithConfigTree(['reload_strategy' => ['max_requests' => [
            'active' => true,
            'requests' => $this->toInteger($requests),
        ]]]);

        $strategies = \is_array($config['reload_strategy'] ?? null) ? $config['reload_strategy'] : [];
        $strategies['max_requests'] = [
            ...(\is_array($strategies['max_requests'] ?? null) ? $strategies['max_requests'] : []),
            'active' => true,
            'requests' => $processed['reload_strategy']['max_requests']['requests'],
        ];
        $config['reload_strategy'] = $strategies;

        return $config;
    }

    private function toInteger(int|string $value): int|string
    {
        if (\is_int($value) || preg_match('/^-?(?:0|[1-9][0-9]*)$/D', $value) !== 1) {
            return $value;
        }

        $integer = filter_var($value, \FILTER_VALIDATE_INT);

        return $integer === false ? $value : $integer;
    }

    /**
     * @param mixed[] $fragment
     * @return mixed[]
     */
    private function processWithConfigTree(array $fragment): array
    {
        return (new Processor())->processConfiguration(new Configuration(new WorkermanBundle(), null, 'workerman'), [$fragment]);
    }
}

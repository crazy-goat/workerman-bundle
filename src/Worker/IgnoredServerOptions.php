<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

/**
 * @internal
 */
final readonly class IgnoredServerOptions
{
    /**
     * @param mixed[] $server
     */
    public static function warning(#[\SensitiveParameter] array $server): ?string
    {
        $listen = \is_string($server['listen'] ?? null) ? $server['listen'] : '';
        $scheme = ListenScheme::fromListen($listen);

        $ignored = [];
        if (!$scheme->requiresSslContext()) {
            $options = \array_filter(
                ['local_cert', 'local_pk', 'ssl_options'],
                static fn(string $option): bool => !\in_array($server[$option] ?? null, [null, '', []], true),
            );
            $ignored[] = self::describe($options, 'it does not listen with https://, so it uses no TLS');
        }
        if ($scheme !== ListenScheme::HttpUnix) {
            $options = \array_filter(
                ['socket_mode', 'socket_user', 'socket_group'],
                static fn(string $option): bool => ($server[$option] ?? null) !== null,
            );
            $ignored[] = self::describe($options, 'it does not listen with http+unix://');
        }
        if (isset($server['socket']['ipv6_v6only']) && self::listensWithoutIpv6($scheme, $listen)) {
            $ignored[] = self::describe(['socket.ipv6_v6only'], 'it does not listen on an IPv6 address');
        }

        $ignored = \array_filter($ignored);
        if ($ignored === []) {
            return null;
        }

        return \sprintf('[WARN] The server "%s" ignores %s.', $server['name'] ?? '', \implode('; and ', $ignored));
    }

    /**
     * @param string[] $options
     */
    private static function describe(array $options, string $reason): string
    {
        return $options === [] ? '' : \sprintf('"%s": %s', \implode('", "', $options), $reason);
    }

    private static function listensWithoutIpv6(ListenScheme $scheme, string $listen): bool
    {
        return $scheme === ListenScheme::HttpUnix
            || \filter_var(\parse_url($listen, \PHP_URL_HOST), \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) !== false;
    }
}

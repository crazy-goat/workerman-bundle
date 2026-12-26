<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

/**
 * @internal
 */
final class SocketContext
{
    public const MAX_BACKLOG = 2_147_483_647;

    public const MIN_SEND_BUFFER_SIZE = 1_048_576;

    /**
     * @param mixed[] $serverConfig
     * @return array<string, array<string, bool|int|string>>
     * @throws \InvalidArgumentException
     */
    public static function fromServerConfig(
        ListenScheme $scheme,
        #[\SensitiveParameter]
        array $serverConfig,
        ?string $user = null,
        ?string $group = null,
    ): array {
        $context = $scheme->requiresSslContext() ? SslContext::fromServerConfig($serverConfig, $user, $group) : [];
        $socket = self::socketOptions($serverConfig);

        return $socket === [] ? $context : [...$context, 'socket' => $socket];
    }

    /**
     * @param mixed[] $serverConfig
     * @return array<string, bool|int>
     * @throws \InvalidArgumentException
     */
    private static function socketOptions(#[\SensitiveParameter] array $serverConfig): array
    {
        $options = is_array($serverConfig['socket'] ?? null) ? $serverConfig['socket'] : [];
        $name = is_string($serverConfig['name'] ?? null) ? $serverConfig['name'] : '';
        $backlog = $options['backlog'] ?? null;
        $ipv6Only = $options['ipv6_v6only'] ?? null;

        if ($backlog !== null && (!is_int($backlog) || $backlog < 1 || $backlog > self::MAX_BACKLOG)) {
            throw new \InvalidArgumentException(sprintf(
                'The "socket.backlog" option of the server "%s" must be an integer from 1 to %d, got %s.',
                $name,
                self::MAX_BACKLOG,
                var_export($backlog, true),
            ));
        }

        if ($ipv6Only !== null && !is_bool($ipv6Only)) {
            throw new \InvalidArgumentException(sprintf(
                'The "socket.ipv6_v6only" option of the server "%s" must be true or false, got %s.',
                $name,
                var_export($ipv6Only, true),
            ));
        }

        return array_filter(
            ['backlog' => $backlog, 'ipv6_v6only' => $ipv6Only],
            static fn(mixed $value): bool => $value !== null,
        );
    }
}

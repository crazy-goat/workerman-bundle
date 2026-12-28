<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Exception\InvalidCacheDirectoryException;
use Symfony\Component\Config\ConfigCache;

/**
 * @internal
 */
final class RouteCacheCheck
{
    /**
     * @param mixed[] $config
     * @throws InvalidCacheDirectoryException
     */
    public static function assertUsable(#[\SensitiveParameter] array $config, bool $debug): void
    {
        $directory = $config['route_cache_dir'] ?? null;
        if (!\is_string($directory) || str_contains($directory, '://') || ($config['servers'] ?? []) === [] || posix_geteuid() !== 0) {
            return;
        }

        class_exists(ConfigCache::class);
        clearstatcache(true);
        $existing = $directory;
        while (!is_dir($existing) && $existing !== \dirname($existing)) {
            $existing = \dirname($existing);
        }

        $usable = static fn(): bool => posix_access($existing, \POSIX_W_OK | \POSIX_X_OK)
            || (new ConfigCache($directory . '/url_matching_routes.php', $debug))->isFresh();
        if (WorkerAccount::satisfies($config['user'] ?? null, $config['group'] ?? null, $usable)) {
            return;
        }

        throw new InvalidCacheDirectoryException(sprintf(
            'The server did not start: the workers cannot write the cache directory "%s", and the route cache there is missing or out of date. Each request would get status 500. Warm up the full cache before the start, for example "APP_ENV=prod php bin/console cache:warmup". See docs/deployment.md.',
            $directory,
        ));
    }
}

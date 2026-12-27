<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Exception\InvalidCacheDirectoryException;

/**
 * @internal
 */
final class RouteCacheCheck
{
    /**
     * @param mixed[] $config
     * @throws InvalidCacheDirectoryException
     */
    public static function assertUsable(#[\SensitiveParameter] array $config): void
    {
        $directory = $config['route_cache_dir'] ?? null;
        if (!\is_string($directory) || ($config['servers'] ?? []) === [] || posix_geteuid() !== 0) {
            return;
        }

        clearstatcache(true);
        if (!is_dir($directory) || is_file($directory . '/url_matching_routes.php') || WorkerAccount::canWrite($config['user'] ?? null, $config['group'] ?? null, $directory)) {
            return;
        }

        throw new InvalidCacheDirectoryException(sprintf(
            'The server did not start: the cache directory "%s" has no route cache, and the workers cannot write it. Each request would get status 500. Warm up the full cache before the start, for example "APP_ENV=prod php bin/console cache:warmup". See docs/deployment.md.',
            $directory,
        ));
    }
}

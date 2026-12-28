<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Util\DirectoryTrust;
use CrazyGoat\WorkermanBundle\Worker\RootFile;

/**
 * @internal
 */
final class RootCacheGuard
{
    /** @var array<string, true> */
    private static array $warned = [];

    /**
     * @param \Closure(string): void $warn
     */
    public static function refusal(bool $debug, \Closure $warn, string ...$directories): ?string
    {
        if (!\function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return null;
        }

        foreach (array_unique($directories) as $directory) {
            if ($directory === '' || str_contains($directory, '://') || self::onlyRootCanChange($directory)) {
                continue;
            }

            $message = \sprintf(
                'The cache directory "%s" is not safe for a start as root: another user can change it, a PHP file in it or a directory above it, and root runs the PHP files in it.',
                $directory,
            );
            if (!$debug && !ConfigCacheGuardConfig::resolve()) {
                return $message . \sprintf(
                    ' Make root the owner of these directories and of all files in the cache (chown -R), and remove the write permission of other users, or start the server as another user. See docs/security.md, "Root Start and the Cache". If you trust the directory, set %s=1.',
                    ConfigCacheGuardConfig::ENV_VAR,
                );
            }

            if (!isset(self::$warned[$directory])) {
                self::$warned[$directory] = true;
                $warn('[WARN] ' . $message);
            }
        }

        return null;
    }

    private static function onlyRootCanChange(string $directory): bool
    {
        $directory = str_starts_with($directory, '/') ? $directory : getcwd() . '/' . $directory;
        $walk = DirectoryTrust::walk($directory);
        $stat = @stat($walk['path']);
        if ($stat !== false && $walk['changeable'] === null && !DirectoryTrust::onlyRootWrites($stat)) {
            $missing = RootFile::missingDirectories($directory);
            if ($missing !== []) {
                @mkdir($missing[0], 0755);
            }
            $walk = DirectoryTrust::walk($directory);
            $stat = @stat($walk['path']);
        }

        return $walk['changeable'] === null
            && $walk['foreignLink'] === null
            && $stat !== false
            && DirectoryTrust::onlyRootWrites($stat)
            && self::onlyRootOwnsCode($directory);
    }

    private static function onlyRootOwnsCode(string $directory): bool
    {
        foreach (['/*.php', '/Container*', '/Container*/*.php'] as $pattern) {
            foreach (glob(addcslashes($directory, '*?[\\') . $pattern) ?: [] as $path) {
                $link = @lstat($path);
                $stat = @stat($path);
                if ($link === false || $stat === false || $link['uid'] !== 0 || !DirectoryTrust::onlyRootWrites($stat)) {
                    return false;
                }
            }
        }

        return true;
    }
}

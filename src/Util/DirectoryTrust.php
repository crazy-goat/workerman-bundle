<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Util;

/**
 * @internal
 */
final class DirectoryTrust
{
    private const MAX_LINKS = 40;

    /**
     * @param array<int|string, int> $stat
     */
    public static function onlyRootWrites(array $stat, bool $trustRootGroup = true): bool
    {
        return $stat['uid'] === 0
            && ($stat['mode'] & 0002) === 0
            && (($stat['mode'] & 0020) === 0 || ($trustRootGroup && $stat['gid'] === 0));
    }

    /**
     * @return array{path: string, changeable: ?string, foreignLink: ?string}
     */
    public static function walk(string $path, bool $trustRootGroup = true): array
    {
        clearstatcache(true);
        $pending = explode('/', $path);
        $current = '/';
        $changeable = $foreignLink = null;
        $links = 0;
        while ($pending !== []) {
            $part = array_shift($pending);
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                $current = \dirname($current);

                continue;
            }

            $next = rtrim($current, '/') . '/' . $part;
            $stat = @lstat($next);
            if ($stat === false) {
                break;
            }

            if (is_link($next)) {
                if ($stat['uid'] !== 0) {
                    $foreignLink ??= $next;
                    $changeable ??= $next;
                }
                $target = (string) readlink($next);
                if (++$links > self::MAX_LINKS) {
                    break;
                }
                $current = self::linkBase($target, $current);
                array_unshift($pending, ...explode('/', $target));

                continue;
            }

            $current = $next;
            $sticky = $stat['uid'] === 0 && ($stat['mode'] & 01000) !== 0;
            if (!$sticky && !self::onlyRootWrites($stat, $trustRootGroup)) {
                $changeable ??= $current;
            }
        }

        return ['path' => $current, 'changeable' => $changeable, 'foreignLink' => $foreignLink];
    }

    private static function linkBase(string $target, string $current): string
    {
        return str_starts_with($target, '/') ? '/' : $current;
    }
}

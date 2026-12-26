<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Util\DirectoryTrust;

/**
 * @internal
 */
final class RootStateDirectory
{
    private const NAME = 'restart';

    public static function prepare(string $runtimeDir, ?string $user, ?string $group): ?string
    {
        $previous = (string) getcwd();
        if (!@chdir($runtimeDir)) {
            return sprintf('cannot enter the directory "%s"', $runtimeDir);
        }

        try {
            clearstatcache(true);
            $held = stat('.');

            return $held !== false && DirectoryTrust::onlyRootWrites($held)
                ? self::prepareInRootDirectory($runtimeDir, (string) $user, (string) $group)
                : self::prepareAsWorkerUser($runtimeDir, (string) $user, (string) $group);
        } finally {
            @chdir($previous);
            clearstatcache(true);
        }
    }

    /**
     * @param \Closure(): mixed $action
     */
    public static function run(string $runtimeDir, bool $writer, \Closure $action): mixed
    {
        $previous = (string) getcwd();
        if (!@chdir($runtimeDir)) {
            return null;
        }

        try {
            clearstatcache(true);
            $parent = stat('.');
            if ($writer && $parent !== false && DirectoryTrust::onlyRootWrites($parent)) {
                @mkdir(self::NAME, 0700);
            }

            clearstatcache(true);
            if (is_link(self::NAME) || !@chdir(self::NAME)) {
                return null;
            }

            return self::rootMayUse($runtimeDir, $writer) ? $action() : null;
        } finally {
            @chdir($previous);
            clearstatcache(true);
        }
    }

    private static function rootMayUse(string $runtimeDir, bool $writer): bool
    {
        clearstatcache(true);
        $parent = stat('..');
        $self = stat('.');
        if ($parent === false || $self === false) {
            return false;
        }

        if (!DirectoryTrust::onlyRootWrites($parent)) {
            return !$writer && $self['uid'] !== 0;
        }

        return self::isAt($runtimeDir . '/' . self::NAME)
            && (!$writer || DirectoryTrust::onlyRootWrites($self));
    }

    private static function isAt(string $path): bool
    {
        $walk = DirectoryTrust::walk(str_starts_with($path, '/') ? $path : getcwd() . '/' . $path);

        return $walk['foreignLink'] === null && $walk['path'] === getcwd();
    }

    private static function prepareInRootDirectory(string $runtimeDir, string $user, string $group): ?string
    {
        $walk = DirectoryTrust::walk($runtimeDir);
        if ($walk['foreignLink'] !== null || $walk['path'] !== getcwd()) {
            return sprintf('the path "%s" goes through a symlink that root does not own', $runtimeDir);
        }

        clearstatcache(true);
        if (!file_exists(self::NAME)) {
            @mkdir(self::NAME, 0700);
        }
        clearstatcache(true);
        if (is_link(self::NAME) || !is_dir(self::NAME)) {
            return sprintf('"%s/%s" is not a directory. Remove it', $runtimeDir, self::NAME);
        }

        if ($user !== '') {
            @lchown(self::NAME, $user);
        }
        if ($group !== '') {
            @lchgrp(self::NAME, $group);
        }
        if ($user !== '' || $group !== '') {
            @chmod('.', 0711);
        }

        return null;
    }

    private static function prepareAsWorkerUser(string $runtimeDir, string $user, string $group): ?string
    {
        $account = $user === '' ? false : posix_getpwnam($user);
        if ($account === false || $account['uid'] === 0) {
            return sprintf('the workers run as root, and another user can change the directory "%s"', $runtimeDir);
        }

        clearstatcache(true);
        if (!file_exists(self::NAME) && !is_link(self::NAME)) {
            $groupInfo = $group === '' ? false : posix_getgrnam($group);
            self::createAs($account['uid'], $groupInfo === false ? $account['gid'] : $groupInfo['gid']);
        }

        clearstatcache(true);
        $stat = @lstat(self::NAME);
        if ($stat === false || is_link(self::NAME) || !is_dir(self::NAME) || $stat['uid'] !== $account['uid']) {
            return sprintf('"%s/%s" must be a directory of the user "%s". Remove it', $runtimeDir, self::NAME, $user);
        }

        return null;
    }

    private static function createAs(int $uid, int $gid): void
    {
        $previousGid = posix_getegid();
        try {
            if (posix_setegid($gid) && posix_seteuid($uid)) {
                @mkdir(self::NAME, 0700);
            }
        } finally {
            posix_seteuid(0);
            posix_setegid($previousGid);
        }
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Util\DirectoryTrust;

/**
 * @internal
 */
final class RootStateDirectory
{
    public const SCHEDULER = 'workerman.scheduler';

    private const RESTART = 'restart';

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

    public static function prepareForScheduler(string $runtimeDir, string $user, string $group): ?string
    {
        $account = $user === '' ? false : posix_getpwnam($user);
        $previous = (string) getcwd();
        if ($account === false || $account['uid'] === 0 || !@chdir($runtimeDir)) {
            return null;
        }

        try {
            clearstatcache(true);
            $held = stat('.');
            if ($held === false || !DirectoryTrust::onlyRootWrites($held) || self::accountCanWrite($account, $group, (string) getcwd())) {
                return null;
            }

            return self::prepareInRootDirectory($runtimeDir, $user, $group, self::SCHEDULER);
        } finally {
            @chdir($previous);
            clearstatcache(true);
        }
    }

    /**
     * @param \Closure(): mixed $action
     */
    public static function runForScheduler(string $runtimeDir, \Closure $action): void
    {
        clearstatcache(true);
        $parent = @stat($runtimeDir);
        if ($parent !== false && DirectoryTrust::onlyRootWrites($parent)) {
            self::run($runtimeDir, false, $action, self::SCHEDULER);
        }
    }

    /**
     * @param \Closure(): mixed $action
     */
    public static function run(string $runtimeDir, bool $writer, \Closure $action, string $name = self::RESTART): mixed
    {
        $previous = (string) getcwd();
        if (!@chdir($runtimeDir)) {
            return null;
        }

        try {
            clearstatcache(true);
            $parent = stat('.');
            if ($writer && $parent !== false && DirectoryTrust::onlyRootWrites($parent)) {
                @mkdir($name, 0700);
            }

            clearstatcache(true);
            if (is_link($name) || !@chdir($name)) {
                return null;
            }

            return self::rootMayUse($runtimeDir, $writer, $name) ? $action() : null;
        } finally {
            @chdir($previous);
            clearstatcache(true);
        }
    }

    private static function rootMayUse(string $runtimeDir, bool $writer, string $name): bool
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

        return self::isAt($runtimeDir . '/' . $name)
            && (!$writer || DirectoryTrust::onlyRootWrites($self));
    }

    private static function isAt(string $path): bool
    {
        $walk = DirectoryTrust::walk(str_starts_with($path, '/') ? $path : getcwd() . '/' . $path);

        return $walk['foreignLink'] === null && $walk['path'] === getcwd();
    }

    private static function prepareInRootDirectory(string $runtimeDir, string $user, string $group, string $name = self::RESTART): ?string
    {
        $walk = DirectoryTrust::walk($runtimeDir);
        if ($walk['foreignLink'] !== null || $walk['path'] !== getcwd()) {
            return sprintf('the path "%s" goes through a symlink that root does not own', $runtimeDir);
        }

        clearstatcache(true);
        if (!file_exists($name)) {
            @mkdir($name, 0700);
        }
        clearstatcache(true);
        if (is_link($name) || !is_dir($name)) {
            return sprintf('"%s/%s" is not a directory. Remove it', $runtimeDir, $name);
        }

        if ($user !== '') {
            @lchown($name, $user);
        }
        if ($group !== '') {
            @lchgrp($name, $group);
        }
        if ($user !== '' || $group !== '') {
            self::addSearchPermission('.');
        }

        return self::refusalForWorkers($runtimeDir, $user, $group, $name);
    }

    public static function addSearchPermission(string $directory): void
    {
        clearstatcache(true);
        $permissions = @fileperms($directory);
        if ($permissions !== false) {
            @chmod($directory, $permissions & 07777 | 0011);
        }
    }

    private static function refusalForWorkers(string $runtimeDir, string $user, string $group, string $name = self::RESTART): ?string
    {
        $account = $user === '' ? false : posix_getpwnam($user);
        clearstatcache(true);
        if ($account === false || $account['uid'] === 0) {
            $stat = stat($name);

            return $stat !== false && DirectoryTrust::onlyRootWrites($stat) ? null : sprintf(
                'the workers run as root, and another user owns or can change "%s/%s". Remove it',
                $runtimeDir,
                $name,
            );
        }

        return self::accountCanWrite($account, $group, getcwd() . '/' . $name)
            ? null
            : sprintf('the user "%s" cannot write to "%s/%s"', $user, $runtimeDir, $name);
    }

    /**
     * @param array{uid: int, gid: int} $account
     */
    private static function accountCanWrite(array $account, string $group, string $directory): bool
    {
        $probe = $directory . '/.probe-' . (int) getmypid();
        $written = false;
        self::asAccount($account['uid'], self::groupId($group, $account['gid']), static function () use ($probe, &$written): void {
            $written = @file_put_contents($probe, '') !== false && @unlink($probe);
        });

        return $written;
    }

    private static function prepareAsWorkerUser(string $runtimeDir, string $user, string $group): ?string
    {
        $account = $user === '' ? false : posix_getpwnam($user);
        if ($account === false || $account['uid'] === 0) {
            return sprintf('the workers run as root, and another user can change the directory "%s"', $runtimeDir);
        }

        clearstatcache(true);
        if (!file_exists(self::RESTART) && !is_link(self::RESTART)) {
            self::asAccount($account['uid'], self::groupId($group, $account['gid']), static function (): void {
                @mkdir(self::RESTART, 0700);
            });
        }

        clearstatcache(true);
        $stat = @lstat(self::RESTART);
        if ($stat === false || is_link(self::RESTART) || !is_dir(self::RESTART) || $stat['uid'] !== $account['uid']) {
            return sprintf('"%s/%s" must be a directory of the user "%s". Remove it', $runtimeDir, self::RESTART, $user);
        }

        return self::refusalForWorkers($runtimeDir, $user, $group);
    }

    private static function groupId(string $group, int $default): int
    {
        $info = $group === '' ? false : posix_getgrnam($group);

        return $info === false ? $default : $info['gid'];
    }

    /**
     * @param \Closure(): void $action
     */
    private static function asAccount(int $uid, int $gid, \Closure $action): void
    {
        $previousGid = posix_getegid();
        set_error_handler(null);
        try {
            if (posix_setegid($gid) && posix_seteuid($uid)) {
                $action();
            }
        } finally {
            posix_seteuid(0);
            posix_setegid($previousGid);
            restore_error_handler();
        }
    }
}

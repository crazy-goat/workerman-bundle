<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Exception\UnusableRuntimePathException;
use CrazyGoat\WorkermanBundle\Util\DirectoryTrust;
use CrazyGoat\WorkermanBundle\Util\LogFilePath;

/**
 * @internal
 * @phpstan-type Account array{uid: int, gid: int, name: string}
 */
final class RootFile
{
    /** @var Account|null */
    private static ?array $worker = null;

    /** @var array<string, true> */
    private static array $refused = [];

    public static function configure(?string $user, ?string $group): void
    {
        self::$worker = null;
        if (!\function_exists('posix_getpwnam') || $user === null || $user === '') {
            return;
        }

        $account = posix_getpwnam($user);
        if ($account === false || $account['uid'] === 0) {
            return;
        }

        $info = $group === null || $group === '' ? false : posix_getgrnam($group);
        self::$worker = ['uid' => $account['uid'], 'gid' => $info === false ? $account['gid'] : $info['gid'], 'name' => $account['name']];
    }

    /**
     * @return Account|null
     */
    public static function workerAccount(): ?array
    {
        return self::$worker;
    }

    /**
     * @template T
     * @param \Closure(string): T $action
     * @return T|null
     */
    public static function access(string $path, \Closure $action): mixed
    {
        if ($path === '') {
            return $action($path);
        }

        $guarded = static function (string $path) use ($action): mixed {
            $mask = umask();
            umask($mask === 0 ? 0022 : $mask | 0002);
            try {
                return $action($path);
            } finally {
                umask($mask);
                self::closeToOthers($path);
            }
        };
        if (!\function_exists('posix_getuid') || posix_getuid() !== 0 || LogFilePath::isStreamPath($path)) {
            return $guarded($path);
        }

        $previous = getcwd();
        $directory = \dirname($path);
        if (!str_starts_with($directory, '/')) {
            $directory = $previous . '/' . $directory;
        }

        $euid = posix_geteuid();
        $egid = posix_getegid();
        $groups = null;
        if ($euid !== 0) {
            $groups = posix_getgroups() ?: [];
            posix_seteuid(0);
        }

        try {
            return @chdir($directory) ? self::accessHeld($path, $directory, $guarded) : null;
        } finally {
            if ($previous !== false) {
                @chdir($previous);
            }
            if ($groups !== null) {
                self::become($euid, $egid, self::accountName($euid));
            }
            clearstatcache(true);
        }
    }

    public static function createDirectory(string $directory): bool
    {
        foreach (self::missingDirectories($directory) as $path) {
            $make = static fn(string $path): bool => @mkdir($path, 0700);
            $parent = \dirname($path);
            $walk = DirectoryTrust::walk(str_starts_with($parent, '/') ? $parent : getcwd() . '/' . $parent);
            $walk['changeable'] === null && $walk['foreignLink'] === null ? $make($path) : self::access($path, $make);
        }
        clearstatcache(true);

        return is_dir($directory);
    }

    /**
     * @return list<string>
     */
    public static function missingDirectories(string $directory): array
    {
        clearstatcache(true);
        $missing = [];
        for ($path = $directory; !file_exists($path) && !is_link($path) && $path !== \dirname($path); $path = \dirname($path)) {
            array_unshift($missing, $path);
        }

        return $missing;
    }

    /**
     * @throws UnusableRuntimePathException
     */
    public static function assertUsable(string ...$paths): void
    {
        if (!\function_exists('posix_getuid') || posix_getuid() !== 0) {
            return;
        }

        foreach ($paths as $path) {
            if (!LogFilePath::isStreamPath($path) && self::access($path, self::opens(...)) !== true) {
                throw new UnusableRuntimePathException(\sprintf(
                    'The server did not start: it cannot use the runtime file "%s". Either a symlink on the path belongs to another user, or the account that writes there has no write access. See docs/security.md, "Root Start and Runtime Files".',
                    $path,
                ));
            }
        }
    }

    public static function shareWithWorkers(string $path): void
    {
        if (self::$worker === null || !\function_exists('posix_getuid') || posix_getuid() !== 0) {
            return;
        }

        clearstatcache(true);
        $entry = @lstat($path);
        if ($entry !== false && ($entry['mode'] & 0170000) === 0100000 && $entry['nlink'] === 1 && @lchgrp($path, self::$worker['gid'])) {
            @chmod($path, 0664);
        }
    }

    private static function opens(string $path): bool
    {
        clearstatcache(true);
        $exists = file_exists($path);
        if ($exists && !is_file($path)) {
            return true;
        }

        $probe = $exists ? $path : $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $handle = @fopen($probe, 'a');
        if ($handle === false) {
            return false;
        }

        fclose($handle);
        if (!$exists) {
            @unlink($probe);
        }

        return true;
    }

    private static function closeToOthers(string $path): void
    {
        clearstatcache(true);
        if (is_file($path) && ((int) fileperms($path) & 0002) !== 0) {
            @chmod($path, (int) fileperms($path) & 07775);
        }
    }

    /**
     * @template T
     * @param \Closure(string): T $action
     * @return T|null
     */
    private static function accessHeld(string $path, string $directory, \Closure $action): mixed
    {
        clearstatcache(true);
        $held = stat('.');
        if ($held === false) {
            return null;
        }

        $walk = DirectoryTrust::walk($directory);
        $rootOnly = DirectoryTrust::onlyRootWrites($held);
        if ($rootOnly && $walk['changeable'] === null && $walk['foreignLink'] === null) {
            return $action($path);
        }

        $name = './' . basename($path);
        if (!$rootOnly) {
            return self::accessAsAccount(self::accountFor($held, $walk['foreignLink']), $path, $name, $action);
        }

        $real = (string) getcwd();
        if ($walk['path'] !== $real || ($walk['foreignLink'] !== null && DirectoryTrust::walk($real)['changeable'] === null)) {
            return self::refuse($path);
        }

        $worker = self::$worker;
        if ($worker === null || !self::accountCanMove($worker, $real)) {
            return $action($name);
        }

        return lchown('.', $worker['uid']) && lchgrp('.', $worker['gid'])
            ? self::accessAsAccount($worker, $path, $name, $action)
            : self::refuse($path);
    }

    /**
     * @template T
     * @param Account|null $account
     * @param \Closure(string): T $action
     * @return T|null
     */
    private static function accessAsAccount(?array $account, string $path, string $name, \Closure $action): mixed
    {
        if ($account === null) {
            return self::refuse($path);
        }

        $egid = posix_getegid();
        set_error_handler(null);
        try {
            if (!self::become($account['uid'], $account['gid'], $account['name'])) {
                return self::refuse($path);
            }

            self::replaceUnusable($name);

            return $action($name);
        } finally {
            posix_seteuid(0);
            self::become(0, $egid, self::accountName(0));
            restore_error_handler();
        }
    }

    private static function become(int $uid, int $gid, string $name): bool
    {
        return posix_initgroups($name, self::$worker['gid'] ?? $gid) && posix_setegid($gid) && posix_seteuid($uid);
    }

    private static function accountName(int $uid): string
    {
        $account = posix_getpwuid($uid);

        return $account === false ? 'nobody' : $account['name'];
    }

    /**
     * @param array<int|string, int> $directory
     * @return Account|null
     */
    private static function accountFor(array $directory, ?string $foreignLink): ?array
    {
        $account = self::$worker !== null && self::canWrite(self::$worker, $directory) ? self::$worker : null;
        $account ??= self::accountOfUser($directory['uid']) ?? self::nobody($directory);

        if ($foreignLink === null) {
            return $account;
        }

        $link = @lstat($foreignLink);
        if ($link === false) {
            return null;
        }

        return $account !== null && \in_array($account['uid'], [$link['uid'], self::$worker['uid'] ?? null], true)
            ? $account
            : self::accountOfUser($link['uid']);
    }

    /**
     * @return Account|null
     */
    private static function accountOfUser(int $uid): ?array
    {
        if ($uid === 0) {
            return null;
        }

        $account = posix_getpwuid($uid);

        return $account === false
            ? ['uid' => $uid, 'gid' => self::nobody([])['gid'] ?? $uid, 'name' => 'nobody']
            : ['uid' => $uid, 'gid' => $account['gid'], 'name' => $account['name']];
    }

    /**
     * @param array<int|string, int> $directory
     * @return Account|null
     */
    private static function nobody(array $directory): ?array
    {
        $account = posix_getpwnam('nobody');
        if ($account === false) {
            return null;
        }

        $groupWritable = (($directory['mode'] ?? 0) & 0020) !== 0 && ($directory['gid'] ?? 0) !== 0;

        return ['uid' => $account['uid'], 'gid' => $groupWritable ? $directory['gid'] : $account['gid'], 'name' => 'nobody'];
    }

    /**
     * @param Account $account
     * @param array<int|string, int> $directory
     */
    private static function canWrite(array $account, array $directory): bool
    {
        if ($directory['uid'] === $account['uid'] || ($directory['mode'] & 0002) !== 0) {
            return true;
        }

        if (($directory['mode'] & 0020) === 0) {
            return false;
        }

        $group = posix_getgrgid($directory['gid']);

        return $directory['gid'] === $account['gid']
            || ($group !== false && \in_array($account['name'], $group['members'], true));
    }

    /**
     * @param Account $account
     */
    private static function accountCanMove(array $account, string $directory): bool
    {
        while ($directory !== '/') {
            $directory = \dirname($directory);
            $stat = @stat($directory);
            $sticky = $stat !== false && $stat['uid'] === 0 && ($stat['mode'] & 01000) !== 0;
            if ($stat !== false && !$sticky && self::canWrite($account, $stat)) {
                return true;
            }
        }

        return false;
    }

    private static function replaceUnusable(string $name): void
    {
        clearstatcache(true);
        $entry = @lstat($name);
        if ($entry === false) {
            return;
        }

        $target = @stat($name);
        if ($target !== false && !\in_array($target['mode'] & 0170000, [0100000, 0040000, 0020000], true)) {
            @unlink($name);

            return;
        }

        $type = $entry['mode'] & 0170000;
        if ($type !== 0100000 && $type !== 0120000) {
            return;
        }

        if ($type === 0100000 && ($entry['mode'] & 0002) !== 0 && !@chmod($name, $entry['mode'] & 0775)) {
            self::replaceWithCopy($name, $entry['mode'] & 0775);

            return;
        }

        $handle = @fopen($name, 'a');
        if ($handle !== false) {
            fclose($handle);

            return;
        }

        if ($type === 0100000) {
            self::replaceWithCopy($name, $entry['mode'] & 0777);
        } elseif ($entry['uid'] !== 0 && @unlink($name)) {
            error_log(\sprintf('[WARN] Removed the symlink "%s/%s": the account that writes there cannot write to its target.', getcwd(), basename($name)));
        }
    }

    private static function replaceWithCopy(string $name, int $mode): void
    {
        $temporary = $name . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $copy = @fopen($temporary, 'x');
        if ($copy === false) {
            return;
        }

        $original = @fopen($name, 'r');
        if ($original !== false) {
            stream_copy_to_stream($original, $copy);
            fclose($original);
        }
        fclose($copy);
        @chmod($temporary, $mode);

        if (!@rename($temporary, $name)) {
            @unlink($temporary);
        }
    }

    private static function refuse(string $path): null
    {
        if (!isset(self::$refused[$path])) {
            self::$refused[$path] = true;
            error_log(\sprintf(
                '[WARN] Not using "%s": its path goes through a symlink that another user owns. Use a real directory, or run "chown -h root:root" on the symlink.',
                $path,
            ));
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Util\ProcessTerminator;
use Workerman\Worker;

/**
 * @internal
 */
final class WorkerAccount
{
    /**
     * @throws \InvalidArgumentException
     */
    public static function assertUsable(mixed $user, mixed $group): void
    {
        $user = self::name($user);
        $group = self::name($group);
        if (($user === '' && $group === '') || posix_geteuid() !== 0) {
            return;
        }

        $ids = self::resolve($user, $group);
        if ($ids === null) {
            throw new \InvalidArgumentException(sprintf(
                'The workers cannot run as %s: the system has no such %s. Set an existing name in "user" and "group"; a numeric ID does not work.',
                self::describe($user, $group),
                $user !== '' && posix_getpwnam($user) === false ? 'user' : 'group',
            ));
        }

        if (!self::canSwitch($ids)) {
            throw new \InvalidArgumentException(sprintf(
                'The workers cannot switch to %s. Give the process the capabilities CAP_SETUID and CAP_SETGID, or remove %s from the configuration.',
                self::describe($user, $group),
                implode(' and ', array_filter([$user === '' ? '' : '"user"', $group === '' ? '' : '"group"'])),
            ));
        }
    }

    public static function canWrite(mixed $user, mixed $group, string $directory): bool
    {
        $ids = self::resolve(self::name($user), self::name($group));

        return $ids === null || $ids['uid'] === 0
            || self::probe($ids, static fn(): bool => posix_access($directory, \POSIX_W_OK | \POSIX_X_OK));
    }

    public static function assertApplied(Worker $worker): void
    {
        if (self::isApplied($worker->user, $worker->group)) {
            return;
        }

        MasterWorker::log(sprintf(
            '[ERROR] %s runs with uid %d and gid %d and not as %s. The server stops.',
            $worker->name,
            posix_geteuid(),
            posix_getegid(),
            self::describe($worker->user, $worker->group),
        ));
        $master = posix_getppid();
        if ($master === MasterWorker::masterPid()) {
            posix_kill($master, \SIGINT);
        }

        ProcessTerminator::terminate(1, hardExit: true);
    }

    public static function isApplied(string $user, string $group): bool
    {
        if (posix_getuid() !== 0 && posix_geteuid() !== 0) {
            return true;
        }

        $ids = self::resolve($user, $group);

        return $ids !== null
            && posix_getuid() === $ids['uid'] && posix_geteuid() === $ids['uid']
            && posix_getgid() === $ids['gid'] && posix_getegid() === $ids['gid'];
    }

    public static function switchTo(string $user, string $group): bool
    {
        $ids = self::resolve($user, $group);

        return $ids !== null && self::apply($ids);
    }

    /**
     * @param array{name: string, uid: int, gid: int} $ids
     */
    private static function apply(array $ids): bool
    {
        return posix_setgid($ids['gid'])
            && posix_initgroups($ids['name'], $ids['gid'])
            && posix_setuid($ids['uid']);
    }

    private static function name(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function describe(string $user, string $group): string
    {
        return implode(' and ', array_filter([
            $user === '' ? '' : sprintf('user "%s"', $user),
            $group === '' ? '' : sprintf('group "%s"', $group),
        ]));
    }

    /**
     * @return array{name: string, uid: int, gid: int}|null
     */
    private static function resolve(string $user, string $group): ?array
    {
        $account = $user === '' ? posix_getpwuid(posix_getuid()) : posix_getpwnam($user);
        $groupInfo = $group === '' ? null : posix_getgrnam($group);
        if ($account === false || $groupInfo === false) {
            return null;
        }

        return ['name' => $account['name'], 'uid' => $account['uid'], 'gid' => $groupInfo['gid'] ?? $account['gid']];
    }

    /**
     * @param array{name: string, uid: int, gid: int} $ids
     */
    private static function canSwitch(array $ids): bool
    {
        if ($ids['uid'] === posix_getuid() && $ids['gid'] === posix_getgid()) {
            return true;
        }

        return self::probe($ids, static fn(): bool => true);
    }

    /**
     * @param array{name: string, uid: int, gid: int} $ids
     * @param \Closure(): bool $action
     * @throws \InvalidArgumentException
     */
    private static function probe(array $ids, \Closure $action): bool
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \InvalidArgumentException('Cannot check that the workers can switch to the configured account: the process cannot fork.');
        }
        if ($pid === 0) {
            $succeeded = self::apply($ids) && $action();
            pcntl_signal(\SIGTERM, \SIG_DFL);
            posix_kill(posix_getpid(), $succeeded ? \SIGKILL : \SIGTERM);
            exit(1);
        }

        $status = 0;

        return pcntl_waitpid($pid, $status) !== $pid
            || !pcntl_wifsignaled($status)
            || pcntl_wtermsig($status) !== \SIGTERM;
    }
}

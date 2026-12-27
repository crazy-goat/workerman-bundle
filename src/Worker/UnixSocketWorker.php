<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

use CrazyGoat\WorkermanBundle\Exception\UnixSocketException;
use CrazyGoat\WorkermanBundle\Util\DirectoryTrust;
use CrazyGoat\WorkermanBundle\Util\Wait;

final class UnixSocketWorker extends MasterWorker
{
    private const DEFAULT_MODE = '0660';

    private const LOCK_SECONDS = 5;

    private ?string $boundFile = null;

    private int $lockSeconds = self::LOCK_SECONDS;

    private readonly int $mode;

    private readonly string|int|null $owner;

    private readonly string|int|null $ownerGroup;

    /**
     * @param array{name: string, reuse_port?: bool, socket_mode?: mixed, socket_user?: mixed, socket_group?: mixed} $serverConfig
     * @param mixed[] $socketContext
     * @throws UnixSocketException
     */
    public function __construct(private readonly string $path, array $serverConfig, array $socketContext = [])
    {
        [$this->mode, $this->owner, $this->ownerGroup] = self::parseOptions($path, $serverConfig);

        parent::__construct('unix://' . $path, $socketContext);
    }

    /**
     * @internal
     * @param mixed[] $serverConfig
     * @return array{int, string|int|null, string|int|null}
     * @throws UnixSocketException
     */
    public static function parseOptions(string $path, array $serverConfig): array
    {
        self::assertValidPath($path);
        if ($serverConfig['reuse_port'] ?? false) {
            $name = $serverConfig['name'] ?? '';
            throw new UnixSocketException(sprintf(
                'The "reuse_port" option of the server "%s" does not work with a Unix socket. Remove it.',
                \is_string($name) ? $name : '',
            ));
        }

        return [
            self::parseMode($serverConfig['socket_mode'] ?? self::DEFAULT_MODE),
            self::parseAccount('socket_user', $serverConfig['socket_user'] ?? null, posix_getpwnam(...)),
            self::parseAccount('socket_group', $serverConfig['socket_group'] ?? null, posix_getgrnam(...)),
        ];
    }

    /**
     * @internal
     * @throws UnixSocketException
     */
    public static function assertSocketLocation(string $path): void
    {
        clearstatcache(true);
        if (!is_dir(\dirname($path))) {
            throw new UnixSocketException(sprintf('The directory of the Unix socket "%s" does not exist.', $path));
        }

        if ((file_exists($path) || is_link($path)) && filetype($path) !== 'socket') {
            throw new UnixSocketException(sprintf('Cannot listen on "%s": the path exists and is not a socket.', $path));
        }
    }

    /**
     * @throws UnixSocketException
     */
    public function assertSocketAvailable(): void
    {
        self::assertSocketLocation($this->path);

        if (file_exists($this->path) || is_link($this->path)) {
            $this->assertNobodyListens();
        }
    }

    public function listen(bool $autoAccept = true): void
    {
        if ($this->getMainSocket() !== null) {
            parent::listen($autoAccept);
            $this->boundFile ??= $this->identify($this->path);

            return;
        }

        $this->whileDirectoryIsLocked(function () use ($autoAccept): void {
            $this->assertSocketAvailable();
            $this->warnAboutChangeableDirectory();
            if (file_exists($this->path) && !unlink($this->path)) {
                throw new UnixSocketException(sprintf('Cannot remove the old Unix socket "%s".', $this->path));
            }

            $this->bind($autoAccept);
            $this->boundFile = $this->identify($this->path);
            $this->applyPermissions();
        });
    }

    public function keepSocketOfAnotherServer(): void
    {
        if ($this->identify($this->path) !== $this->boundFile) {
            $this->transport = 'tcp';
        }
    }

    private function identify(string $path): ?string
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);

        return $stat === false ? null : $stat['dev'] . ':' . $stat['ino'];
    }

    /**
     * @param \Closure(): void $action
     * @throws UnixSocketException
     */
    private function whileDirectoryIsLocked(\Closure $action): void
    {
        $directory = @fopen(\dirname($this->path), 'r');
        if ($directory !== false && !Wait::until(static fn(): bool => flock($directory, LOCK_EX | LOCK_NB), $this->lockSeconds)) {
            fclose($directory);

            throw new UnixSocketException(sprintf(
                'Cannot listen on "%s": another process holds a lock (flock) on the directory of the socket for %d seconds. Start the server again when no other server starts there.',
                $this->path,
                $this->lockSeconds,
            ));
        }

        try {
            $action();
        } finally {
            if ($directory !== false) {
                flock($directory, LOCK_UN);
                fclose($directory);
            }
        }
    }

    private function bind(bool $autoAccept): void
    {
        [$user, $group] = [$this->user, $this->group];
        $this->user = $this->group = '';
        $umask = umask(0777 & ~$this->mode);
        try {
            parent::listen($autoAccept);
        } finally {
            umask($umask);
            [$this->user, $this->group] = [$user, $group];
        }
    }

    private function assertNobodyListens(): void
    {
        $errno = 0;
        $error = '';
        $client = @stream_socket_client('unix://' . $this->path, $errno, $error, 1.0);
        if ($client !== false) {
            fclose($client);

            throw new UnixSocketException(sprintf('Another server listens on the Unix socket "%s".', $this->path));
        }

        $refused = \defined('SOCKET_ECONNREFUSED') ? \SOCKET_ECONNREFUSED : (\PHP_OS_FAMILY === 'Linux' ? 111 : 61);
        if ($errno !== $refused) {
            throw new UnixSocketException(sprintf(
                'Cannot check if a server listens on the Unix socket "%s": %s. Remove the file if no server uses it.',
                $this->path,
                $error,
            ));
        }
    }

    private function warnAboutChangeableDirectory(): void
    {
        if (posix_geteuid() !== 0) {
            return;
        }

        $changeable = DirectoryTrust::walk(\dirname($this->path))['changeable'];
        if ($changeable !== null) {
            self::log(sprintf(
                '[WARN] A user other than root can change "%s", which is in the path of the Unix socket "%s". '
                . 'Root removes and changes the socket there. Use a directory that only root can write.',
                $changeable,
                $this->path,
            ));
        }
    }

    private function applyPermissions(): void
    {
        $root = posix_geteuid() === 0;
        $owner = $this->owner ?? ($root && $this->user !== '' ? $this->user : null);
        $group = $this->ownerGroup ?? ($root && $this->group !== '' ? $this->group : null);

        if ($owner !== null) {
            $this->apply('socket_user', lchown(...), $owner);
        }
        if ($group !== null) {
            $this->apply('socket_group', lchgrp(...), $group);
        }
    }

    private function apply(string $option, \Closure $change, string|int $value): void
    {
        if (@$change($this->path, $value)) {
            return;
        }

        $error = error_get_last()['message'] ?? 'unknown error';
        $this->unlisten();
        @unlink($this->path);

        throw new UnixSocketException(sprintf('Cannot apply "%s" to the Unix socket "%s": %s', $option, $this->path, $error));
    }

    private static function assertValidPath(string $path): void
    {
        if (str_starts_with($path, 'phar://')) {
            throw new UnixSocketException(sprintf(
                'The Unix socket "%s" is inside a PHAR archive. Use a path on the filesystem.',
                $path,
            ));
        }

        if (!str_starts_with($path, '/')) {
            throw new UnixSocketException(sprintf(
                'The path of a Unix socket must be absolute, got "%s". Example: http+unix:///run/app/app.sock',
                $path,
            ));
        }

        $limit = \PHP_OS_FAMILY === 'Linux' ? 107 : 103;
        if (\strlen($path) > $limit) {
            throw new UnixSocketException(sprintf(
                'The Unix socket path "%s" is too long: %d bytes, the limit of this system is %d.',
                $path,
                \strlen($path),
                $limit,
            ));
        }
    }

    private static function parseMode(mixed $mode): int
    {
        if (!\is_string($mode) || preg_match('/^0?[0-7]{3}\z/', $mode) !== 1) {
            throw new UnixSocketException(sprintf(
                'The "socket_mode" option must be a string with an octal file mode such as "0660", got %s.',
                var_export($mode, true),
            ));
        }

        return (int) octdec($mode);
    }

    /**
     * @param \Closure(string): (array<mixed>|false) $lookup
     */
    private static function parseAccount(string $option, mixed $account, \Closure $lookup): string|int|null
    {
        if (\is_string($account) && ctype_digit($account)) {
            return (int) $account;
        }

        if ($account === null || \is_int($account) || (\is_string($account) && $lookup($account) !== false)) {
            return $account;
        }

        throw new UnixSocketException(sprintf(
            'The "%s" option must be an existing name or a numeric ID, got %s.',
            $option,
            var_export($account, true),
        ));
    }
}

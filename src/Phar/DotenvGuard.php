<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Phar;

use CrazyGoat\WorkermanBundle\ConfigLoader;
use CrazyGoat\WorkermanBundle\Handover\HandoverState;
use CrazyGoat\WorkermanBundle\Util\DirectoryTrust;

/**
 * @internal
 */
final readonly class DotenvGuard
{
    private const REAL_ENVIRONMENT_ONLY = [
        'WORKERMAN_RUNTIME_DIR',
        'WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE',
        'APP_CACHE_DIR',
        'APP_BUILD_DIR',
        'APP_SHARE_DIR',
        'APP_LOG_DIR',
        'SYMFONY_DOTENV_PATH',
        'SYMFONY_DOTENV_VARS',
    ];

    /**
     * @var list<int>
     */
    private array $groups;

    /**
     * @param list<int>|null $groups
     */
    public function __construct(private int $euid, ?array $groups = null)
    {
        $supplementary = $groups ?? posix_getgroups();
        $this->groups = [posix_getegid(), ...($supplementary === false ? [] : $supplementary)];
    }

    /**
     * @param \Closure(): void $load
     */
    public static function loadKeepingRealEnvironment(\Closure $load): void
    {
        $server = array_intersect_key($_SERVER, array_flip(self::REAL_ENVIRONMENT_ONLY));
        $env = array_intersect_key($_ENV, array_flip(self::REAL_ENVIRONMENT_ONLY));

        $load();

        foreach (self::REAL_ENVIRONMENT_ONLY as $name) {
            unset($_SERVER[$name], $_ENV[$name]);
        }
        $_SERVER = $server + $_SERVER;
        $_ENV = $env + $_ENV;
    }

    public function refusal(string $directory): ?string
    {
        $directory = str_starts_with($directory, '/') ? $directory : getcwd() . '/' . $directory;
        $names = @scandir($directory);
        if ($names === false) {
            return sprintf('Refused to read the .env files: cannot list the directory "%s". Give the user that runs the command read access to it.', $directory);
        }

        foreach ($names as $name) {
            $file = $directory . '/' . $name;
            if (($name !== '.env' && !str_starts_with($name, '.env.')) || is_dir($file)) {
                continue;
            }

            if ($this->euid === 0 ? !$this->onlyRootCanChange($file) : !$this->trustedByUser($file)) {
                return $this->euid === 0
                    ? sprintf('Refused to read "%s": root runs the command, and another user can change this file or a directory above it. Make root the owner of the file and of each directory above it, and remove the write permission of the group and of other users. Or remove the file.', $file)
                    : sprintf('Refused to read "%s": it belongs to another user, or other users can change it or its directory. Make the user that runs the command (or root) the owner of the file, and remove the write permission of other users on the file and the directory. Or remove the file.', $file);
            }
        }

        return null;
    }

    private function onlyRootCanChange(string $file): bool
    {
        $walk = DirectoryTrust::walk($file, false);
        $stat = @stat($file);

        return $stat !== false
            && $walk['changeable'] === null
            && $walk['foreignLink'] === null
            && DirectoryTrust::onlyRootWrites($stat, false)
            && !HandoverState::otherUsersCanChange($file)
            && !HandoverState::otherUsersCanChange($walk['path']);
    }

    private function trustedByUser(string $file): bool
    {
        clearstatcache(true);
        $link = @lstat($file);
        $stat = @stat($file);
        $target = realpath($file);
        if ($link === false || $stat === false || $target === false || !$this->isOwnOrRoot($link['uid'])) {
            return false;
        }

        foreach ([$file, $target] as $path) {
            $directory = \dirname($path);
            $verdict = ConfigLoader::checkCacheFilePermissions(
                $path,
                @fileperms($directory),
                @filegroup($directory),
                $stat['mode'],
                $this->isOwnOrRoot($stat['uid']) ? $this->euid : $stat['uid'],
                $this->euid,
                $this->groups,
            );
            if ($verdict['error'] !== null || $verdict['warn'] !== null) {
                return false;
            }
        }

        return true;
    }

    private function isOwnOrRoot(int $uid): bool
    {
        return $uid === 0 || $uid === $this->euid;
    }
}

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
        'APP_RUNTIME',
        'APP_RUNTIME_OPTIONS',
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
     * @return list<string>
     */
    public static function loadKeepingRealEnvironment(string $directory, \Closure $load): array
    {
        $server = array_intersect_key($_SERVER, array_flip(self::REAL_ENVIRONMENT_ONLY));
        $env = array_intersect_key($_ENV, array_flip(self::REAL_ENVIRONMENT_ONLY));

        $load();

        $warnings = self::ignoredNameWarnings($directory, (string) ($_SERVER['APP_ENV'] ?? ''));

        foreach (self::REAL_ENVIRONMENT_ONLY as $name) {
            unset($_SERVER[$name], $_ENV[$name]);
        }
        $_SERVER = $server + $_SERVER;
        $_ENV = $env + $_ENV;

        return $warnings;
    }

    /**
     * @return list<string>
     */
    private static function ignoredNameWarnings(string $directory, string $environment): array
    {
        $files = ['.env'];
        if ($environment !== 'test') {
            $files[] = '.env.local';
        }
        if ($environment !== 'local' && $environment !== '') {
            $files[] = '.env.' . $environment;
            $files[] = '.env.' . $environment . '.local';
        }

        $pattern = '/^[ \t]*(?:export[ \t]+)?(' . implode('|', self::REAL_ENVIRONMENT_ONLY) . ')[ \t]*=/m';
        $warnings = [];
        foreach (array_unique($files) as $name) {
            $file = $directory . '/' . $name;
            preg_match_all($pattern, is_file($file) ? (string) file_get_contents($file) : '', $matches);
            foreach (array_unique($matches[1]) as $variable) {
                $warnings[] = sprintf('Ignored "%s" in "%s": only the real environment can set this variable.', $variable, $file);
            }
        }

        return $warnings;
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
            if ($name !== '.env' && !str_starts_with($name, '.env.')) {
                continue;
            }

            if (is_dir($file)) {
                if ($name === '.env') {
                    continue;
                }

                return sprintf('Refused to read the .env files: "%s" is a directory. With it, APP_ENV can name a file outside the runtime directory. Rename or remove the directory.', $file);
            }

            if ($this->euid === 0 ? !$this->onlyRootCanChange($file) : !$this->trustedByUser($file)) {
                return $this->untrustedFileRefusal($file);
            }
        }

        return null;
    }

    private function untrustedFileRefusal(string $file): string
    {
        if ($this->onlyStickyDirectoryIsOpen($file)) {
            return sprintf('Refused to read "%s": other users can create files in its directory, for example a missing ".env.local". The sticky bit does not stop this. Remove the write permission of the group and of other users from the directory, or remove the file.', $file);
        }

        return $this->euid === 0
            ? sprintf('Refused to read "%s": root runs the command, and another user can change this file or a directory above it. Make root the owner of the file and of each directory above it, and remove the write permission of the group and of other users. Or remove the file.', $file)
            : sprintf('Refused to read "%s": it belongs to another user, or other users can change it or its directory. Make the user that runs the command (or root) the owner of the file, and remove the write permission of other users on the file and the directory. Or remove the file.', $file);
    }

    private function onlyStickyDirectoryIsOpen(string $file): bool
    {
        $directory = @stat(\dirname($file));
        $stat = @stat($file);

        return $directory !== false
            && $stat !== false
            && ($directory['mode'] & 01000) !== 0
            && ($directory['mode'] & 0022) !== 0
            && ($stat['mode'] & 0022) === 0
            && $this->isOwnOrRoot($stat['uid'])
            && $this->isOwnOrRoot($directory['uid']);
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

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Handover;

use CrazyGoat\WorkermanBundle\MasterFingerprint;
use CrazyGoat\WorkermanBundle\Util\DirectoryTrust;
use CrazyGoat\WorkermanBundle\Util\ProcFileReader;
use CrazyGoat\WorkermanBundle\Worker\ListenScheme;

/**
 * @internal
 */
final readonly class HandoverState
{
    /**
     * @param list<string> $listens
     */
    public function __construct(
        public int $pid,
        public int $startTime,
        public int $processGroup,
        public int $gracefulStopTimeout,
        public int $slots,
        public ?string $blocker,
        public array $listens,
    ) {
    }

    /**
     * @param mixed[] $config
     */
    public static function blocker(#[\SensitiveParameter] array $config, bool $daemon): ?string
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            return 'it works on Linux only';
        }

        if (!$daemon) {
            return 'the server runs in the foreground, and what watches it (systemd, the container) sees it end. Start it with "-d"';
        }

        return self::serverBlocker($config);
    }

    public static function systemdBlocker(int $pid): ?string
    {
        return self::isMainProcessOfService((string) ProcFileReader::read('/proc/' . $pid . '/cgroup'), $pid, self::mainPidOfService(...))
            ? 'it is the main process of a systemd service, and systemd stops the service when that process ends'
            : null;
    }

    /**
     * @param \Closure(string, bool): ?int $mainPidOfService
     */
    public static function isMainProcessOfService(string $cgroup, int $pid, \Closure $mainPidOfService): bool
    {
        if (preg_match('#^(?:0|\d+:name=systemd):(.*/([^/\n]+\.service))$#m', $cgroup, $match) !== 1) {
            return false;
        }

        $mainPid = $mainPidOfService($match[2], substr_count($match[1], '.service') > 1);

        return $mainPid === null || $mainPid === $pid;
    }

    private static function mainPidOfService(string $unit, bool $userUnit): ?int
    {
        $output = [];
        $status = 1;
        @exec(sprintf('systemctl %s show --property=MainPID --value %s 2>/dev/null', $userUnit ? '--user' : '--system', escapeshellarg($unit)), $output, $status);

        return $status === 0 && ctype_digit($output[0] ?? '') ? (int) $output[0] : null;
    }

    /**
     * @param mixed[] $config
     */
    public static function serverBlocker(#[\SensitiveParameter] array $config): ?string
    {
        foreach (\is_array($config['servers'] ?? null) ? $config['servers'] : [] as $server) {
            if (!\is_array($server)) {
                continue;
            }

            $name = \is_string($server['name'] ?? null) ? $server['name'] : '';
            $listen = \is_string($server['listen'] ?? null) ? $server['listen'] : '';
            if (ListenScheme::fromListen($listen) === ListenScheme::HttpUnix) {
                return sprintf('the server "%s" listens on a Unix socket, which two masters cannot share', $name);
            }

            if (!($server['reuse_port'] ?? false)) {
                return sprintf('the server "%s" does not have "reuse_port: true"', $name);
            }
        }

        return null;
    }

    /**
     * @param mixed[] $config
     * @return list<string>
     */
    public static function listens(#[\SensitiveParameter] array $config): array
    {
        $listens = [];
        foreach (\is_array($config['servers'] ?? null) ? $config['servers'] : [] as $server) {
            $listens[] = \is_array($server) && \is_string($server['listen'] ?? null) ? $server['listen'] : '';
        }
        sort($listens);

        return $listens;
    }

    public static function path(string $pidFile): string
    {
        return $pidFile . '.handover';
    }

    public static function otherUsersCanChange(string $pidFile): bool
    {
        if (!\function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return false;
        }

        $directory = \dirname($pidFile);
        $walk = DirectoryTrust::walk(str_starts_with($directory, '/') ? $directory : getcwd() . '/' . $directory, false);
        $stat = @stat($walk['path']);

        return $walk['changeable'] !== null || $walk['foreignLink'] !== null || $stat === false || !DirectoryTrust::onlyRootWrites($stat, false);
    }

    public function toJson(): string
    {
        return json_encode(get_object_vars($this), \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function fromJson(string $json): ?self
    {
        $data = json_decode($json, true);
        if (!\is_array($data) || !\is_int($data['pid'] ?? null) || !\is_int($data['startTime'] ?? null)) {
            return null;
        }

        return new self(
            $data['pid'],
            $data['startTime'],
            (int) ($data['processGroup'] ?? 0),
            (int) ($data['gracefulStopTimeout'] ?? 30),
            (int) ($data['slots'] ?? 0),
            \is_string($data['blocker'] ?? null) ? $data['blocker'] : null,
            array_values(array_filter((array) ($data['listens'] ?? []), \is_string(...))),
        );
    }

    public function writeTo(string $pidFile): void
    {
        if (self::otherUsersCanChange($pidFile)) {
            return;
        }

        $path = self::path($pidFile);
        $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $handle = @fopen($temporary, 'x');
        if ($handle === false) {
            return;
        }

        $written = chmod($temporary, 0600) && fwrite($handle, $this->toJson()) !== false;
        fclose($handle);
        if (!$written || !@rename($temporary, $path)) {
            @unlink($temporary);
        }
    }

    public static function of(string $pidFile, int $pid): ?self
    {
        $path = self::path($pidFile);
        $state = is_file($path) ? self::fromJson((string) file_get_contents($path)) : null;

        return $state instanceof self && $state->pid === $pid && $state->startTime === MasterFingerprint::readStartTimeForPid($pid)
            ? $state
            : null;
    }
}

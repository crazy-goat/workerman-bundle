<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Util\Wait;

final readonly class StatusFileReader
{
    public function __construct(
        private ConfigLoader $configLoader,
    ) {
    }

    public function waitForFile(string $filePath, int $timeout): bool
    {
        return Wait::until(static function () use ($filePath): bool {
            clearstatcache(true, $filePath);

            return file_exists($filePath) && filesize($filePath) > 0;
        }, $timeout);
    }

    /**
     * @internal
     */
    public static function pathFor(string $pidFile): string
    {
        if ($pidFile === '') {
            return '';
        }

        return str_ends_with($pidFile, '.pid') ? substr($pidFile, 0, -4) . '.status' : $pidFile . '.server-status';
    }

    public function getStatusFilePath(): string
    {
        $config = $this->configLoader->getWorkermanConfig();
        $pidFile = $config['pid_file'] ?? '';

        return \is_string($pidFile) ? self::pathFor($pidFile) : '';
    }

    public function getStatusTimeout(): int
    {
        $config = $this->configLoader->getWorkermanConfig();
        $timeout = $config['status_timeout'] ?? 5;

        return \is_int($timeout) ? $timeout : 5;
    }
}

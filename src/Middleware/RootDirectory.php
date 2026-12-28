<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Middleware;

use CrazyGoat\WorkermanBundle\Exception\StaticFileMiddlewareException;
use CrazyGoat\WorkermanBundle\Worker\MasterWorker;

/**
 * @internal
 */
final class RootDirectory
{
    private static bool $mayBeMissing = false;

    private readonly string $configured;
    private ?string $resolved = null;
    private bool $missing = false;

    public static function allowMissing(bool $allow = true): void
    {
        self::$mayBeMissing = $allow;
    }

    /**
     * @throws StaticFileMiddlewareException
     */
    public function __construct(string $directory)
    {
        if (str_starts_with($directory, 'phar://')) {
            $this->configured = rtrim($directory, '\\/');

            return;
        }

        $this->configured = str_starts_with($directory, '/') ? $directory : getcwd() . '/' . $directory;
        $resolved = realpath($directory);
        if ($resolved !== false) {
            $this->resolved = $resolved;

            return;
        }

        if (!self::$mayBeMissing) {
            throw new StaticFileMiddlewareException(sprintf('Root directory does not exist: %s', $directory));
        }

        $this->report(true);
    }

    public function path(): ?string
    {
        if (str_starts_with($this->configured, 'phar://')) {
            return $this->configured;
        }

        if ($this->resolved === null || !is_dir($this->resolved) || is_link($this->resolved)) {
            clearstatcache(true);
            $resolved = realpath($this->configured);
            if ($resolved === false || $resolved === DIRECTORY_SEPARATOR || !is_dir($resolved)) {
                $this->report(true);

                return null;
            }
            $this->resolved = $resolved;
        }

        $this->report(false);

        return $this->resolved;
    }

    private function report(bool $missing): void
    {
        if ($missing === $this->missing) {
            return;
        }

        $this->missing = $missing;
        if (!$missing) {
            StaticFilesRealPathCache::resetCache();
        }

        MasterWorker::log(sprintf(
            $missing
                ? '[ERROR] The root directory "%s" of the static files middleware does not exist. No static file is served until it exists again.'
                : '[INFO] The root directory "%s" of the static files middleware exists again.',
            $this->configured,
        ));
    }
}

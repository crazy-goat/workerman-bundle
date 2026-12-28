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
    private const LOG_WINDOW_SECONDS = 60;
    private const LOG_LINES_PER_WINDOW = 2;

    private static bool $mayBeMissing = false;
    private static ?\Closure $clock = null;

    private readonly string $configured;
    private ?string $resolved = null;
    private bool $missing = false;
    private bool $loggedMissing = false;
    private ?int $windowStart = null;
    private int $lines = 0;

    public static function allowMissing(bool $allow = true): void
    {
        self::$mayBeMissing = $allow;
    }

    /**
     * @param (\Closure(): int)|null $clock
     */
    public static function useClock(?\Closure $clock): void
    {
        self::$clock = $clock;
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
        if ($resolved !== false && $resolved !== DIRECTORY_SEPARATOR) {
            $this->resolved = $resolved;

            return;
        }

        if (!self::$mayBeMissing) {
            throw new StaticFileMiddlewareException(sprintf(
                $resolved === false ? 'Root directory does not exist: %s' : 'Root directory resolves to "/": %s',
                $directory,
            ));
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
        if ($missing !== $this->missing) {
            $this->missing = $missing;
            if (!$missing) {
                StaticFilesRealPathCache::resetCache();
            }
        }

        if ($missing === $this->loggedMissing || !$this->takeLogLine()) {
            return;
        }

        $this->loggedMissing = $missing;
        MasterWorker::log(sprintf(
            $missing
                ? '[ERROR] The root directory "%s" of the static files middleware does not exist. No static file is served until it exists again.'
                : '[INFO] The root directory "%s" of the static files middleware exists again.',
            $this->configured,
        ));
    }

    private function takeLogLine(): bool
    {
        $now = self::$clock instanceof \Closure ? (self::$clock)() : intdiv((int) hrtime(true), 1_000_000_000);
        if ($this->windowStart === null || $now - $this->windowStart >= self::LOG_WINDOW_SECONDS) {
            $this->windowStart = $now;
            $this->lines = 0;
        }

        if ($this->lines >= self::LOG_LINES_PER_WINDOW) {
            return false;
        }

        ++$this->lines;

        return true;
    }
}

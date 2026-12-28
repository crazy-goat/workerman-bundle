<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Reboot\FileMonitorWatcher;

use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use Workerman\Events\EventInterface;
use Workerman\Worker;

final class InotifyMonitorWatcher extends FileMonitorWatcher
{
    private const RELOAD_DELAY = 0.33;
    private const DEFERRED_WALK_DELAY = 0.01;
    /** @var resource */
    private $fd;
    /** @var array<int, string> */
    private array $pathByWd = [];
    /** @var array<string, int> */
    private array $watchedPaths = [];
    /** @var array<int, true> */
    private array $treeWds = [];
    /** @var array<int, array<string, true>> */
    private array $fileNamesByWd = [];
    /** @var array<int, array<string, true>> */
    private array $awaitedNamesByWd = [];
    /** @var array<int, array<string, true>> */
    private array $matchingFilesByWd = [];
    /** @var array<string, true> */
    private array $loggedWatchFailures = [];
    private \Closure|null $reloadCallback = null;

    public function start(): void
    {
        if (function_exists('inotify_init') && Worker::$globalEvent instanceof EventInterface) {
            try {
                $fd = @\inotify_init();
            } catch (\ErrorException) {
                $fd = false;
            }
            if ($fd === false) {
                try {
                    @MasterWorker::log(
                        'InotifyMonitorWatcher: inotify_init() failed, files are not watched; '
                        . 'check /proc/sys/fs/inotify/max_user_instances and the open files limit',
                    );
                } catch (\ErrorException) {
                }

                return;
            }

            $this->fd = $fd;
            stream_set_blocking($this->fd, false);

            foreach ($this->sourceDir as $dir) {
                $this->watchTreeDir($dir);
                $this->watchFile($dir);
            }

            foreach ($this->sourceFiles as $file) {
                $this->watchFile($file);
            }

            Worker::$globalEvent->delay(self::DEFERRED_WALK_DELAY, $this->deferredWalk(...));

            Worker::$globalEvent->onReadable($this->fd, $this->onNotify(...));
        }
    }

    private function deferredWalk(): void
    {
        foreach ($this->sourceDir as $dir) {
            $this->watchDirTree($dir);
        }
    }

    private function watchFile(string $file): void
    {
        $wd = is_dir(dirname($file)) ? $this->watchDir(dirname($file)) : null;
        if ($wd !== null) {
            $this->fileNamesByWd[$wd][basename($file)] = true;
        }
    }

    private function rewatchSources(): void
    {
        clearstatcache();

        foreach ([...$this->sourceDir, ...$this->sourceFiles] as $entry) {
            $parentWd = $this->watchedPaths[dirname($entry)] ?? null;
            $wasWatched = $parentWd !== null && isset($this->fileNamesByWd[$parentWd][basename($entry)]);

            if (!$this->watchNearestAncestor($entry) || $wasWatched || !file_exists($entry)) {
                continue;
            }

            if (in_array($entry, $this->sourceDir, true)) {
                $this->watchDirTree($entry);
            }
            $this->scheduleReload();
        }
    }

    private function watchNearestAncestor(string $entry): bool
    {
        do {
            $child = $entry;
            while (!is_dir($path = dirname($child)) && $path !== $child) {
                $child = $path;
            }

            $wd = is_dir($path) ? $this->watchDir($path) : null;
            if ($wd === null) {
                return false;
            }

            if ($child === $entry) {
                $this->fileNamesByWd[$wd][basename($entry)] = true;

                return true;
            }

            $this->awaitedNamesByWd[$wd][basename($child)] = true;
            clearstatcache();
        } while (is_dir($child));

        return false;
    }

    private function watchTreeDir(string $path): bool
    {
        $wd = $this->watchDir($path);
        if ($wd === null) {
            return false;
        }

        $this->treeWds[$wd] = true;

        return true;
    }

    private function isWatchedName(int $wd, string $name): bool
    {
        return isset($this->fileNamesByWd[$wd][$name]) || (isset($this->treeWds[$wd]) && $this->checkPattern($name));
    }

    /**
     * @param resource $inotifyFd
     */
    private function onNotify(mixed $inotifyFd): void
    {
        $events = \inotify_read($inotifyFd) ?: [];

        foreach ($events as $event) {
            if ($this->isFlagSet($event['mask'], IN_IGNORED)) {
                $path = $this->pathByWd[$event['wd']] ?? null;
                $heldSource = isset($this->fileNamesByWd[$event['wd']]) || isset($this->awaitedNamesByWd[$event['wd']]);
                unset($this->pathByWd[$event['wd']], $this->treeWds[$event['wd']], $this->fileNamesByWd[$event['wd']], $this->matchingFilesByWd[$event['wd']], $this->awaitedNamesByWd[$event['wd']]);
                if ($path !== null) {
                    unset($this->watchedPaths[$path]);
                    unset($this->loggedWatchFailures[$path]);
                }
                if ($heldSource) {
                    $this->rewatchSources();
                }
                continue;
            }

            if (($event['mask'] & (IN_CREATE | IN_MOVED_TO)) !== 0 && isset($this->awaitedNamesByWd[$event['wd']][$event['name']])) {
                $this->rewatchSources();
            }

            $parentPath = $this->pathByWd[$event['wd']] ?? null;
            if ($parentPath !== null && $this->onDirectoryMoved($event['wd'], $parentPath, $event['name'], $event['mask'])) {
                continue;
            }

            if ($this->isWatchedName($event['wd'], $event['name'])) {
                $this->rememberFile($event['wd'], $event['name'], ($event['mask'] & (IN_DELETE | IN_MOVED_FROM)) === 0);
                $this->scheduleReload();
            }
        }
    }

    private function onDirectoryMoved(int $wd, string $parentPath, string $name, int $mask): bool
    {
        $path = rtrim($parentPath, '/') . '/' . $name;
        $isSourceDir = in_array($path, $this->sourceDir, true);
        $isTreeDir = $this->isFlagSet($mask, IN_ISDIR) && isset($this->treeWds[$wd]);
        if (!$isSourceDir && !$isTreeDir) {
            return false;
        }

        if (($mask & (IN_CREATE | IN_MOVED_TO)) !== 0) {
            if (isset($this->watchedPaths[$path])) {
                $this->forgetWatchedTree($path);
            }
            $hasWatchedFile = ($this->isFlagSet($mask, IN_ISDIR) || is_dir($path)) && $this->watchDirTree($path);
            if ($isSourceDir || $hasWatchedFile) {
                $this->scheduleReload();
            }

            return true;
        }

        if ($this->isFlagSet($mask, IN_MOVED_FROM)) {
            $hadWatchedFile = $this->hasWatchedFile($path);
            $this->forgetWatchedTree($path);
            if ($isSourceDir || $hadWatchedFile) {
                $this->scheduleReload();
            }

            return true;
        }

        return false;
    }

    private function scheduleReload(): void
    {
        if ($this->reloadCallback instanceof \Closure) {
            return;
        }

        $this->reloadCallback = function (): void {
            $this->reloadCallback = null;
            $this->reload();
        };

        $this->worker::$globalEvent?->delay(self::RELOAD_DELAY, $this->reloadCallback);
    }

    private function watchDirTree(string $path): bool
    {
        if (!$this->watchTreeDir($path)) {
            return false;
        }

        try {
            $iterator = $this->createRecursiveIterator(
                $path,
                \FilesystemIterator::SKIP_DOTS,
                \RecursiveIteratorIterator::SELF_FIRST,
            );
        } catch (\UnexpectedValueException) {
            return false;
        }

        $hasWatchedFile = false;
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isDir()) {
                $this->watchTreeDir($file->getPathname());
            } elseif ($this->checkPattern($file->getFilename())) {
                $wd = $this->watchedPaths[$file->getPath()] ?? null;
                if ($wd !== null) {
                    $this->rememberFile($wd, $file->getFilename(), true);
                }
                $hasWatchedFile = true;
            }
        }

        return $hasWatchedFile;
    }

    private function rememberFile(int $wd, string $name, bool $exists): void
    {
        if (!$exists) {
            unset($this->matchingFilesByWd[$wd][$name]);
        } elseif (isset($this->treeWds[$wd]) && $this->checkPattern($name)) {
            $this->matchingFilesByWd[$wd][$name] = true;
        }
    }

    private function hasWatchedFile(string $path): bool
    {
        foreach ($this->pathByWd as $wd => $watchedPath) {
            if (($watchedPath === $path || str_starts_with($watchedPath, $path . '/')) && !empty($this->matchingFilesByWd[$wd])) {
                return true;
            }
        }

        return false;
    }

    private function forgetWatchedTree(string $path): void
    {
        unset($this->watchedPaths[$path], $this->loggedWatchFailures[$path]);
        foreach ($this->pathByWd as $wd => $watchedPath) {
            if ($watchedPath === $path || str_starts_with($watchedPath, $path . '/')) {
                unset($this->pathByWd[$wd], $this->treeWds[$wd], $this->matchingFilesByWd[$wd], $this->watchedPaths[$watchedPath], $this->loggedWatchFailures[$watchedPath]);
            }
        }
    }

    private function watchDir(string $path): ?int
    {
        if (isset($this->watchedPaths[$path])) {
            return $this->watchedPaths[$path];
        }

        $wd = @\inotify_add_watch($this->fd, $path, IN_MODIFY | IN_CREATE | IN_DELETE | IN_MOVED_TO | IN_MOVED_FROM);

        if ($wd === false) {
            if (!isset($this->loggedWatchFailures[$path])) {
                $this->loggedWatchFailures[$path] = true;
                MasterWorker::log(sprintf(
                    'InotifyMonitorWatcher: failed to watch "%s" (inotify_add_watch() returned false); '
                    . 'check /proc/sys/fs/inotify/max_user_watches if many directories are unwatched',
                    $path,
                ));
            }

            return null;
        }

        $previousPath = $this->pathByWd[$wd] ?? null;
        if ($previousPath !== null && $previousPath !== $path) {
            unset($this->watchedPaths[$previousPath]);
        }

        $this->pathByWd[$wd] = $path;
        $this->watchedPaths[$path] = $wd;

        return $wd;
    }

    private function isFlagSet(int $check, int $flag): bool
    {
        return ($check & $flag) === $flag;
    }
}

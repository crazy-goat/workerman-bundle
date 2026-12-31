<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Reboot\FileMonitorWatcher;

use Workerman\Worker;

class PollingMonitorWatcher extends FileMonitorWatcher
{
    private const SWEEP_FINISHED = 0;

    private const SWEEP_INTERRUPTED = 1;

    private const SWEEP_RELOADED = 2;

    private const SWEEP_OUT_OF_BUDGET = 3;

    private int $lastMTime;

    /**
     * @var array<int, \RecursiveIteratorIterator<\RecursiveDirectoryIterator>>
     */
    private array $iterators = [];

    private int $sweepStart = 0;

    /** @var list<string|null> */
    private array $fileStates = [];

    /** @var array<int, array<string, int>> */
    private array $sweptFiles = [];

    /** @var array<int, array<string, int>> */
    private array $knownFiles = [];

    /**
     * @param string[] $sourceDir
     * @param string[] $filePattern
     */
    public function __construct(
        Worker $worker,
        array $sourceDir,
        array $filePattern,
        private readonly int $pollingInterval = self::DEFAULT_POLLING_INTERVAL,
        private readonly int $maxFilesPerTick = self::DEFAULT_MAX_FILES_PER_TICK,
    ) {
        if ($pollingInterval < 1 || $maxFilesPerTick < 1) {
            throw new \InvalidArgumentException(sprintf(
                'Polling interval and max files per tick must be >= 1, got %d and %d.',
                $pollingInterval,
                $maxFilesPerTick,
            ));
        }

        parent::__construct($worker, $sourceDir, $filePattern);
    }

    public function start(): void
    {
        $this->lastMTime = time();
        $this->fileStates = $this->readFileStates();
        $this->worker::$globalEvent?->repeat($this->pollingInterval, $this->checkFileSystemChanges(...));
        $this->worker->log($this->worker->name . ' Polling file monitoring started with interval ' . $this->pollingInterval . 's, max ' . $this->maxFilesPerTick . ' files/tick.');
    }

    private function checkFileSystemChanges(): void
    {
        $fileStates = $this->readFileStates();
        if ($fileStates !== $this->fileStates) {
            $this->fileStates = $fileStates;
            $this->reload();

            return;
        }

        $filesProcessed = 0;
        $dirKeys = \array_keys($this->sourceDir);
        $dirCount = \count($dirKeys);

        for ($offset = 0; $offset < $dirCount; $offset++) {
            $dirIdx = $dirKeys[($this->sweepStart + $offset) % $dirCount];
            $outcome = $this->sweepDirectory($dirIdx, $filesProcessed);

            if ($outcome === self::SWEEP_OUT_OF_BUDGET) {
                $this->sweepStart = ($this->sweepStart + $offset) % $dirCount;

                return;
            }

            if ($outcome === self::SWEEP_RELOADED) {
                return;
            }

            if ($outcome === self::SWEEP_INTERRUPTED) {
                continue;
            }

            unset($this->iterators[$dirIdx]);

            if ($this->differsFromLastSweep($dirIdx)) {
                $this->resetSweep();
                $this->reload();

                return;
            }
        }

        $this->sweepStart = 0;
    }

    private function sweepDirectory(int $dirIdx, int &$filesProcessed): int
    {
        $dir = $this->sourceDir[$dirIdx];
        $iterator = $this->iterators[$dirIdx] ?? null;
        try {
            if ($iterator === null) {
                $this->sweptFiles[$dirIdx] = [];
                $iterator = $this->createRecursiveIterator(
                    $dir,
                    \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS,
                    \RecursiveIteratorIterator::LEAVES_ONLY,
                );
                $iterator->rewind();
                $this->iterators[$dirIdx] = $iterator;
            }

            while ($iterator->valid()) {
                $filesProcessed++;
                if ($filesProcessed > $this->maxFilesPerTick) {
                    return self::SWEEP_OUT_OF_BUDGET;
                }

                /** @var \SplFileInfo $file */
                $file = $iterator->current();

                if ($this->isChangedFile($dirIdx, $file)) {
                    $this->resetSweep();

                    $this->reload();

                    return self::SWEEP_RELOADED;
                }

                $iterator->next();
            }
        } catch (\UnexpectedValueException) {
            clearstatcache(true, $dir);
            if (is_dir($dir)) {
                unset($this->iterators[$dirIdx]);

                return self::SWEEP_INTERRUPTED;
            }
        }

        return self::SWEEP_FINISHED;
    }

    private function isChangedFile(int $dirIdx, \SplFileInfo $file): bool
    {
        if (!$this->checkPattern($file->getFilename())) {
            return false;
        }

        try {
            $mtime = $file->getMTime();
        } catch (\RuntimeException) {
            return false;
        }

        return $this->recordFile($dirIdx, $file->getPathname(), $mtime);
    }

    private function recordFile(int $dirIdx, string $path, int $mtime): bool
    {
        $this->sweptFiles[$dirIdx][$path] = $mtime;
        if ($mtime <= $this->lastMTime) {
            return false;
        }

        if (isset($this->knownFiles[$dirIdx])) {
            $this->knownFiles[$dirIdx][$path] = $mtime;
        }
        $this->lastMTime = $mtime;

        return true;
    }

    private function differsFromLastSweep(int $dirIdx): bool
    {
        $files = $this->sweptFiles[$dirIdx] ?? [];
        ksort($files);
        $known = $this->knownFiles[$dirIdx] ?? null;
        if ($known !== null) {
            ksort($known);
        }
        $this->knownFiles[$dirIdx] = $files;

        return $known !== null && $known !== $files;
    }

    /**
     * @return list<string|null>
     */
    private function readFileStates(): array
    {
        return array_map(static function (string $path): ?string {
            clearstatcache(true, $path);

            return is_file($path) ? @filemtime($path) . ':' . @hash_file('xxh128', $path) : null;
        }, $this->sourceFiles);
    }

    private function resetSweep(): void
    {
        $this->iterators = [];
        $this->sweepStart = 0;
    }
}

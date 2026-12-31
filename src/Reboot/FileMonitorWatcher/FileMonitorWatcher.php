<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Reboot\FileMonitorWatcher;

use CrazyGoat\WorkermanBundle\Utils;
use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use Workerman\Worker;

abstract class FileMonitorWatcher
{
    public const DEFAULT_POLLING_INTERVAL = 3;

    public const DEFAULT_MAX_FILES_PER_TICK = 500;

    /** @var string[] */
    protected readonly array $sourceDir;

    /** @var list<string> */
    protected array $sourceFiles = [];

    private readonly string $filePatternRegex;

    /**
     * @param string[] $sourceDir
     * @param string[] $filePattern
     */
    public static function create(
        Worker $worker,
        array $sourceDir,
        array $filePattern,
        int $pollingInterval = self::DEFAULT_POLLING_INTERVAL,
        int $maxFilesPerTick = self::DEFAULT_MAX_FILES_PER_TICK,
    ): self {
        return \extension_loaded('inotify')
            ? new InotifyMonitorWatcher($worker, $sourceDir, $filePattern)
            : new PollingMonitorWatcher($worker, $sourceDir, $filePattern, $pollingInterval, $maxFilesPerTick)
        ;
    }

    /**
     * @param string[] $sourceDir
     * @param string[] $filePattern
     */
    protected function __construct(protected readonly Worker $worker, array $sourceDir, array $filePattern)
    {
        $sourceDir = array_map(static fn(string $path): string => rtrim($path, '/') ?: '/', $sourceDir);
        $this->sourceDir = array_filter($sourceDir, is_dir(...));
        $this->sourceFiles = array_values(array_diff($sourceDir, $this->sourceDir));
        $this->warnAboutMissingEntries();
        $this->filePatternRegex = $this->compilePatterns($filePattern);
    }

    abstract public function start(): void;

    final protected function checkPattern(string $filename): bool
    {
        if ($this->filePatternRegex === '') {
            return false;
        }

        $result = \preg_match($this->filePatternRegex, $filename);
        if ($result === false) {
            throw new \RuntimeException(\preg_last_error_msg());
        }

        return $result === 1;
    }

    private function warnAboutMissingEntries(): void
    {
        foreach ($this->sourceFiles as $path) {
            if (!file_exists($path) && !str_starts_with(basename($path), '.env')) {
                MasterWorker::log(sprintf(
                    'FileMonitorWatcher: the source_dir entry "%s" does not exist. If it is a file, it is watched '
                    . 'when you create it. If it is a directory, create it and restart the server.',
                    $path,
                ));
            }
        }
    }

    /**
     * @param string[] $patterns
     */
    private function compilePatterns(array $patterns): string
    {
        if ($patterns === []) {
            return '';
        }

        $regexes = \array_map($this->globToRegex(...), $patterns);

        return '/^(?:' . \implode('|', $regexes) . ')$/D';
    }

    private function globToRegex(string $glob): string
    {
        $regex = '';
        $i = 0;
        $length = \strlen($glob);

        while ($i < $length) {
            $char = $glob[$i];

            switch ($char) {
                case '\\':
                    if ($i + 1 < $length) {
                        $regex .= \preg_quote($glob[$i + 1], '/');
                        $i++;
                    } else {
                        $regex .= '(?!)';
                    }
                    break;

                case '*':
                    $regex .= '.*';
                    break;

                case '?':
                    $regex .= '.';
                    break;

                case '[':
                    $class = $this->bracketExpression($glob, $i);

                    if ($class === null) {
                        $regex .= \preg_quote($char, '/');
                    } else {
                        [$translated, $i] = $class;
                        $regex .= $translated;
                    }
                    break;

                default:
                    $regex .= \preg_quote($char, '/');
            }

            $i++;
        }

        return $regex;
    }

    /**
     * @return array{string, int}|null
     */
    private function bracketExpression(string $glob, int $start): ?array
    {
        $class = '';
        $length = \strlen($glob);
        $j = $start + 1;

        if ($j < $length && $glob[$j] === '!') {
            $class .= '^';
            $j++;
        }

        if ($j < $length && $glob[$j] === ']') {
            $class .= ']';
            $j++;
        }

        while ($j < $length && $glob[$j] !== ']') {
            $class .= $glob[$j] === '-' ? '-' : \preg_quote($glob[$j], '/');
            $j++;
        }

        return $j < $length ? ['[' . $class . ']', $j] : null;
    }

    /**
     * @param int<0, max> $flags
     * @param 0|1|2       $mode
     * @return \RecursiveIteratorIterator<\RecursiveDirectoryIterator>
     */
    protected function createRecursiveIterator(string $dir, int $flags, int $mode): \RecursiveIteratorIterator
    {
        return new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, $flags),
            $mode,
            \RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
    }

    final protected function reload(): void
    {
        Utils::reload(reloadAllWorkers: true);
    }
}

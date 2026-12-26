<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Status;

use CrazyGoat\WorkermanBundle\ConfigLoader;
use CrazyGoat\WorkermanBundle\Exception\ServerNotRunningException;
use CrazyGoat\WorkermanBundle\ProcessInspector;
use CrazyGoat\WorkermanBundle\StatusFileReader;
use CrazyGoat\WorkermanBundle\Util\Wait;

/**
 * @internal
 * @phpstan-import-type Snapshot from StatusParser
 */
final readonly class StatusCollector
{
    private const EPERM = 1;

    public function __construct(
        private ConfigLoader $configLoader,
        private StatusFileReader $statusFileReader,
        private ProcessInspector $processInspector,
    ) {
    }

    /**
     * @param \Closure(): int $runningMasterPid
     */
    public function collect(\Closure $runningMasterPid): StatusReport
    {
        try {
            try {
                $masterPid = $runningMasterPid();
            } catch (ServerNotRunningException $e) {
                return $this->explainNotRunning($e);
            }

            return $this->ask($masterPid);
        } catch (\Throwable $e) {
            return StatusReport::error($e->getMessage());
        }
    }

    private function ask(int $masterPid): StatusReport
    {
        $file = $this->statusFileReader->getStatusFilePath();

        @\unlink($file);
        \clearstatcache(true, $file);
        if (\file_exists($file)) {
            return StatusReport::error(\sprintf('Cannot remove the old status file "%s". Run the command as the user that started the server.', $file));
        }

        if (!\posix_kill($masterPid, \SIGIOT)) {
            return StatusReport::error(\sprintf('Cannot signal the master process %d.', $masterPid));
        }

        $timeout = $this->statusFileReader->getStatusTimeout();
        $snapshot = $this->read($file, $masterPid, $timeout);
        @\unlink($file);

        return $snapshot === null
            ? StatusReport::error(\sprintf('The master process %d did not answer within %d seconds.', $masterPid, $timeout))
            : StatusReport::running($snapshot);
    }

    /**
     * @return Snapshot|null
     */
    private function read(string $file, int $masterPid, int $timeout): ?array
    {
        $parser = new StatusParser();
        $snapshot = null;

        Wait::until(static function () use ($parser, $file, $masterPid, &$snapshot): bool {
            $content = @\file_get_contents($file);
            $snapshot = (\is_string($content) ? $parser->parse($content, $masterPid) : null) ?? $snapshot;

            return $snapshot !== null && $snapshot['summary']['not_answered'] === 0;
        }, $timeout);

        return $snapshot;
    }

    private function explainNotRunning(ServerNotRunningException $e): StatusReport
    {
        $pidFile = $this->configLoader->getWorkermanConfig()['pid_file'] ?? '';
        if (!\is_string($pidFile) || $pidFile === '') {
            return StatusReport::notRunning($e->getMessage());
        }

        if ($this->isHidden($pidFile)) {
            return StatusReport::error(\sprintf('Permission denied for the pid file "%s". Run the command as the user that started the server.', $pidFile));
        }

        $pid = (int) @\file_get_contents($pidFile);
        if ($pid <= 0) {
            return StatusReport::notRunning($e->getMessage());
        }

        if (!\posix_kill($pid, 0) && \posix_get_last_error() === self::EPERM) {
            return StatusReport::error(\sprintf('Permission denied to signal the master process %d. Run the command as the user that started the server.', $pid));
        }

        return $this->processInspector->isProcessAlive($pid)
            ? StatusReport::error($e->getMessage())
            : StatusReport::notRunning($e->getMessage());
    }

    private function isHidden(string $path): bool
    {
        \clearstatcache();
        if (\file_exists($path)) {
            return !\is_readable($path);
        }

        do {
            $path = \dirname($path);
        } while (!\file_exists($path) && $path !== \dirname($path));

        return !\is_executable($path);
    }
}

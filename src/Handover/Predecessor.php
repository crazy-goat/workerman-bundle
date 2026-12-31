<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Handover;

use CrazyGoat\WorkermanBundle\MasterFingerprint;
use CrazyGoat\WorkermanBundle\Util\ProcFileReader;
use CrazyGoat\WorkermanBundle\Util\ProcStatParser;

/**
 * @internal
 */
final readonly class Predecessor
{
    private int $processGroup;

    public function __construct(public HandoverState $state)
    {
        $this->processGroup = (int) posix_getpgid($state->pid);
    }

    public static function isMasterProcess(int $pid): bool
    {
        return MasterFingerprint::readUidForPid($pid) === posix_getuid()
            && str_starts_with((string) ProcFileReader::read('/proc/' . $pid . '/cmdline'), 'WorkerMan: master process');
    }

    public function isMasterAlive(): bool
    {
        $fields = $this->fields($this->state->pid);

        return $fields !== null && (int) ($fields[19] ?? 0) === $this->state->startTime;
    }

    /**
     * @return list<int>
     */
    public function workerPids(): array
    {
        $pids = [];
        foreach ($this->processGroup > 1 ? (glob('/proc/[0-9]*', \GLOB_ONLYDIR) ?: []) : [] as $directory) {
            $pid = (int) basename($directory);
            if ((int) ($this->fields($pid)[2] ?? 0) !== $this->processGroup) {
                continue;
            }

            $title = rtrim((string) ProcFileReader::read($directory . '/cmdline'), "\0 ");
            if (str_starts_with($title, 'WorkerMan: worker process') && preg_match('#\[Scheduler\] (?!none$)#', $title) !== 1) {
                $pids[] = $pid;
            }
        }

        return $pids;
    }

    public function isGone(): bool
    {
        return !$this->isMasterAlive() && $this->workerPids() === [];
    }

    public function kill(): void
    {
        $workers = $this->workerPids();
        if ($this->isMasterAlive()) {
            posix_kill($this->state->pid, \SIGKILL);
        }

        foreach ($workers as $pid) {
            posix_kill($pid, \SIGKILL);
        }
    }

    /**
     * @return list<string>|null
     */
    private function fields(int $pid): ?array
    {
        $stat = ProcFileReader::read('/proc/' . $pid . '/stat');
        $fields = $stat === null ? null : ProcStatParser::splitFields($stat);

        return $fields === null || ($fields[0] ?? 'Z') === 'Z' ? null : $fields;
    }
}

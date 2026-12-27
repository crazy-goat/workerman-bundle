<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Handover;

use CrazyGoat\WorkermanBundle\Exception\ZeroDowntimeRestartException;
use CrazyGoat\WorkermanBundle\MasterFingerprint;
use CrazyGoat\WorkermanBundle\ProcessInspector;
use CrazyGoat\WorkermanBundle\Util\Wait;
use CrazyGoat\WorkermanBundle\Worker\StartReport;

/**
 * @internal
 */
final class ZeroDowntimeRestart
{
    private string $buffer = '';

    private ?HandoverState $successor = null;

    private bool $interrupted = false;

    /** @var array<string, array<string, true>> */
    private array $slots = ['booted' => [], 'listening' => []];

    public function __construct(
        private readonly ProcessInspector $processInspector,
        private readonly string $pidFile,
        private readonly Predecessor $predecessor,
        private readonly int $readyTimeout,
    ) {
    }

    public static function isRunning(string $pidFile): bool
    {
        $lock = $pidFile === '' || HandoverState::otherUsersCanChange($pidFile) ? false : @fopen(self::lockPath($pidFile), 'r');
        if ($lock === false) {
            return false;
        }

        $free = flock($lock, LOCK_SH | LOCK_NB);
        fclose($lock);

        return !$free;
    }

    private static function lockPath(string $pidFile): string
    {
        return HandoverState::path($pidFile) . '.lock';
    }

    /**
     * @param \Closure(): mixed $startMaster
     * @throws ZeroDowntimeRestartException
     */
    public function run(\Closure $startMaster): void
    {
        $mask = umask(0077);
        $lock = @fopen(self::lockPath($this->pidFile), 'c');
        umask($mask);
        @chmod(self::lockPath($this->pidFile), 0600);
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new ZeroDowntimeRestartException('Another zero-downtime restart is running, or its lock file cannot be opened.' . $this->oldServer());
        }

        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        if ($pair === false) {
            throw new ZeroDowntimeRestartException('Cannot create a socket pair.' . $this->oldServer());
        }
        [$channel, $successorChannel] = $pair;

        $coordinatorPid = (int) getmypid();
        $child = pcntl_fork();
        if ($child === -1) {
            throw new ZeroDowntimeRestartException('Cannot fork the new master.' . $this->oldServer());
        }

        if ($child === 0) {
            fclose($channel);
            fclose($lock);
            $this->startSuccessor($successorChannel, $coordinatorPid, $startMaster);
        }

        fclose($successorChannel);
        stream_set_blocking($channel, false);
        $handlers = $this->catchInterrupts();

        try {
            $deadline = microtime(true) + $this->readyTimeout;
            $this->waitFor($channel, 'booted', $deadline);
            stream_socket_shutdown($channel, \STREAM_SHUT_WR);
            $this->waitFor($channel, 'listening', $deadline);
            $this->commit();
        } catch (ZeroDowntimeRestartException $e) {
            $this->killSuccessor($child);

            pcntl_signal_dispatch();
            $reason = $this->interrupted ? 'The restart was interrupted.' : $e->getMessage();

            throw new ZeroDowntimeRestartException($reason . $this->oldServer(), 0, $e);
        } finally {
            foreach ($handlers as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }

            pcntl_waitpid($child, $status, \WNOHANG);
        }

        $this->stopPredecessor();
        flock($lock, LOCK_UN);
    }

    /**
     * @return array<int, callable|int>
     */
    private function catchInterrupts(): array
    {
        $previous = [];
        foreach ([\SIGINT, \SIGTERM] as $signal) {
            $previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, function (): void {
                $this->interrupted = true;
            });
        }

        return $previous;
    }

    /**
     * @throws ZeroDowntimeRestartException
     */
    private function assertNotInterrupted(): void
    {
        pcntl_signal_dispatch();
        if ($this->interrupted) {
            throw new ZeroDowntimeRestartException('The restart was interrupted.');
        }
    }

    private function oldServer(): string
    {
        if ($this->predecessor->isMasterAlive()) {
            return ' The old server keeps running.';
        }

        return $this->predecessor->workerPids() === []
            ? ' The old server was stopped during the restart.'
            : ' The old master was killed during the restart, but its workers still run: kill them by hand: ps -ef | grep \'WorkerMan: worker process\', then kill.';
    }

    /**
     * @param resource $channel
     * @param \Closure(): mixed $startMaster
     */
    private function startSuccessor(mixed $channel, int $coordinatorPid, \Closure $startMaster): never
    {
        Handover::becomeSuccessor($channel, $this->predecessor, $coordinatorPid);
        try {
            $startMaster();
        } catch (\Throwable $e) {
            Handover::report('fail ' . StartReport::describe($e));
        }

        exit(1);
    }

    /**
     * @param resource $channel
     * @throws ZeroDowntimeRestartException
     */
    private function waitFor(mixed $channel, string $step, float $deadline): void
    {
        while (!$this->successor instanceof HandoverState || \count($this->slots[$step]) < $this->successor->slots) {
            $this->assertNotInterrupted();
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw new ZeroDowntimeRestartException(sprintf(
                    'The new server was not ready after %d seconds (%d of %s HTTP workers %s). See the log file.',
                    $this->readyTimeout,
                    \count($this->slots[$step]),
                    $this->successor->slots ?? '?',
                    $step,
                ));
            }

            $read = [$channel];
            $write = $except = null;
            if (!@stream_select($read, $write, $except, 0, (int) min(100_000, $left * 1_000_000))) {
                continue;
            }

            $chunk = fread($channel, 8192);
            if (($chunk === '' || $chunk === false) && feof($channel)) {
                throw new ZeroDowntimeRestartException('The new server ended before it was ready. See the output above and the log file.');
            }

            $this->read((string) $chunk);
        }
    }

    /**
     * @throws ZeroDowntimeRestartException
     */
    private function read(string $chunk): void
    {
        $lines = explode("\n", $this->buffer . $chunk);
        $this->buffer = array_pop($lines);
        foreach ($lines as $line) {
            [$type, $value] = explode(' ', $line, 2) + [1 => ''];
            if ($type === 'fail') {
                throw new ZeroDowntimeRestartException(sprintf('The new server failed to start: %s.', rtrim($value, '.')));
            }

            if ($type === 'master') {
                $this->successor ??= $this->verifiedSuccessor($value);
            } elseif (isset($this->slots[$type])) {
                $this->slots[$type][$value] = true;
            }
        }
    }

    /**
     * @throws ZeroDowntimeRestartException
     */
    private function verifiedSuccessor(string $json): HandoverState
    {
        $state = HandoverState::fromJson($json);
        if (!$state instanceof HandoverState || !Predecessor::isMasterProcess($state->pid) || posix_getpgid($state->pid) !== $state->processGroup) {
            throw new ZeroDowntimeRestartException('The new server named a process that is not its master.');
        }

        return $state;
    }

    /**
     * @throws ZeroDowntimeRestartException
     */
    private function commit(): void
    {
        $successor = $this->successor;
        if (!$successor instanceof HandoverState || !$this->processInspector->isProcessAlive($successor->pid)) {
            throw new ZeroDowntimeRestartException('The new server ended before the switch.');
        }

        $this->assertNotInterrupted();
        clearstatcache(true);
        if (!$this->predecessor->isMasterAlive() || (int) @file_get_contents($this->pidFile) !== $this->predecessor->state->pid) {
            throw new ZeroDowntimeRestartException('The switch is cancelled and the new server is stopped.');
        }

        $this->publish($successor);
    }

    private function publish(HandoverState $master): void
    {
        (new MasterFingerprint($master->pid, $master->startTime, posix_getuid()))->writeTo($this->pidFile . '.fingerprint');
        $master->writeTo($this->pidFile);
        file_put_contents($this->pidFile, (string) $master->pid);
    }

    /**
     * @throws ZeroDowntimeRestartException
     */
    private function stopPredecessor(): void
    {
        $successor = $this->successor->pid ?? 0;
        if (!$this->processInspector->isProcessAlive($successor) && $this->predecessor->isMasterAlive()) {
            $this->publish($this->predecessor->state);
            $this->killGroup($this->successor->processGroup ?? 0);

            throw new ZeroDowntimeRestartException('The new master died at the switch.' . $this->oldServer());
        }

        posix_kill($this->predecessor->state->pid, \SIGURG);

        if (!Wait::until($this->predecessor->isGone(...), $this->predecessor->state->gracefulStopTimeout + 10)) {
            throw new ZeroDowntimeRestartException(sprintf('The new server runs, but the old one (master PID %d) did not stop. Stop it by hand.', $this->predecessor->state->pid));
        }

        if (!$this->processInspector->isProcessAlive($successor)) {
            throw new ZeroDowntimeRestartException(sprintf(
                'The new master (PID %d) died after the switch, and no master runs now. Its workers can still run: kill the process group %d, then use "start".',
                $successor,
                $this->successor->processGroup ?? 0,
            ));
        }
    }

    private function killGroup(int $group): void
    {
        if ($group > 1 && $group !== posix_getpgrp()) {
            posix_kill(-$group, \SIGKILL);
            Wait::until(static fn(): bool => !posix_kill(-$group, 0), 5);
        }
    }

    private function killSuccessor(int $child): void
    {
        $this->killGroup($this->successor->processGroup ?? 0);
        posix_kill($child, \SIGKILL);
        pcntl_waitpid($child, $status);
    }
}

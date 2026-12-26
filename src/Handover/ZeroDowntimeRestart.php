<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Handover;

use CrazyGoat\WorkermanBundle\Exception\ZeroDowntimeRestartException;
use CrazyGoat\WorkermanBundle\MasterFingerprint;
use CrazyGoat\WorkermanBundle\ProcessInspector;
use CrazyGoat\WorkermanBundle\Util\Wait;

/**
 * @internal
 */
final class ZeroDowntimeRestart
{
    private const KEPT = ' The old server keeps running.';

    private string $buffer = '';

    private ?HandoverState $successor = null;

    /** @var array<string, array<string, true>> */
    private array $slots = ['booted' => [], 'listening' => []];

    public function __construct(
        private readonly ProcessInspector $processInspector,
        private readonly string $pidFile,
        private readonly HandoverState $predecessor,
        private readonly int $readyTimeout,
    ) {
    }

    /**
     * @param \Closure(): mixed $startMaster
     * @throws ZeroDowntimeRestartException
     */
    public function run(\Closure $startMaster): void
    {
        $lock = @fopen(HandoverState::path($this->pidFile) . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new ZeroDowntimeRestartException('Another zero-downtime restart is running, or its lock file cannot be opened.' . self::KEPT);
        }

        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0);
        if ($pair === false) {
            throw new ZeroDowntimeRestartException('Cannot create a socket pair.' . self::KEPT);
        }
        [$channel, $successorChannel] = $pair;

        $coordinatorPid = (int) getmypid();
        $child = pcntl_fork();
        if ($child === -1) {
            throw new ZeroDowntimeRestartException('Cannot fork the new master.' . self::KEPT);
        }

        if ($child === 0) {
            fclose($channel);
            fclose($lock);
            $this->startSuccessor($successorChannel, $coordinatorPid, $startMaster);
        }

        fclose($successorChannel);
        stream_set_blocking($channel, false);

        try {
            $deadline = microtime(true) + $this->readyTimeout;
            $this->waitFor($channel, 'booted', $deadline);
            stream_socket_shutdown($channel, \STREAM_SHUT_WR);
            $this->waitFor($channel, 'listening', $deadline);
            $this->commit();
        } catch (ZeroDowntimeRestartException $e) {
            $this->killSuccessor($child);

            throw $e;
        } finally {
            pcntl_waitpid($child, $status, \WNOHANG);
        }

        $this->stopPredecessor();
        flock($lock, LOCK_UN);
    }

    /**
     * @param resource $channel
     * @param \Closure(): mixed $startMaster
     */
    private function startSuccessor(mixed $channel, int $coordinatorPid, \Closure $startMaster): never
    {
        Handover::becomeSuccessor($channel, $this->predecessor->pid, $this->predecessor->startTime, $coordinatorPid);
        try {
            $startMaster();
        } catch (\Throwable $e) {
            Handover::report(sprintf('fail %s: %s', $e::class, $e->getMessage()));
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
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw new ZeroDowntimeRestartException(sprintf(
                    'The new server was not ready after %d seconds (%d of %s HTTP workers %s). See the log file.',
                    $this->readyTimeout,
                    \count($this->slots[$step]),
                    $this->successor->slots ?? '?',
                    $step,
                ) . self::KEPT);
            }

            $read = [$channel];
            $write = $except = null;
            if (!@stream_select($read, $write, $except, 0, (int) min(100_000, $left * 1_000_000))) {
                continue;
            }

            $chunk = fread($channel, 8192);
            if (($chunk === '' || $chunk === false) && feof($channel)) {
                throw new ZeroDowntimeRestartException('The new server ended before it was ready. See the output above and the log file.' . self::KEPT);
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
                throw new ZeroDowntimeRestartException(sprintf('The new server failed to start: %s.', rtrim($value, '.')) . self::KEPT);
            }

            if ($type === 'master') {
                $this->successor = HandoverState::fromJson($value);
            } elseif (isset($this->slots[$type])) {
                $this->slots[$type][$value] = true;
            }
        }
    }

    /**
     * @throws ZeroDowntimeRestartException
     */
    private function commit(): void
    {
        $successor = $this->successor;
        if (!$successor instanceof HandoverState || !$this->processInspector->isProcessAlive($successor->pid)) {
            throw new ZeroDowntimeRestartException('The new server ended before the switch.' . self::KEPT);
        }

        clearstatcache(true);
        if (!is_file($this->pidFile)) {
            throw new ZeroDowntimeRestartException('The old server was stopped during the restart, so the new one is stopped too.');
        }

        (new MasterFingerprint($successor->pid, $successor->startTime, posix_getuid()))->writeTo($this->pidFile . '.fingerprint');
        file_put_contents(HandoverState::path($this->pidFile), $successor->toJson());
        file_put_contents($this->pidFile, (string) $successor->pid);
    }

    /**
     * @throws ZeroDowntimeRestartException
     */
    private function stopPredecessor(): void
    {
        $pid = $this->predecessor->pid;
        posix_kill($pid, \SIGURG);

        if (!Wait::until(fn(): bool => !$this->processInspector->isProcessAlive($pid), $this->predecessor->gracefulStopTimeout + 5)) {
            throw new ZeroDowntimeRestartException(sprintf('The new server runs, but the old master (PID %d) did not stop. Stop it by hand.', $pid));
        }
    }

    private function killSuccessor(int $child): void
    {
        $group = $this->successor->processGroup ?? 0;
        if ($group > 1 && $group !== posix_getpgrp()) {
            posix_kill(-$group, \SIGKILL);
            Wait::until(static fn(): bool => !posix_kill(-$group, 0), 5);
        }

        posix_kill($child, \SIGKILL);
        pcntl_waitpid($child, $status);
    }
}

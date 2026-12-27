<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\TestCase;

final class SchedulerWorkerSigchldTest extends TestCase
{
    private const RUNNER_SCRIPT = __DIR__ . '/Fixtures/sigchld_test_runner.php';

    public function testSigchldHandlerDetectsNonZeroExitCode(): void
    {
        $this->runIsolatedTest('nonzero_exit');
    }

    public function testSigchldHandlerIgnoresZeroExitCode(): void
    {
        $this->runIsolatedTest('zero_exit');
    }

    public function testSigchldHandlerDetectsSignalKilledChild(): void
    {
        $this->runIsolatedTest('signal_kill');
    }

    public function testSigchldHandlerSilencesSigkillOnGrpcHosts(): void
    {
        $this->runIsolatedTest('sigkill_normal_when_grpc');
    }

    public function testSigchldHandlerWarnsOnSigkillWithoutGrpc(): void
    {
        $this->runIsolatedTest('sigkill_warns_without_grpc');
    }

    public function testSigchldHandlerReapsMultipleChildren(): void
    {
        $this->runIsolatedTest('multiple_children');
    }

    public function testSchedulerWorkerUsesCorrectSignalPattern(): void
    {
        $this->runIsolatedTest('scheduler_worker_handler');
    }

    public function testSchedulerWorkerLogsExceptionsInChildProcess(): void
    {
        $this->runIsolatedTest('scheduler_worker_exception_logging');
    }

    public function testSchedulerWorkerChildSkipsPhpShutdown(): void
    {
        if (!function_exists('pcntl_exec')) {
            $this->markTestSkipped('pcntl_exec is unavailable; the task child uses the SIGKILL fallback');
        }

        $this->runIsolatedTest('scheduler_worker_child_skips_shutdown');
    }

    private function runIsolatedTest(string $testName): void
    {
        $this->assertFileExists(self::RUNNER_SCRIPT, 'Test runner script must exist');

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open(
            [
                ...IsolatedPhp::command(),
                self::RUNNER_SCRIPT,
                $testName,
            ],
            $descriptors,
            $pipes,
        );

        $this->assertIsResource($process, 'Failed to start isolated test process');

        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $status = proc_get_status($process);
        while ($status['running']) {
            usleep(10_000);
            $status = proc_get_status($process);
        }

        $exitCode = proc_close($process);

        if ($status['signaled']) {
            $this->fail(sprintf(
                "Isolated test '%s' was killed by signal %d:\nstdout: %s\nstderr: %s",
                $testName,
                $status['termsig'],
                $stdout,
                $stderr,
            ));
        }

        $this->assertSame(
            0,
            $status['exitcode'] >= 0 ? $status['exitcode'] : $exitCode,
            sprintf(
                "Isolated test '%s' failed (exit code %d):\nstdout: %s\nstderr: %s",
                $testName,
                $status['exitcode'] >= 0 ? $status['exitcode'] : $exitCode,
                $stdout,
                $stderr,
            ),
        );

        $this->assertStringContainsString('PASS', $stdout);
    }
}

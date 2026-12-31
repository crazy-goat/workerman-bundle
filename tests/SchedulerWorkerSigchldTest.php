<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\AssertionFailedError;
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

    public function testAnIsolatedTestThatASignalKillsFailsWithTheSignal(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage("Isolated test 'killed' was killed by signal 15");

        $this->assertIsolatedRunPasses('killed', [...IsolatedPhp::command(), '-r', 'posix_kill(posix_getpid(), 15);']);
    }

    public function testAnIsolatedTestThatFailsReportsItsExitCode(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage("Isolated test 'failed' failed (exit code 3)");

        $this->assertIsolatedRunPasses('failed', [...IsolatedPhp::command(), '-r', 'exit(3);']);
    }

    private function runIsolatedTest(string $testName): void
    {
        $this->assertFileExists(self::RUNNER_SCRIPT, 'Test runner script must exist');

        $this->assertIsolatedRunPasses($testName, [...IsolatedPhp::command(), self::RUNNER_SCRIPT, $testName]);
    }

    /**
     * @param list<string> $command
     */
    private function assertIsolatedRunPasses(string $testName, array $command): void
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open(
            $command,
            $descriptors,
            $pipes,
        );

        $this->assertIsResource($process, 'Failed to start isolated test process');

        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $status = ['running' => true, 'signaled' => false, 'termsig' => 0, 'exitcode' => -1];
        $ended = Wait::until(static function () use ($process, &$status): bool {
            $status = proc_get_status($process);

            return !$status['running'];
        }, 10);
        proc_close($process);
        $output = sprintf("stdout: %s\nstderr: %s", $stdout, $stderr);

        $this->assertTrue($ended, sprintf("Isolated test '%s' did not end:\n%s", $testName, $output));
        $this->assertFalse($status['signaled'], sprintf("Isolated test '%s' was killed by signal %d:\n%s", $testName, $status['termsig'], $output));
        $this->assertSame(0, $status['exitcode'], sprintf("Isolated test '%s' failed (exit code %d):\n%s", $testName, $status['exitcode'], $output));
        $this->assertStringContainsString('PASS', $stdout);
    }
}

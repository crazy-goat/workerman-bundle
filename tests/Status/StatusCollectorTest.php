<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Status;

use CrazyGoat\WorkermanBundle\ConfigLoader;
use CrazyGoat\WorkermanBundle\Exception\ServerNotRunningException;
use CrazyGoat\WorkermanBundle\ProcessInspector;
use CrazyGoat\WorkermanBundle\Status\StatusCollector;
use CrazyGoat\WorkermanBundle\Status\StatusReport;
use CrazyGoat\WorkermanBundle\Status\StatusState;
use CrazyGoat\WorkermanBundle\StatusFileReader;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class StatusCollectorTest extends TestCase
{
    private string $dir = '';

    /** @var resource|null */
    private $master;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/wmb922-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/run', 0700, true);
    }

    protected function tearDown(): void
    {
        if (\is_resource($this->master)) {
            proc_terminate($this->master, \SIGKILL);
            proc_close($this->master);
        }
        @chmod($this->dir . '/run', 0700);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testWaitsForWorkersThatWriteLate(): void
    {
        $pid = $this->startMaster(100);
        $report = $this->collector(30)->collect(static fn(): int => $pid);

        self::assertSame(StatusState::Running, $report->state);
        self::assertSame(['answered' => 3, 'not_answered' => 1], $this->answers($report, 3));
    }

    public function testWorkersWithoutAnAnswerInTimeStayInTheResult(): void
    {
        $pid = $this->startMaster(60000);
        $report = $this->collector(1)->collect(static fn(): int => $pid);

        self::assertSame(StatusState::Running, $report->state);
        self::assertSame(['answered' => 0, 'not_answered' => 4], $this->answers($report, 0));
    }

    public function testAMasterThatDoesNotAnswerIsAnError(): void
    {
        $pid = $this->startMaster(0, '/dev/null');
        $report = $this->collector(1)->collect(static fn(): int => $pid);

        self::assertSame(StatusState::Error, $report->state);
        self::assertStringContainsString('did not answer', $report->toJson());
    }

    public function testNoPidFileMeansNotRunning(): void
    {
        $report = $this->collector(1)->collect($this->notRunning(...));

        self::assertSame(StatusState::NotRunning, $report->state);
        self::assertSame(3, $report->state->exitCode());
    }

    public function testAMasterOfAnotherUserIsAnError(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root can signal each process.');
        }
        file_put_contents($this->dir . '/run/workerman.pid', '1');

        $report = $this->collector(1)->collect($this->notRunning(...));

        self::assertSame(StatusState::Error, $report->state);
        self::assertSame(1, $report->state->exitCode());
        self::assertStringContainsString('Permission denied', $report->toJson());
    }

    public function testAHiddenPidFileIsAnError(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root can read each file.');
        }
        file_put_contents($this->dir . '/run/workerman.pid', '1');
        chmod($this->dir . '/run', 0000);

        $report = $this->collector(1)->collect($this->notRunning(...));

        self::assertSame(StatusState::Error, $report->state);
        self::assertStringContainsString('Permission denied for the pid file', $report->toJson());
    }

    public function testAnUnexpectedFailureIsStillAReport(): void
    {
        $report = $this->collector(1)->collect(static fn(): int => throw new \RuntimeException('broken'));

        self::assertSame(StatusState::Error, $report->state);
        self::assertStringContainsString('broken', $report->toJson());
    }

    private function notRunning(): never
    {
        throw ServerNotRunningException::noPidFile();
    }

    private function collector(int $timeout): StatusCollector
    {
        $configLoader = new ConfigLoader(projectDir: $this->dir, cacheDir: $this->dir, isDebug: false);
        $configLoader->setWorkermanConfig([
            'pid_file' => $this->dir . '/run/workerman.pid',
            'status_timeout' => $timeout,
        ]);

        return new StatusCollector($configLoader, new StatusFileReader($configLoader), new ProcessInspector());
    }

    /**
     * @return array{answered: int, not_answered: int}
     */
    private function answers(StatusReport $report, int $expectedRows): array
    {
        /** @var array{summary: array{answered: int, not_answered: int}, workers: list<array{answered: bool}>} $document */
        $document = json_decode($report->toJson(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertCount($expectedRows, array_filter(array_column($document['workers'], 'answered')));

        return ['answered' => $document['summary']['answered'], 'not_answered' => $document['summary']['not_answered']];
    }

    private function startMaster(int $answerAfterMs, ?string $statusFile = null): int
    {
        $process = proc_open(
            [
                \PHP_BINARY,
                __DIR__ . '/../Fixtures/status_master.php',
                $statusFile ?? $this->dir . '/run/workerman.status',
                __DIR__ . '/../data/status.txt',
                (string) $answerAfterMs,
            ],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->master = $process;
        self::assertSame("ready\n", fgets($pipes[1]));

        return proc_get_status($process)['pid'];
    }
}

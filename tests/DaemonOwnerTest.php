<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class DaemonOwnerTest extends TestCase
{
    use RequiresLiveServer;

    private string $log;

    protected function setUp(): void
    {
        $this->log = \sys_get_temp_dir() . '/wmb_daemon_owner_' . \bin2hex(\random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (\is_file($this->log)) {
            \unlink($this->log);
        }
    }

    public function testOnlyTheOwnerStopsTheDaemon(): void
    {
        $process = $this->runScenario('children');

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        self::assertSame(
            ['forked child ended', 'child did not claim', 'owner ends', 'daemon stopped'],
            $this->logLines(),
        );
    }

    /**
     * @return iterable<string, array{string, int, list<string>}>
     */
    public static function signals(): iterable
    {
        foreach (['SIGINT' => 2, 'SIGTERM' => 15] as $name => $signal) {
            yield $name => ['signal', $signal, ['daemon stopped']];
            yield $name . ' in an end-to-end test' => [
                'signal-in-end-to-end-test',
                $signal,
                ['test server stopped', 'daemon stopped'],
            ];
        }
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('signals')]
    public function testSignalStopsTheDaemonAndEndsTheProcess(string $scenario, int $signal, array $expected): void
    {
        $process = $this->runScenario($scenario, (string) $signal);

        self::assertTrue($process->hasBeenSignaled(), $process->getErrorOutput() . $process->getOutput());
        self::assertSame($signal, $process->getTermSignal());
        self::assertSame($expected, $this->logLines());
    }

    #[RunInSeparateProcess]
    public function testInASeparateProcess(): void
    {
        $this->expectNotToPerformAssertions();
    }

    #[Depends('testInASeparateProcess')]
    public function testSharedDaemonStillRunsAfterATestInASeparateProcess(): void
    {
        $socket = @\fsockopen(TestPorts::connectHost(), TestPorts::http(), $errorCode, $errorMessage, 2);
        if ($socket === false) {
            self::failLiveServer('The shared test daemon does not listen: ' . $errorMessage);
        }

        \fclose($socket);
        $this->addToAssertionCount(1);
    }

    private function runScenario(string $scenario, string ...$arguments): Process
    {
        $process = new Process([
            PHP_BINARY,
            __DIR__ . '/Fixtures/daemon_owner_runner.php',
            $scenario,
            $this->log,
            ...$arguments,
        ]);
        $process->setTimeout(30);
        try {
            $process->run();
        } catch (\Symfony\Component\Process\Exception\ProcessSignaledException) {
        }

        return $process;
    }

    /**
     * @return list<string>
     */
    private function logLines(): array
    {
        return \is_file($this->log) ? \file($this->log, FILE_IGNORE_NEW_LINES) ?: [] : [];
    }
}

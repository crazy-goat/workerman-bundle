<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Parallel;

final class Job
{
    private const TIME_LIMIT_SECONDS = 600;

    /** @var resource */
    private $process;

    private readonly float $start;

    private float $seconds = 0.0;

    private int $exitCode = -1;

    /**
     * @param array<string, string> $environment
     */
    public function __construct(
        private readonly int $number,
        public readonly Chunk $chunk,
        private readonly string $directory,
        array $environment,
        bool $coverage,
    ) {
        $command = [
            \PHP_BINARY, '-d', 'phar.readonly=0', 'vendor/bin/phpunit', '--colors=never', '--log-junit', $this->junitFile(),
            ...($coverage ? ['--coverage-php', $directory . '/var/main-' . $number . '.cov'] : ['--no-coverage']),
            ...$chunk->arguments(),
        ];
        $log = fopen($this->logFile(), 'w');
        if ($log === false) {
            throw new \RuntimeException('Cannot write ' . $this->logFile());
        }
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log], $pipes, $directory, $environment + getenv());
        if ($process === false) {
            throw new \RuntimeException('Cannot start PHPUnit for ' . $chunk->label());
        }
        fclose($log);
        $this->process = $process;
        $this->start = microtime(true);
    }

    public function isFinished(): bool
    {
        $this->seconds = microtime(true) - $this->start;
        $status = proc_get_status($this->process);
        if ($status['running'] && $this->seconds < self::TIME_LIMIT_SECONDS) {
            return false;
        }
        if ($status['running']) {
            $this->kill();
            $this->exitCode = 124;
        } else {
            $this->exitCode = $status['exitcode'];
        }

        return true;
    }

    public function kill(): void
    {
        proc_terminate($this->process, \SIGKILL);
    }

    public function report(): void
    {
        printf("%s %6.1f s  %s\n", $this->hasPassed() ? 'ok  ' : 'FAIL', $this->seconds, $this->chunk->label());
        if (!$this->hasPassed()) {
            printf("exit code %d\n%s\n", $this->exitCode, (string) file_get_contents($this->logFile()));
        }
    }

    public function hasPassed(): bool
    {
        return $this->exitCode === 0 && is_file($this->junitFile());
    }

    public function junitFile(): string
    {
        return $this->directory . '/var/junit-' . $this->number . '.xml';
    }

    private function logFile(): string
    {
        return $this->directory . '/var/phpunit-' . $this->number . '.log';
    }
}

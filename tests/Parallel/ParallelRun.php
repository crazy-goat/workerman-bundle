<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Parallel;

use CrazyGoat\WorkermanBundle\Test\App\DaemonOwner;
use CrazyGoat\WorkermanBundle\Test\App\TestPorts;

final class ParallelRun
{
    public const DEFAULT_WORKERS = 8;

    private const FIRST_PORT = 21000;

    private const FIRST_FREE_PORT = 11000;

    private const FREE_PORTS_PER_SLOT = 1000;

    private const FREE_PORT_SLOTS = 10;

    private const PORT_RANGES = 100;

    private const PORTS_PER_RANGE = 100;

    private readonly string $base;

    /** @var array<int, Job> */
    private array $running = [];

    /** @var list<Job> */
    private array $finished = [];

    public function __construct(
        private readonly string $projectDir,
        private readonly int $workers,
        private readonly bool $withoutE2e,
        private readonly bool $coverage,
        private readonly int $shard = 1,
        private readonly int $shards = 1,
    ) {
        $this->base = $projectDir . '/var/parallel';
    }

    public function run(): int
    {
        $start = hrtime(true);
        $queue = (new TestPlan($this->projectDir . '/tests', $this->withoutE2e))->shard($this->shard, $this->shards);
        $this->stopOnSignal();

        try {
            $this->prepare();
            printf("%d chunks, %d workers, ready after %.1f s\n", \count($queue), $this->workers, (hrtime(true) - $start) / 1e9);
            $this->work($queue);
        } finally {
            foreach ($this->running as $job) {
                $job->kill();
            }
            $this->daemons('stop');
            $this->stopServersOfTests();
            $this->removeTemporaryDirectories();
        }

        return (new RunReport($this->projectDir, $this->finished))->finish(
            $this->coverage ? $this->slots() : [],
            (hrtime(true) - $start) / 1e9,
        );
    }

    /**
     * @param list<Chunk> $queue
     */
    private function work(array $queue): void
    {
        $next = 0;
        do {
            foreach (array_keys($this->slots()) as $slot) {
                if (isset($this->running[$slot]) && $this->running[$slot]->isFinished()) {
                    $job = $this->running[$slot];
                    unset($this->running[$slot]);
                    $this->finished[] = $job;
                    $job->report();
                }
                if (!isset($this->running[$slot]) && isset($queue[$next]) && $this->mayStart($queue[$next])) {
                    $this->running[$slot] = new Job($next, $queue[$next], $this->slots()[$slot], $this->environment($slot), $this->coverage);
                    ++$next;
                }
            }
            usleep(20_000);
        } while ($this->running !== [] || isset($queue[$next]));
    }

    private function mayStart(Chunk $chunk): bool
    {
        return !$chunk->alone || $this->running === [];
    }

    private function stopOnSignal(): void
    {
        if (!\extension_loaded('pcntl')) {
            return;
        }

        pcntl_async_signals(true);
        foreach ([\SIGINT, \SIGTERM] as $signal) {
            pcntl_signal($signal, static function (int $signal): never {
                pcntl_signal($signal, \SIG_IGN);

                throw new \RuntimeException('Stopped by signal ' . $signal);
            });
        }
    }

    private function prepare(): void
    {
        $this->daemons('stop');
        $this->shell(sprintf('rm -rf %s', escapeshellarg($this->base)));
        $this->removeTemporaryDirectories();
        $commands = [];
        foreach ($this->slots() as $slot => $directory) {
            mkdir($this->temporaryDirectory($slot), 0700);
            mkdir($directory . '/var', 0700, true);
            $commands[] = sprintf(
                'tar -C %s --exclude=./var --exclude=./.phpunit.cache -cf - . | tar -C %s -xf -',
                escapeshellarg($this->projectDir),
                escapeshellarg($directory),
            );
        }
        $this->all($commands);
        if ($this->coverage) {
            $this->all(array_map(
                fn(int $slot): string => $this->inSlot($slot, 'php vendor/bin/phpunit --warm-coverage-cache > var/warm.log 2>&1'),
                array_keys($this->slots()),
            ));
        }
        $this->daemons('start -d');
        $this->all(array_map(
            fn(int $slot): string => $this->inSlot($slot, 'php bin/wait-for-test-ports.php'),
            array_keys($this->slots()),
        ));
    }

    private function temporaryDirectory(int $slot): string
    {
        return sprintf('%s/w%05x-%d', rtrim((string) realpath(sys_get_temp_dir()), '/'), crc32($this->projectDir) & 0xFFFFF, $slot);
    }

    private function stopServersOfTests(): void
    {
        $this->shell('pkill -INT -f ' . escapeshellarg(preg_quote($this->projectDir) . '/[v]ar/parallel/') . ' || true');
    }

    private function removeTemporaryDirectories(): void
    {
        $this->shell('rm -rf ' . implode(' ', array_map(
            fn(int $slot): string => escapeshellarg($this->temporaryDirectory($slot)),
            array_keys($this->slots()),
        )));
    }

    private function daemons(string $command): void
    {
        $slots = array_keys(array_filter($this->slots(), static fn(string $directory): bool => is_file($directory . '/tests/App/index.php')));
        $this->all(array_map(
            fn(int $slot): string => $this->inSlot($slot, 'php tests/App/index.php ' . $command . ' > var/daemon.log 2>&1'),
            $slots,
        ), $command !== 'stop');
    }

    private function inSlot(int $slot, string $command): string
    {
        $variables = '';
        foreach ($this->environment($slot) as $name => $value) {
            $variables .= $name . '=' . escapeshellarg($value) . ' ';
        }

        return sprintf('cd %s && env %s %s', escapeshellarg($this->slots()[$slot]), $variables, $command);
    }

    /**
     * @return array<string, string>
     */
    private function environment(int $slot): array
    {
        $port = self::FIRST_PORT + crc32($this->projectDir) % self::PORT_RANGES * self::PORTS_PER_RANGE + 3 * $slot;
        $environment = [
            TestPorts::ENV_HTTP => (string) $port,
            TestPorts::ENV_SECOND => (string) ($port + 1),
            TestPorts::ENV_THIRD => (string) ($port + 2),
            TestPorts::ENV_FREE => (string) (self::FIRST_FREE_PORT + self::FREE_PORTS_PER_SLOT * ($slot % self::FREE_PORT_SLOTS)),
            DaemonOwner::ENV => (string) getmypid(),
            'TMPDIR' => $this->temporaryDirectory($slot),
        ];
        if ($this->coverage) {
            $environment['WMB_SUBPROCESS_COVERAGE_DIR'] = $this->slots()[$slot] . '/var/coverage-subprocess';
        }

        return $environment;
    }

    /**
     * @return array<int, string>
     */
    private function slots(): array
    {
        return array_map(fn(int $slot): string => $this->base . '/' . $slot, range(0, $this->workers - 1));
    }

    /**
     * @param list<string> $commands
     */
    private function all(array $commands, bool $mustSucceed = true): void
    {
        $processes = [];
        foreach ($commands as $command) {
            $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
            if ($process === false) {
                throw new \RuntimeException('Cannot run: ' . $command);
            }
            $processes[$command] = $process;
        }
        foreach ($processes as $command => $process) {
            if (proc_close($process) !== 0 && $mustSucceed) {
                throw new \RuntimeException('Failed: ' . $command);
            }
        }
    }

    private function shell(string $command): void
    {
        $this->all([$command]);
    }
}

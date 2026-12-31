<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Parallel;

final readonly class RunReport
{
    private const SLOWEST_TESTS = 25;

    /**
     * @param list<Job> $jobs
     */
    public function __construct(private string $projectDir, private array $jobs)
    {
    }

    /**
     * @param array<int, string> $coverageDirectories
     */
    public function finish(array $coverageDirectories, float $seconds): int
    {
        $tests = 0;
        $skipped = 0;
        $times = [];
        $cases = [];
        foreach ($this->jobs as $job) {
            $xml = is_file($job->junitFile()) ? simplexml_load_file($job->junitFile()) : false;
            foreach ($xml === false ? [] : ($xml->xpath('//testcase') ?: []) as $case) {
                ++$tests;
                $skipped += \count($case->skipped);
                $file = str_replace('\\', '/', substr((string) $case['class'], \strlen('CrazyGoat\WorkermanBundle\Test\\'))) . '.php';
                $times[$file] = ($times[$file] ?? 0.0) + (float) $case['time'];
                $cases[basename($file, '.php') . '::' . $case['name']] = (float) $case['time'];
            }
        }
        arsort($times);
        arsort($cases);
        echo "Slowest tests:\n";
        foreach (\array_slice($cases, 0, self::SLOWEST_TESTS) as $name => $time) {
            printf("%6.1f s  %s\n", $time, $name);
        }
        file_put_contents($this->projectDir . '/var/test-times.json', json_encode($times, \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR));
        $failed = \count(array_filter($this->jobs, static fn(Job $job): bool => !$job->hasPassed()));
        $expected = $this->expectedTests();
        printf("%d of %d tests, %d skipped, %d of %d chunks failed, %.1f s\n", $tests, $expected, $skipped, $failed, \count($this->jobs), $seconds);
        if ($coverageDirectories !== []) {
            (new CoverageMerge($this->projectDir))->merge($coverageDirectories);
        }

        return $failed === 0 && $tests === $expected ? 0 : 1;
    }

    private function expectedTests(): int
    {
        exec(sprintf(
            'cd %s && %s vendor/bin/phpunit --list-tests',
            escapeshellarg($this->projectDir),
            escapeshellarg(\PHP_BINARY),
        ), $lines);
        $wanted = [];
        foreach ($this->jobs as $job) {
            foreach ($job->chunk->files as $file) {
                foreach ($job->chunk->methods ?: ['*'] as $method) {
                    $wanted[$file . '::' . $method] = true;
                }
            }
        }

        return \count(array_filter($lines, static function (string $line) use ($wanted): bool {
            if (preg_match('/^ - CrazyGoat\\\\WorkermanBundle\\\\Test\\\\([\w\\\\]+)::(\w+)/', $line, $match) !== 1) {
                return false;
            }
            $file = 'tests/' . str_replace('\\', '/', $match[1]) . '.php::';

            return isset($wanted[$file . '*']) || isset($wanted[$file . $match[2]]);
        }));
    }
}

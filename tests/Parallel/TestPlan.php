<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Parallel;

final readonly class TestPlan
{
    private const SMALL_FILES_PER_CHUNK = 12;

    private const SECONDS_PER_CHUNK = 40;

    public function __construct(private string $testsDir, private bool $withoutE2e)
    {
    }

    /**
     * @return list<Chunk>
     */
    public function shard(int $shard, int $shards): array
    {
        return array_values(array_filter(
            $this->chunks(),
            static fn(int $index): bool => $index % $shards === $shard - 1,
            \ARRAY_FILTER_USE_KEY,
        ));
    }

    /**
     * @return list<Chunk>
     */
    public function chunks(): array
    {
        $slow = $this->slowTests();
        $chunks = [];
        $small = [];
        foreach ($this->files() as $file) {
            $source = (string) file_get_contents($this->testsDir . '/' . $file);
            $e2e = str_contains($source, "\n#[Group('e2e')]\n");
            if ($e2e && $this->withoutE2e) {
                continue;
            }
            if ($e2e || isset($slow[$file])) {
                $chunks = [...$chunks, ...$this->split('tests/' . $file, $source, $slow[$file] ?? 1)];
            } else {
                $small[] = 'tests/' . $file;
            }
        }
        foreach (array_chunk($small, self::SMALL_FILES_PER_CHUNK) as $files) {
            $chunks[] = new Chunk($files, 5);
        }
        usort($chunks, static fn(Chunk $a, Chunk $b): int => $b->seconds <=> $a->seconds);

        return $chunks;
    }

    /**
     * @return list<Chunk>
     */
    private function split(string $file, string $source, int $seconds): array
    {
        preg_match_all('/^    public function (test\w+)\(/m', $source, $matches);
        $parts = min(\count($matches[1]), (int) ceil($seconds / self::SECONDS_PER_CHUNK));
        if ($parts < 2) {
            return [new Chunk([$file], $seconds)];
        }

        $methods = array_fill(0, $parts, []);
        foreach ($matches[1] as $index => $method) {
            $methods[$index % $parts][] = $method;
        }

        return array_map(
            static fn(array $names): Chunk => new Chunk([$file], intdiv($seconds, $parts), $names),
            $methods,
        );
    }

    /**
     * @return array<string, int>
     */
    private function slowTests(): array
    {
        $slow = [];
        foreach (file(__DIR__ . '/slow-tests.txt', \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            [$seconds, $file] = explode(' ', $line, 2);
            $slow[$file] = (int) $seconds;
        }

        return $slow;
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->testsDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), 'Test.php')) {
                $files[] = substr($file->getPathname(), \strlen($this->testsDir) + 1);
            }
        }
        sort($files);

        return $files;
    }
}

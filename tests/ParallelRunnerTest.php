<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\Parallel\Chunk;
use CrazyGoat\WorkermanBundle\Test\Parallel\CoverageMerge;
use CrazyGoat\WorkermanBundle\Test\Parallel\TestPlan;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;
use SebastianBergmann\CodeCoverage\Driver\Driver;
use SebastianBergmann\CodeCoverage\Filter;
use SebastianBergmann\CodeCoverage\Report\PHP;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1394
 */
#[CoversNothing]
final class ParallelRunnerTest extends TestCase
{
    private string $dir = '';

    protected function tearDown(): void
    {
        if ($this->dir !== '') {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    public function testThePlanHoldsEveryTestMethodOnce(): void
    {
        $methods = [];
        foreach ((new TestPlan(__DIR__, false))->chunks() as $chunk) {
            foreach ($chunk->files as $file) {
                foreach ($chunk->methods === [] ? $this->methods($file) : $chunk->methods as $method) {
                    $methods[] = $file . '::' . $method;
                }
            }
        }
        $expected = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if (str_ends_with($file->getFilename(), 'Test.php')) {
                $path = 'tests' . substr($file->getPathname(), \strlen(__DIR__));
                foreach ($this->methods($path) as $method) {
                    $expected[] = $path . '::' . $method;
                }
            }
        }

        sort($methods);
        sort($expected);
        self::assertSame($expected, $methods);
    }

    public function testTestsThatRunAloneAreTheLastChunks(): void
    {
        $chunks = (new TestPlan(__DIR__, false))->chunks();
        $alone = array_values(array_filter($chunks, static fn(Chunk $chunk): bool => $chunk->alone));
        $marked = 0;
        foreach (glob(__DIR__ . '/*Test.php') ?: [] as $file) {
            $marked += substr_count((string) file_get_contents($file), "\n    #[Group('alone')]\n");
        }

        self::assertNotSame([], $alone);
        self::assertSame($alone, \array_slice($chunks, -\count($alone)));
        self::assertCount($marked, array_merge(...array_map(static fn(Chunk $chunk): array => $chunk->methods, $alone)));
    }

    public function testTheShardsHoldEveryChunkOnce(): void
    {
        $plan = new TestPlan(__DIR__, false);
        $label = static fn(Chunk $chunk): string => $chunk->label();
        $all = array_map($label, $plan->chunks());
        $sharded = array_map($label, [...$plan->shard(1, 3), ...$plan->shard(2, 3), ...$plan->shard(3, 3)]);

        sort($all);
        sort($sharded);
        self::assertSame($all, $sharded);
    }

    public function testTheShardsHaveAboutTheSameWork(): void
    {
        $plan = new TestPlan(__DIR__, false);
        $seconds = array_map(
            static fn(int $shard): int => array_sum(array_map(static fn(Chunk $chunk): int => $chunk->seconds, $plan->shard($shard, 3))),
            [1, 2, 3],
        );

        self::assertLessThan(0.05 * max($seconds), max($seconds) - min($seconds));
    }

    #[DataProvider('slowTests')]
    public function testASlowTestDeclaresAllItsTestMethodsItself(string $line): void
    {
        $file = explode(' ', $line)[1];
        $class = __NAMESPACE__ . '\\' . str_replace('/', '\\', substr($file, 0, -4));
        self::assertTrue(class_exists($class));
        $methods = array_values(array_filter(get_class_methods($class), static fn(string $name): bool => str_starts_with($name, 'test')));
        $declared = $this->methods('tests/' . $file);

        sort($methods);
        sort($declared);
        self::assertSame($declared, $methods);
    }

    public function testThePlanStartsWithTheSlowestChunk(): void
    {
        $seconds = array_map(static fn(Chunk $chunk): int => $chunk->seconds, (new TestPlan(__DIR__, false))->chunks());
        $sorted = $seconds;
        rsort($sorted);

        self::assertSame($sorted, $seconds);
    }

    public function testThePlanWithoutEndToEndTestsHasNoFileOfThatGroup(): void
    {
        foreach ((new TestPlan(__DIR__, true))->chunks() as $chunk) {
            foreach ($chunk->files as $file) {
                self::assertStringNotContainsString("\n#[Group('e2e')]\n", (string) file_get_contents(\dirname(__DIR__) . '/' . $file), $file);
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function slowTests(): iterable
    {
        foreach (file(__DIR__ . '/Parallel/slow-tests.txt', \FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            yield $line => [$line];
        }
    }

    #[DataProvider('slowTests')]
    public function testTheListOfSlowTestsNamesExistingFiles(string $line): void
    {
        self::assertMatchesRegularExpression('/^\d+ \S+Test\.php$/', $line);
        self::assertFileExists(__DIR__ . '/' . explode(' ', $line)[1]);
    }

    public function testCoverageOfTheCopiesCountsForTheOriginalFile(): void
    {
        $this->dir = realpath(sys_get_temp_dir()) . '/wmb1394-' . bin2hex(random_bytes(4));
        $source = "<?php\nfunction wmb1394(int \$a): int\n{\n    if (\$a === 1) {\n        return 1;\n    }\n    return 2;\n}\n";
        $copies = [$this->dir . '/var/parallel/0', $this->dir . '/var/parallel/1'];
        foreach ([$this->dir, ...$copies] as $directory) {
            mkdir($directory . '/src', 0700, true);
            file_put_contents($directory . '/src/a.php', $source);
        }
        $this->writeCoverage($copies[0], '/var/main-0.cov', [4 => 1, 5 => 1, 7 => -1]);
        $this->writeCoverage($copies[1], '/var/coverage-subprocess/1.cov', [4 => 1, 5 => -1, 7 => 1]);

        $this->expectOutputString("Merged 2 coverage files into var/coverage.xml\n");
        (new CoverageMerge($this->dir))->merge($copies);

        $clover = simplexml_load_file($this->dir . '/var/coverage.xml');
        self::assertInstanceOf(\SimpleXMLElement::class, $clover);
        $files = $clover->xpath('//file') ?: [];
        self::assertCount(1, $files);
        self::assertSame($this->dir . '/src/a.php', (string) $files[0]['name']);
        self::assertSame(['3', '3'], [(string) $files[0]->metrics['statements'], (string) $files[0]->metrics['coveredstatements']]);
    }

    /**
     * @param array<int, int> $lines
     */
    private function writeCoverage(string $directory, string $target, array $lines): void
    {
        $filter = new Filter();
        $filter->includeFile($directory . '/src/a.php');
        $coverage = new CodeCoverage($this->createMock(Driver::class), $filter);
        $coverage->append(RawCodeCoverageData::fromXdebugWithoutPathCoverage([$directory . '/src/a.php' => $lines]), 'test');
        if (!is_dir(\dirname($directory . $target))) {
            mkdir(\dirname($directory . $target), 0700, true);
        }
        (new PHP())->process($coverage, $directory . $target);
    }

    /**
     * @return list<string>
     */
    private function methods(string $file): array
    {
        preg_match_all('/^    public function (test\w+)\(/m', (string) file_get_contents(\dirname(__DIR__) . '/' . $file), $matches);

        return $matches[1];
    }
}

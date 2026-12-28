<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Parallel;

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;
use SebastianBergmann\CodeCoverage\Report\Clover;
use SebastianBergmann\CodeCoverage\Report\PHP;

final readonly class CoverageMerge
{
    public function __construct(private string $projectDir)
    {
    }

    /**
     * @param array<int, string> $directories
     */
    public function merge(array $directories): void
    {
        $total = $this->total($directories);
        (new PHP())->process($total, $this->projectDir . '/var/coverage.cov');
        (new Clover())->process($total, $this->projectDir . '/var/coverage.xml');
    }

    public function mergeParts(string $directory): void
    {
        $total = null;
        $files = glob($directory . '/*/coverage.cov') ?: [];
        foreach ($files as $file) {
            $coverage = $this->load($file);
            if (!$coverage instanceof CodeCoverage) {
                throw new \RuntimeException('Cannot read ' . $file);
            }
            !$total instanceof \SebastianBergmann\CodeCoverage\CodeCoverage ? $total = $coverage : $total->getData(true)->merge($coverage->getData(true));
        }
        if (!$total instanceof \SebastianBergmann\CodeCoverage\CodeCoverage) {
            throw new \RuntimeException('No coverage file in ' . $directory);
        }
        (new Clover())->process($total, $this->projectDir . '/var/coverage.xml');
        printf("Merged %d parts into var/coverage.xml\n", \count($files));
    }

    /**
     * @param array<int, string> $directories
     */
    private function total(array $directories): CodeCoverage
    {
        $total = null;
        $count = 0;
        foreach ($directories as $directory) {
            foreach ([...(glob($directory . '/var/main-*.cov') ?: []), ...(glob($directory . '/var/coverage-subprocess/*.cov') ?: [])] as $file) {
                $coverage = $this->load($file);
                if (!$coverage instanceof CodeCoverage) {
                    printf("Skipping unreadable coverage file %s\n", $file);
                    continue;
                }
                $this->relocate($coverage->getData(true), $directory);
                ++$count;
                if (!$total instanceof CodeCoverage) {
                    $total = $coverage;
                    continue;
                }
                $total->getData(true)->merge($coverage->getData(true));
            }
        }
        if (!$total instanceof CodeCoverage) {
            throw new \RuntimeException('No coverage file was written.');
        }

        $filter = $total->filter();
        foreach ($filter->files() as $file) {
            $filter->excludeFile($file);
        }
        $filter->includeDirectory($this->projectDir . '/src');
        printf("Merged %d coverage files into var/coverage.xml\n", $count);

        return $total;
    }

    private function load(string $file): mixed
    {
        try {
            return require $file;
        } catch (\Throwable) {
            return null;
        }
    }

    private function relocate(ProcessedCodeCoverageData $data, string $directory): void
    {
        $lines = [];
        foreach ($data->lineCoverage() as $file => $coverage) {
            $lines[str_replace($directory . '/', $this->projectDir . '/', $file)] = $coverage;
        }
        $data->setLineCoverage($lines);
    }
}

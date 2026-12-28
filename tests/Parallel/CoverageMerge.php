<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Parallel;

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;
use SebastianBergmann\CodeCoverage\Report\Clover;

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
        (new Clover())->process($total, $this->projectDir . '/var/coverage.xml');
        printf("Merged %d coverage files into var/coverage.xml\n", $count);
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

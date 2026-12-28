<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\Parallel\CoverageMerge;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\CoversNothing]
final class SubprocessCoverageTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        if (!$this->hasCoverageDriver()) {
            self::markTestSkipped('Needs pcov or Xdebug in coverage mode');
        }

        $this->directory = sys_get_temp_dir() . '/wmb-subprocess-coverage-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->directory, 0777, true));
    }

    protected function tearDown(): void
    {
        if (isset($this->directory) && is_dir($this->directory)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->directory);
        }
    }

    public function testFixtureWritesCoverageAndMergeProducesClover(): void
    {
        $previous = getenv('WMB_SUBPROCESS_COVERAGE_DIR');
        putenv('WMB_SUBPROCESS_COVERAGE_DIR=' . $this->directory);

        try {
            exec(
                escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/Fixtures/coverage_probe.php') . ' 2>&1',
                $output,
                $exitCode,
            );
        } finally {
            if ($previous === false) {
                putenv('WMB_SUBPROCESS_COVERAGE_DIR');
            } else {
                putenv('WMB_SUBPROCESS_COVERAGE_DIR=' . $previous);
            }
        }

        self::assertSame(0, $exitCode, implode("\n", $output));
        $files = glob($this->directory . '/*.cov') ?: [];
        self::assertCount(1, $files, 'The fixture must write exactly one coverage file');

        $project = \dirname(__DIR__);
        $copy = $this->directory . '/copy';
        self::assertTrue(mkdir($copy . '/var', 0700, true));
        self::assertTrue(mkdir($this->directory . '/var'));
        self::assertTrue(copy($files[0], $copy . '/var/main-0.cov'));
        self::assertTrue(symlink($project . '/src', $this->directory . '/src'));

        $this->expectOutputString("Merged 1 coverage files into var/coverage.xml\n");
        (new CoverageMerge($this->directory))->merge([$copy]);
        $clover = $this->directory . '/var/coverage.xml';
        self::assertFileExists($clover);

        $xml = simplexml_load_file($clover);
        self::assertNotFalse($xml);
        $metrics = $xml->xpath('/coverage/project/metrics');
        self::assertIsArray($metrics);
        self::assertNotEmpty($metrics);
        self::assertGreaterThan(0, (int) $metrics[0]['coveredstatements']);
    }

    public function testMergeRejectsARunWithoutCoverageFiles(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No coverage file was written.');

        (new CoverageMerge($this->directory))->merge([$this->directory . '/missing']);
    }

    private function hasCoverageDriver(): bool
    {
        if (extension_loaded('pcov')) {
            return (bool) ini_get('pcov.enabled');
        }

        if (!extension_loaded('xdebug')) {
            return false;
        }

        if (in_array('coverage', explode(',', (string) getenv('XDEBUG_MODE')), true)) {
            return true;
        }

        return in_array('coverage', explode(',', (string) ini_get('xdebug.mode')), true);
    }
}

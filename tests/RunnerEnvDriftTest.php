<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\TestCase;

final class RunnerEnvDriftTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/wmb_runner_env_drift_' . uniqid();
        mkdir($this->projectDir . '/config/packages', 0777, true);
        mkdir($this->projectDir . '/var', 0777, true);

        file_put_contents(
            $this->projectDir . '/config/packages/workerman.yaml',
            <<<'YAML'
                workerman:
                    servers:
                        - name: 'env-drift'
                          listen: 'http://127.0.0.1:%env(int:WMB_RUNNER_ENV_DRIFT_PORT)%'
                          processes: 1
                YAML,
        );
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->projectDir);
    }

    public function testStartPathRewarmsCacheWhenTrackedEnvChanges(): void
    {
        $this->assertSame(
            "http://127.0.0.1:18080\nhttp://127.0.0.1:18081",
            $this->runFixture(),
        );
    }

    public function testStartPathThrowsTypedExceptionWhenEnvDriftRewarmFails(): void
    {
        $this->assertSame('http://127.0.0.1:18080', $this->runFixture('fail-rewarm'));
    }

    public function testStartPathReadsTheCacheOfAKernelThatIgnoresAppCacheDir(): void
    {
        $this->assertSame(
            "http://127.0.0.1:18080\nhttp://127.0.0.1:18081",
            $this->runFixture('foreign-app-cache-dir'),
        );
    }

    private function runFixture(string $mode = 'success'): string
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/env_drift_runner.php', $this->projectDir, $mode],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), (string) $error);
        $this->assertIsString($output);

        return trim($output);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $this->assertInstanceOf(\SplFileInfo::class, $item);
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}

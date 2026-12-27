<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\TestCase;

final class RunnerStaticRootsTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/wmb_static_roots_' . uniqid();
        mkdir($this->projectDir . '/public', 0700, true);
        mkdir($this->projectDir . '/assets', 0700);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->projectDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $this->assertInstanceOf(\SplFileInfo::class, $item);
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->projectDir);
    }

    public function testRunGivesTheRootsToTheMasterAndLogsTheUncheckedOnes(): void
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/static_roots_runner.php', $this->projectDir],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $error . $output);

        $result = json_decode((string) $output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($result);
        $this->assertSame([$this->projectDir . '/assets', $this->projectDir . '/public'], $result['roots']);
        $this->assertStringContainsString('"app.env_files"', (string) $result['log']);
    }
}

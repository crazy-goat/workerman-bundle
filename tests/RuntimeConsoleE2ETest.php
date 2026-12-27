<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Runtime;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1378
 */
#[Group('e2e')]
final class RuntimeConsoleE2ETest extends TestCase
{
    private const PROBE_ENV = ['WMB_PROBE_LISTEN' => 'http://127.0.0.1:8080', 'WMB_PROBE_PROXY' => '0', 'WMB_PROBE_MAX_REQUESTS' => '1000', 'WMB_PROBE_LOG_HEALTH' => '1'];

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/wmb1378-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    public function testTheConsoleWorksWithTheRuntimeOfTheBundleInTheEnvironment(): void
    {
        $process = \proc_open(
            [\PHP_BINARY, __DIR__ . '/Fixtures/console_app.php', 'list', 'workerman'],
            [1 => ['pipe', 'w'], 2 => ['file', $this->dir . '/stderr.log', 'a']],
            $pipes,
            null,
            [...\getenv(), 'APP_RUNTIME' => Runtime::class, 'APP_CACHE_DIR' => $this->dir . '/cache', 'WMB_PROBE_DIR' => $this->dir, ...self::PROBE_ENV],
        );
        self::assertIsResource($process);
        $output = (string) \stream_get_contents($pipes[1]);
        \fclose($pipes[1]);

        self::assertSame(0, \proc_close($process), $output . \file_get_contents($this->dir . '/stderr.log'));
        self::assertStringContainsString('workerman:server', $output);
    }
}

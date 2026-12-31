<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1377
 */
#[Group('e2e')]
final class RouteCacheStartE2ETest extends TestCase
{
    public function testRootConsoleStartWithColdCacheStopsAndWarmCacheAnswers(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix') || \posix_geteuid() !== 0) {
            self::markTestSkipped('pcntl, posix and root are required.');
        }

        $dir = \sys_get_temp_dir() . '/wmb1377-' . \bin2hex(\random_bytes(4));
        \mkdir($dir);
        \chmod($dir, 0755);
        $mask = \umask(0022);
        $env = [...\getenv(), 'APP_ENV' => 'test', 'APP_DEBUG' => '0', 'WMB_START_DIR' => $dir, 'WMB_START_LISTEN' => 'http+unix://' . $dir . '/app.sock', 'WMB_START_USER' => $this->sourceOwner(), 'WMB_START_NO_MIDDLEWARE' => '1', 'APP_CACHE_DIR' => $dir . '/cache'];

        try {
            [$code, $output] = $this->console($dir, $env, 'workerman:server', 'start', '-d');
            self::assertSame(1, $code, $output);
            $flat = (string) \preg_replace('/\s+/', '', $output);
            self::assertStringContainsString('cannotwritethecachedirectory"' . $dir . '/cache/test"', $flat);
            self::assertStringContainsString('cache:warmup', $flat);
            self::assertFileDoesNotExist($dir . '/workerman.pid');

            [$code, $output] = $this->console($dir, $env, 'cache:warmup');
            self::assertSame(0, $code, $output);
            \chmod($dir . '/cache/test', 0777);
            [$code, $output] = $this->console($dir, $env, 'workerman:server', 'start', '-d');
            self::assertSame(1, $code, $output);
            self::assertStringContainsString('isnotsafeforastartasroot', (string) \preg_replace('/\s+/', '', $output));
            \chmod($dir . '/cache/test', 0755);
            [$code, $output] = $this->console($dir, $env, 'workerman:server', 'start', '-d');
            self::assertSame(0, $code, $output);

            $socket = \stream_socket_client('unix://' . $dir . '/app.sock', timeout: 5);
            self::assertIsResource($socket);
            \stream_set_timeout($socket, 10);
            \fwrite($socket, "GET /nothing HTTP/1.1\r\nHost: localhost\r\n\r\n");
            self::assertStringStartsWith('HTTP/1.1 404', (string) \fgets($socket));
            \fclose($socket);

            \unlink($dir . '/cache/test/url_matching_routes.php');
            [$code, $output] = $this->console($dir, $env, 'workerman:server', 'restart', '-d');
            self::assertSame(1, $code, $output);
            self::assertStringContainsString('Therunningserverwasnotstopped', (string) \preg_replace('/\s+/', '', $output));
        } finally {
            $this->console($dir, $env, 'workerman:server', 'stop');
            \exec('rm -rf ' . \escapeshellarg($dir));
            \umask($mask);
        }
    }

    private function sourceOwner(): string
    {
        $owner = \posix_getpwuid((int) \fileowner(__DIR__));

        return \is_array($owner) && $owner['uid'] !== 0 ? $owner['name'] : 'nobody';
    }

    /**
     * @param array<string, string> $env
     * @return array{int, string}
     */
    private function console(string $dir, array $env, string ...$arguments): array
    {
        $output = $dir . '/console.out';
        $process = \proc_open([PHP_BINARY, __DIR__ . '/Fixtures/start_failure_console.php', ...array_values($arguments)], [1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']], $pipes, null, $env);
        self::assertIsResource($process);
        $code = \proc_close($process);

        return [$code, (string) \file_get_contents($output)];
    }
}

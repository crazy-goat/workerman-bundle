<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1317
 */
#[Group('e2e')]
final class ServerCommandsPermissionE2ETest extends TestCase
{
    public function testRootStartedServerIsNotReportedAsDeadToAnotherUser(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix') || \posix_geteuid() !== 0) {
            self::markTestSkipped('pcntl, posix and root are required.');
        }

        $owner = (int) \fileowner(__FILE__);
        $user = ($owner === 0 ? false : \posix_getpwuid($owner)) ?: \posix_getpwnam('nobody');
        self::assertIsArray($user);
        $dir = \sys_get_temp_dir() . '/wmb1317r-' . \bin2hex(\random_bytes(4));
        \mkdir($dir);
        \chmod($dir, 0755);
        $env = [...\getenv(), 'WMB_START_DIR' => $dir, 'WMB_START_LISTEN' => 'http+unix://' . $dir . '/app.sock', 'APP_CACHE_DIR' => $dir . '/cache', 'WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE' => '1'];

        try {
            [$code, $output] = $this->runScript(['start', '-d'], $env);
            self::assertSame(0, $code, $output);
            $master = (int) \file_get_contents($dir . '/workerman.pid');
            \exec('chmod -R a+rX ' . \escapeshellarg($dir));

            foreach (['status', 'stop', 'reload', 'restart', 'start'] as $action) {
                [$code, $output] = $this->runScript([$action, '-d'], $env, $user);

                self::assertSame(1, $code, $action . $output);
                self::assertStringContainsString('Permission denied to signal the master process ' . $master, $output, $action);
            }

            self::assertTrue(\posix_kill($master, 0));
        } finally {
            $this->runScript(['stop'], $env);
            \exec('rm -rf ' . \escapeshellarg($dir));
        }
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @param array<string, mixed>|null $user
     * @return array{int, string}
     */
    private function runScript(array $arguments, array $env, ?array $user = null): array
    {
        $file = $env['WMB_START_DIR'] . '.out';
        \touch($file);
        \chmod($file, 0666);
        $pid = \pcntl_fork();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            if ($user !== null) {
                \posix_setgid((int) $user['gid']);
                \posix_setuid((int) $user['uid']);
            }
            $process = \proc_open([PHP_BINARY, __DIR__ . '/Fixtures/start_failure_app.php', ...$arguments], [1 => ['file', $file, 'w'], 2 => ['file', $file, 'a']], $pipes, null, $env);
            $code = \is_resource($process) ? \proc_close($process) : 255;
            $output = (string) \file_get_contents($file);
            \file_put_contents($file, $code . "\n" . $output);
            \posix_kill(\posix_getpid(), \SIGKILL);
        }
        \pcntl_waitpid($pid, $status);

        [$code, $output] = \explode("\n", (string) \file_get_contents($file), 2) + [1 => ''];
        \unlink($file);

        return [(int) $code, $output];
    }
}

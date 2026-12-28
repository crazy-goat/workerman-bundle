<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Test\CleansUpOnSignal;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('e2e')]
final class WorkerGroupOnlyStartTest extends TestCase
{
    use CleansUpOnSignal;

    private string $dir = '';

    private int $port = 0;

    private string $group = '';

    protected function setUp(): void
    {
        if (!\function_exists('posix_geteuid') || posix_geteuid() !== 0 || posix_getpwnam('nobody') === false) {
            self::markTestSkipped('Needs root and the user "nobody".');
        }

        $account = posix_getpwnam('nobody');
        self::assertNotFalse($account);
        $group = posix_getgrgid($account['gid']);
        self::assertNotFalse($group);
        $this->group = $group['name'];

        $this->cleanUpOnSignal();
        $this->dir = sys_get_temp_dir() . '/group-only-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0755);

        $probe = stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($probe);
        $name = (string) stream_socket_get_name($probe, false);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
        fclose($probe);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->restoreSignalHandlers();
    }

    private function cleanUp(): void
    {
        if ($this->dir === '' || !is_dir($this->dir)) {
            return;
        }
        if (is_file($this->dir . '/workerman.pid')) {
            $this->execute(['stop']);
        }
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testRootStartsReloadsAndRestartsWithOnlyAGroup(): void
    {
        $gid = posix_getgrnam($this->group)['gid'] ?? -1;
        $expected = '0:' . $gid . ':' . $gid . ':';

        $this->execute(['start', '-d']);
        $first = $this->waitForAnotherWorker('');
        self::assertStringStartsWith($expected, $first, $this->log());

        $this->execute(['reload']);
        $reloaded = $this->waitForAnotherWorker($first);
        self::assertStringStartsWith($expected, $reloaded, $this->log());

        $this->execute(['restart', '-d']);
        self::assertStringStartsWith($expected, $this->waitForAnotherWorker($reloaded), $this->log());
        self::assertStringNotContainsString('[ERROR]', $this->log());
    }

    private function waitForAnotherWorker(string $previous): string
    {
        $answer = '';
        self::assertTrue(Wait::until(function () use ($previous, &$answer): bool {
            $context = stream_context_create(['http' => ['timeout' => 2]]);
            $answer = (string) @file_get_contents('http://127.0.0.1:' . $this->port . '/ids', false, $context);

            return $answer !== '' && $answer !== $previous;
        }, 30), 'No new worker: ' . $this->log());

        return $answer;
    }

    /**
     * @param list<string> $arguments
     */
    private function execute(array $arguments): void
    {
        $process = proc_open(
            [\PHP_BINARY, \dirname(__DIR__) . '/Fixtures/group_only_app.php', ...$arguments],
            [1 => ['file', $this->dir . '/command.log', 'a'], 2 => ['file', $this->dir . '/command.log', 'a']],
            $pipes,
            null,
            [...getenv(), 'APP_CACHE_DIR' => $this->dir . '/cache', 'WMB_GROUP' => $this->group, 'WMB_GROUP_DIR' => $this->dir, 'WMB_GROUP_PORT' => (string) $this->port],
        );
        self::assertIsResource($process);
        self::assertTrue(Wait::until(static fn(): bool => !proc_get_status($process)['running'], 40), 'The command did not finish');
        proc_close($process);
    }

    private function log(): string
    {
        return @file_get_contents($this->dir . '/workerman.log') . @file_get_contents($this->dir . '/command.log');
    }
}

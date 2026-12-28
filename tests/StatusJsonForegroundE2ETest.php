<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('e2e')]
final class StatusJsonForegroundE2ETest extends TestCase
{
    use CleansUpOnSignal;

    private string $dir = '';

    private int $port = 0;

    /** @var resource|null */
    private $server;

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->cleanUpOnSignal();
        $this->dir = \sys_get_temp_dir() . '/wmb922fg-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700, true);

        $probe = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($probe);
        $name = (string) \stream_socket_get_name($probe, false);
        $this->port = (int) \substr($name, (int) \strrpos($name, ':') + 1);
        \fclose($probe);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->restoreSignalHandlers();
    }

    private function cleanUp(): void
    {
        if (\is_resource($this->server)) {
            \proc_terminate($this->server, \SIGINT);
            $server = $this->server;
            Wait::until(static fn(): bool => !\proc_get_status($server)['running'], 20);
            \proc_close($server);
            $this->server = null;
        }
        if ($this->dir !== '' && \is_dir($this->dir)) {
            \exec('rm -rf ' . \escapeshellarg($this->dir));
        }
    }

    public function testAServerInTheForegroundGivesItsStatus(): void
    {
        $server = \proc_open(
            [\PHP_BINARY, __DIR__ . '/Fixtures/socket_options_app.php', 'start'],
            [1 => ['file', $this->dir . '/server.log', 'a'], 2 => ['file', $this->dir . '/server.log', 'a']],
            $pipes,
            null,
            $this->environment(),
        );
        self::assertIsResource($server);
        $this->server = $server;
        self::assertTrue(Wait::until(fn(): bool => \is_file($this->dir . '/workerman.pid') && $this->listens(), 30), (string) \file_get_contents($this->dir . '/server.log'));

        $command = \proc_open(
            [\PHP_BINARY, __DIR__ . '/Fixtures/socket_options_console.php', 'workerman:server', 'status', '--format=json'],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $this->environment(),
        );
        self::assertIsResource($command);
        $stdout = (string) \stream_get_contents($pipes[1]);
        \fclose($pipes[1]);

        self::assertSame(0, \proc_close($command), $stdout);
        $document = \json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['master']);
        self::assertSame('foreground', $document['master']['mode']);
        self::assertSame(\proc_get_status($server)['pid'], $document['master']['pid']);
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        return [
            ...\getenv(),
            'APP_CACHE_DIR' => $this->dir . '/cache',
            'WMB_SOCKET_DIR' => $this->dir,
            'WMB_SOCKET_LISTEN' => 'http://127.0.0.1:' . $this->port,
        ];
    }

    private function listens(): bool
    {
        $client = @\stream_socket_client('tcp://127.0.0.1:' . $this->port);
        if ($client === false) {
            return false;
        }
        \fclose($client);

        return true;
    }
}

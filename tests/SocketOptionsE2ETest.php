<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\Fixtures\SocketOptionsKernel;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1016
 */
#[Group('e2e')]
final class SocketOptionsE2ETest extends TestCase
{
    use CleansUpOnSignal;

    private const APP = __DIR__ . '/Fixtures/socket_options_app.php';

    private const CONSOLE = __DIR__ . '/Fixtures/socket_options_console.php';

    private string $dir = '';

    /** @var resource|null */
    private $server;

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->cleanUpOnSignal();
        $this->dir = \sys_get_temp_dir() . '/wmb1016-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->restoreSignalHandlers();
    }

    private function cleanUp(): void
    {
        $this->stopServer();
        if ($this->dir !== '' && \is_dir($this->dir)) {
            \exec('rm -rf ' . \escapeshellarg($this->dir));
        }
    }

    /**
     * @return iterable<string, array{string, array<string, string>, int, int}>
     */
    public static function backlogs(): iterable
    {
        yield 'default of Workerman' => ['http', [], 102_400, 1];
        yield 'configured' => ['http', ['WMB_SOCKET_BACKLOG' => '7'], 7, 1];
        yield 'tls' => ['https', ['WMB_SOCKET_BACKLOG' => '7'], 7, 1];
        yield 'reuse_port, one queue for each worker' => ['http', ['WMB_SOCKET_BACKLOG' => '7', 'WMB_SOCKET_REUSE_PORT' => '1'], 7, 2];
        yield 'unix socket' => ['http+unix', ['WMB_SOCKET_BACKLOG' => '7'], 7, 1];
    }

    /**
     * @param array<string, string> $environment
     */
    #[DataProvider('backlogs')]
    public function testTheKernelGetsTheBacklog(string $scheme, array $environment, int $backlog, int $queues): void
    {
        if (\PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('The ss command of Linux is required.');
        }
        if (\trim((string) \shell_exec('command -v ss')) === '') {
            \getenv('CI') === false
                ? self::markTestSkipped('The ss command is required.')
                : self::fail('CI must run this test: install the ss command (iproute2).');
        }

        if ($scheme === 'http+unix') {
            $path = $this->dir . '/app.sock';
            $this->start('http+unix://' . $path, 'unix://' . $path, $environment);
            $filter = 'ss -lxH | grep -F ' . \escapeshellarg($path . ' ');
            $column = 3;
        } else {
            $port = $this->freePort();
            $this->start($scheme . '://127.0.0.1:' . $port, ($scheme === 'https' ? 'tls' : 'tcp') . '://127.0.0.1:' . $port, $environment);
            $filter = 'ss -ltnH ' . \escapeshellarg('sport = :' . $port);
            $column = 2;
        }

        $expected = \min($backlog, (int) \file_get_contents('/proc/sys/net/core/somaxconn'));
        $lines = [];
        self::assertTrue(Wait::until(static function () use ($filter, $queues, &$lines): bool {
            $lines = [];
            \exec($filter, $lines);

            return \count($lines) === $queues;
        }, 10), \implode("\n", $lines));
        foreach ($lines as $line) {
            self::assertSame((string) $expected, (\preg_split('/\s+/', \trim($line)) ?: [])[$column] ?? null, $line);
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, bool|null, 2?: string}>
     */
    public static function ipv6Options(): iterable
    {
        yield 'only IPv6' => [['WMB_SOCKET_V6ONLY' => '1'], false];
        yield 'both' => [['WMB_SOCKET_V6ONLY' => '0'], true];
        yield 'default of the system' => [[], null];
        yield 'only IPv6 with TLS and a backlog' => [['WMB_SOCKET_V6ONLY' => '1', 'WMB_SOCKET_BACKLOG' => '7'], false, 'https'];
    }

    /**
     * @param array<string, string> $environment
     */
    #[DataProvider('ipv6Options')]
    public function testIpv6OnlyDecidesWhoCanConnect(array $environment, ?bool $acceptsIpv4, string $scheme = 'http'): void
    {
        $this->requireIpv6();
        $acceptsIpv4 ??= !$this->systemIsIpv6Only();

        $port = $this->freePort('[::]');
        $transport = $scheme === 'https' ? 'tls' : 'tcp';
        $this->start($scheme . '://[::]:' . $port, $transport . '://[::1]:' . $port, $environment);

        self::assertSame((string) 1_048_576, $this->get($transport . '://[::1]:' . $port, '/buffer'));
        $client = @\stream_socket_client('tcp://127.0.0.1:' . $port, $errorCode, $error, 5.0);
        self::assertSame($acceptsIpv4, $client !== false, 'IPv4 client on [::]');
    }

    public function testAnIpv4ServerAndAnIpv6OnlyServerShareOnePort(): void
    {
        $this->requireIpv6();
        $port = $this->freePort('[::]');
        $this->start('http://[::]:' . $port, 'tcp://[::1]:' . $port, ['WMB_SOCKET_V6ONLY' => '1', 'WMB_SOCKET_IPV4_LISTEN' => 'http://0.0.0.0:' . $port]);

        self::assertSame((string) 1_048_576, $this->get('tcp://[::1]:' . $port, '/buffer'));
        self::assertSame((string) 1_048_576, $this->get('tcp://127.0.0.1:' . $port, '/buffer'));
    }

    public function testAnIpv6OnlyServerStartsNextToAnotherProcessOnTheSameIpv4Port(): void
    {
        $this->requireIpv6();
        $other = \stream_socket_server('tcp://0.0.0.0:0');
        self::assertIsResource($other);
        $port = (int) \substr((string) \strrchr((string) \stream_socket_get_name($other, false), ':'), 1);

        $this->start('http://[::]:' . $port, 'tcp://[::1]:' . $port, ['WMB_SOCKET_V6ONLY' => '1']);

        self::assertSame((string) 1_048_576, $this->get('tcp://[::1]:' . $port, '/buffer'));
        \fclose($other);
    }

    public function testAnIpv6OnlyServerDoesNotStartOnAnIpv6PortInUse(): void
    {
        $this->requireIpv6();
        $context = \stream_context_create(['socket' => ['ipv6_v6only' => true]]);
        $other = \stream_socket_server('tcp://[::]:0', $code, $error, \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN, $context);
        self::assertIsResource($other);
        $port = (int) \substr((string) \strrchr((string) \stream_socket_get_name($other, false), ':'), 1);
        $this->launch('http://[::]:' . $port, ['WMB_SOCKET_V6ONLY' => '1'], [self::APP, 'start']);

        self::assertTrue(
            Wait::until(fn(): bool => \str_contains((string) \file_get_contents($this->dir . '/server.log'), 'Cannot listen on tcp://[::]:' . $port), 30),
            'No port error: ' . \file_get_contents($this->dir . '/server.log'),
        );
        \fclose($other);
    }

    public function testListenOptionMovesAnIpv6ServerToIpv4(): void
    {
        $address = '127.0.0.1:' . $this->freePort();
        $this->start(
            'http://[::]:' . $this->freePort(),
            'tcp://' . $address,
            ['WMB_SOCKET_V6ONLY' => '1'],
            [self::CONSOLE, 'workerman:server', 'start', '--listen=http://' . $address],
        );

        self::assertSame((string) 1_048_576, $this->get('tcp://' . $address, '/buffer'));
        self::assertStringContainsString('ignores "socket.ipv6_v6only"', (string) \file_get_contents($this->dir . '/workerman.log'));
    }

    /**
     * @return iterable<string, array{array<string, string>, int}>
     */
    public static function sendBuffers(): iterable
    {
        yield 'not set' => [[], 1_048_576];
        yield 'set' => [['WMB_SOCKET_SEND_BUFFER' => '4194304'], 4_194_304];
        yield 'set by the application' => [['WMB_SOCKET_APP_BUFFER' => '2097152'], 2_097_152];
        yield 'the application wins' => [['WMB_SOCKET_SEND_BUFFER' => '4194304', 'WMB_SOCKET_APP_BUFFER' => '2097152'], 2_097_152];
    }

    /**
     * @param array<string, string> $environment
     */
    #[DataProvider('sendBuffers')]
    public function testEveryWorkerHasTheSendBufferSize(array $environment, int $expected): void
    {
        $address = '127.0.0.1:' . $this->freePort();
        $this->start('http://' . $address, 'tcp://' . $address, $environment);

        self::assertSame((string) $expected, $this->get('tcp://' . $address, '/buffer'));
    }

    public function testAResponseLargerThanTheSendBufferIsNotCut(): void
    {
        $address = '127.0.0.1:' . $this->freePort();
        $this->start('http://' . $address, 'tcp://' . $address, ['WMB_SOCKET_SEND_BUFFER' => '1048576']);

        $body = $this->get('tcp://' . $address, '/big', 500_000);

        self::assertSame(SocketOptionsKernel::BIG_RESPONSE_SIZE, \strlen($body));
    }

    private function systemIsIpv6Only(): bool
    {
        $value = \PHP_OS_FAMILY === 'Linux'
            ? (string) \file_get_contents('/proc/sys/net/ipv6/bindv6only')
            : (string) \shell_exec('sysctl -n net.inet6.ip6.v6only');

        return \trim($value) === '1';
    }

    private function requireIpv6(): void
    {
        $probe = @\stream_socket_server('tcp://[::1]:0');
        if ($probe === false) {
            self::markTestSkipped('IPv6 is not available.');
        }
        \fclose($probe);
    }

    private function freePort(string $host = '127.0.0.1'): int
    {
        $probe = \stream_socket_server('tcp://' . $host . ':0');
        self::assertIsResource($probe);
        $name = (string) \stream_socket_get_name($probe, false);
        \fclose($probe);

        return (int) \substr((string) \strrchr($name, ':'), 1);
    }

    private function get(string $address, string $path, int $readDelay = 0): string
    {
        $context = \stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $client = @\stream_socket_client($address, $errorCode, $error, 5.0, \STREAM_CLIENT_CONNECT, $context);
        if ($client === false) {
            return '';
        }
        \stream_set_timeout($client, 10);
        \fwrite($client, "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        \usleep($readDelay);
        $response = (string) \stream_get_contents($client);
        \fclose($client);

        return \explode("\r\n\r\n", $response, 2)[1] ?? '';
    }

    /**
     * @param array<string, string> $environment
     * @param list<string> $command
     */
    private function start(string $listen, string $address, array $environment, array $command = [self::APP, 'start']): void
    {
        $this->launch($listen, $environment, $command);

        self::assertTrue(
            Wait::until(fn(): bool => $this->get($address, '/buffer') !== '', 30),
            'No response: ' . \file_get_contents($this->dir . '/server.log'),
        );
    }

    /**
     * @param array<string, string> $environment
     * @param list<string> $command
     */
    private function launch(string $listen, array $environment, array $command): void
    {
        if (\str_starts_with($listen, 'https://')) {
            TlsTestCertificates::create($this->dir, 'unused');
        }

        $output = ['file', $this->dir . '/server.log', 'a'];
        $server = \proc_open(
            [\PHP_BINARY, ...$command],
            [1 => $output, 2 => $output],
            $pipes,
            null,
            [...\getenv(), 'APP_CACHE_DIR' => $this->dir . '/cache', 'WMB_SOCKET_DIR' => $this->dir, 'WMB_SOCKET_LISTEN' => $listen, ...$environment],
        );
        self::assertIsResource($server);
        $this->server = $server;
    }

    private function stopServer(): void
    {
        $server = $this->server;
        if ($server === null) {
            return;
        }
        $this->server = null;

        \proc_terminate($server, \SIGQUIT);
        if (!Wait::until(static fn(): bool => !\proc_get_status($server)['running'], 10)) {
            \proc_terminate($server, \SIGKILL);
        }
        \proc_close($server);
    }
}

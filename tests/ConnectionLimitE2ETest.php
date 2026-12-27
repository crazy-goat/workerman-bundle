<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1002
 */
#[Group('e2e')]
final class ConnectionLimitE2ETest extends TestCase
{
    use CleansUpOnSignal;

    private const APP = __DIR__ . '/Fixtures/connection_limit_app.php';

    private const MAX = 3;

    private const AT_ONCE = 0.4;

    private const QUIET = 0.3;

    private string $dir = '';

    private string $listen = '';

    private string $address = '';

    private int $processes = 1;

    private int $connectionTimeout = 60;

    private int $keepaliveTimeout = 60;

    /** @var resource|null */
    private $server;

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->cleanUpOnSignal();
        $this->dir = \sys_get_temp_dir() . '/wmb1002-' . \bin2hex(\random_bytes(4));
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
     * @return iterable<string, array{string, int}>
     */
    public static function servers(): iterable
    {
        yield 'tcp, two workers on one socket' => ['http', 2];
        yield 'tls' => ['https', 1];
        yield 'unix socket' => ['http+unix', 1];
    }

    #[DataProvider('servers')]
    public function testAFullServerAcceptsAgainAtOnceAfterAClose(string $scheme, int $processes): void
    {
        $this->processes = $processes;
        $this->start($scheme);

        for ($i = 0; $i < 2 * self::MAX; ++$i) {
            $client = $this->connect('tcp');
            if ($i % 2 === 0) {
                \fwrite($client, "not a TLS handshake and not an HTTP request\r\n\r\n");
            }
            \fclose($client);
        }

        $held = $this->fill(self::MAX * $processes);
        $pids = \array_count_values(\array_map($this->pidOf(...), $held));
        self::assertSame(\array_fill(0, $processes, self::MAX), \array_values($pids));

        for ($cycle = 0; $cycle < 2; ++$cycle) {
            $waiting = $this->assertNotAccepted();
            $this->closeOne($held);
            $held[] = $this->assertServed($waiting, self::AT_ONCE);
        }
    }

    public function testALostCloseCallbackDoesNotLeaveTheWorkerFull(): void
    {
        $this->connectionTimeout = 0;
        $this->keepaliveTimeout = 0;
        $this->start('http');

        $held = $this->fill(self::MAX, '/pid?lose=1');
        $waiting = $this->assertNotAccepted();
        $this->closeOne($held);

        $this->assertServed($waiting, 5.0);
    }

    public function testEveryEndOfAConnectionFreesItsSlot(): void
    {
        $this->start('http');
        $held = $this->fill(self::MAX - 1);

        $endings = [
            'exception' => ['/pid?boom=1', '/^HTTP\/1\.1 500 /'],
            'streamed response' => ['/stream', '/first .*last.*\r\n0\r\n\r\n$/s'],
            'file response, closed before the end' => ['/file', '/^HTTP\/1\.1 200 .*\r\n\r\nx/s'],
            'TCP reset' => ['/pid', '/\r\n\r\n\d+$/'],
            'close by the server' => ['/pid', '/\r\n\r\n\d+$/'],
        ];
        foreach ($endings as $ending => [$path, $expected]) {
            $client = $this->connect();
            $this->request($client, $path, $ending === 'close by the server' ? "Connection: close\r\n" : '');
            $this->readUntil($client, $expected);
            if ($ending === 'close by the server') {
                \fclose($this->assertServed($this->assertAccepted(), self::AT_ONCE));
                \fclose($client);

                continue;
            }
            $waiting = $this->assertNotAccepted();

            if ($ending === 'TCP reset') {
                $this->reset($client);
            } else {
                \fclose($client);
            }

            \fclose($this->assertServed($waiting, self::AT_ONCE));
        }

        self::assertCount(self::MAX - 1, $held);
    }

    public function testReloadAndStopOfAFullWorker(): void
    {
        $this->start('http');
        $held = $this->fill(self::MAX);
        $pid = $this->pidOf($held[0]);

        $waiting = $this->assertNotAccepted();
        $this->command(['reload']);
        self::assertNotSame($pid, $this->readPid($waiting), 'The new worker must take the waiting client');
        \fclose($waiting);
        \array_map(\fclose(...), $held);

        $held = $this->fill(self::MAX);
        $pid = $this->pidOf($held[0]);
        $queue = [$this->assertNotAccepted()];
        for ($i = 0; $i < self::MAX; ++$i) {
            $queue[] = $client = $this->connect();
            $this->request($client);
        }
        $this->startRequests($held);
        $this->command(['reload', '-g']);
        $this->closeOne($held);
        self::assertFalse($this->hasResponse($queue[0], self::QUIET), 'A stopping worker must not accept again');
        \array_map(\fclose(...), $held);
        foreach ($queue as $client) {
            self::assertNotSame($pid, $this->readPid($client), 'The new worker must take every waiting client');
            \fclose($client);
        }

        $held = $this->fill(self::MAX);
        $waiting = $this->assertNotAccepted();
        $this->startRequests($held);
        $stop = $this->startCommand(['stop', '-g']);
        self::assertTrue(Wait::until(fn(): bool => \str_contains((string) \file_get_contents($this->dir . '/command.log'), 'gracefully stopping'), 15));
        self::assertFalse($this->hasResponse($waiting, self::QUIET), 'A stopping worker must not accept again');
        \array_map(\fclose(...), $held);
        $this->awaitCommand($stop);
        $this->assertStopped();
        \fclose($waiting);

        $this->start('http');
        $held = $this->fill(self::MAX);
        $waiting = $this->assertNotAccepted();
        $this->command(['stop']);
        $this->assertStopped();
        \array_map(\fclose(...), [$waiting, ...$held]);
    }

    /**
     * @param list<resource> $held
     */
    private function startRequests(array $held): void
    {
        foreach ($held as $client) {
            \fwrite($client, "GET /pid HTTP/1.1\r\n");
        }
    }

    /**
     * @param list<resource> $held
     * @param-out list<resource> $held
     */
    private function closeOne(array &$held): void
    {
        $client = \array_pop($held);
        self::assertIsResource($client);
        \fclose($client);
    }

    /**
     * @param resource $client
     */
    private function reset($client): void
    {
        if (!\extension_loaded('sockets')) {
            self::markTestSkipped('The sockets extension is required for a TCP reset.');
        }

        $socket = \socket_import_stream($client);
        self::assertNotFalse($socket);
        \socket_set_option($socket, \SOL_SOCKET, \SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
        \fclose($client);
    }

    private function start(string $scheme): void
    {
        if ($scheme === 'http+unix') {
            $this->listen = 'http+unix://' . $this->dir . '/app.sock';
            $this->address = 'unix://' . $this->dir . '/app.sock';
        } else {
            $probe = \stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($probe);
            $name = (string) \stream_socket_get_name($probe, false);
            \fclose($probe);
            $this->listen = $scheme . '://' . $name;
            $this->address = ($scheme === 'https' ? 'tls://' : 'tcp://') . $name;
        }
        if ($scheme === 'https') {
            $this->createCertificate();
        }

        $output = ['file', $this->dir . '/server.log', 'a'];
        $server = \proc_open([\PHP_BINARY, self::APP, 'start'], [1 => $output, 2 => $output], $pipes, null, $this->environment());
        self::assertIsResource($server);
        $this->server = $server;

        self::assertTrue(Wait::until($this->isUp(...), 30), 'No response: ' . \file_get_contents($this->dir . '/server.log'));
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

    private function assertStopped(): void
    {
        $server = $this->server;
        self::assertNotNull($server);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($server)['running'], 15), 'The server still runs');
        $this->stopServer();
    }

    private function isUp(): bool
    {
        $client = @$this->tryConnect($this->address);
        if ($client === false) {
            return false;
        }
        $this->request($client);
        $up = $this->hasResponse($client, 1.0);
        \fclose($client);

        return $up;
    }

    private function createCertificate(): void
    {
        $key = \openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $request = \openssl_csr_new(['commonName' => 'localhost'], $key);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $request);
        $certificate = \openssl_csr_sign($request, null, $key, 1);
        self::assertNotFalse($certificate);
        \openssl_x509_export_to_file($certificate, $this->dir . '/cert.pem');
        \openssl_pkey_export_to_file($key, $this->dir . '/key.pem');
    }

    /**
     * @return list<resource>
     */
    private function fill(int $count, string $path = '/pid'): array
    {
        $held = [];
        for ($i = 0; $i < $count; ++$i) {
            $client = $this->connect();
            $this->request($client, $path);
            $this->readPid($client);
            $held[] = $client;
        }

        return $held;
    }

    /**
     * @return resource
     */
    private function assertNotAccepted()
    {
        $client = $this->connect('tcp');
        if (\str_starts_with($this->address, 'tls://')) {
            \stream_set_blocking($client, false);
            self::assertSame(0, $this->handshake($client, self::QUIET), 'The TLS handshake must wait');

            return $client;
        }
        $this->request($client);
        self::assertFalse($this->hasResponse($client, self::QUIET), 'A full worker must not accept');

        return $client;
    }

    /**
     * @return resource
     */
    private function assertAccepted()
    {
        $client = $this->connect();
        $this->request($client);

        return $client;
    }

    /**
     * @param resource $client
     * @return resource
     */
    private function assertServed($client, float $within)
    {
        $start = \microtime(true);
        if (\str_starts_with($this->address, 'tls://')) {
            self::assertTrue($this->handshake($client, $within), 'The TLS handshake did not finish in time');
            \stream_set_blocking($client, true);
            $this->request($client);
        }
        $this->readPid($client);
        self::assertLessThan($within, \microtime(true) - $start, 'The waiting client was accepted too late');

        return $client;
    }

    /**
     * @param resource $client
     */
    private function handshake($client, float $timeout): int|bool
    {
        $deadline = \microtime(true) + $timeout;
        do {
            $result = \stream_socket_enable_crypto($client, true, \STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($result !== 0) {
                return $result;
            }
            \usleep(20_000);
        } while (\microtime(true) < $deadline);

        return 0;
    }

    /**
     * @param 'tcp'|null $plain
     * @return resource
     */
    private function connect(?string $plain = null)
    {
        $address = $plain === null ? $this->address : \str_replace('tls://', 'tcp://', $this->address);
        $client = $this->tryConnect($address);
        self::assertIsResource($client);

        return $client;
    }

    /**
     * @return resource|false
     */
    private function tryConnect(string $address)
    {
        $context = \stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $code = 0;
        $error = '';

        return \stream_socket_client($address, $code, $error, 5.0, \STREAM_CLIENT_CONNECT, $context);
    }

    /**
     * @param resource $client
     */
    private function request($client, string $path = '/pid', string $headers = ''): void
    {
        @\fwrite($client, "GET {$path} HTTP/1.1\r\nHost: localhost\r\n{$headers}\r\n");
    }

    /**
     * @param resource $client
     */
    private function hasResponse($client, float $timeout): bool
    {
        $read = [$client];
        $write = $except = null;

        return \stream_select($read, $write, $except, (int) $timeout, (int) (\fmod($timeout, 1.0) * 1_000_000)) === 1;
    }

    /**
     * @param resource $client
     */
    private function pidOf($client): int
    {
        $this->request($client);

        return $this->readPid($client);
    }

    /**
     * @param resource $client
     */
    private function readPid($client): int
    {
        \preg_match('/\r\n\r\n(\d+)$/', $this->readUntil($client, '/\r\n\r\n\d+$/'), $matches);

        return (int) ($matches[1] ?? 0);
    }

    /**
     * @param resource $client
     */
    private function readUntil($client, string $pattern): string
    {
        $response = '';
        $deadline = \microtime(true) + 15;
        while (\preg_match($pattern, $response) !== 1) {
            self::assertLessThan($deadline, \microtime(true), 'No response: ' . \substr($response, 0, 500));
            if ($this->hasResponse($client, 0.05)) {
                $chunk = (string) \fread($client, 8192);
                self::assertFalse($chunk === '' && \feof($client), 'The server closed the connection');
                $response .= $chunk;
            }
        }

        return $response;
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        return [
            ...\getenv(),
            'APP_CACHE_DIR' => $this->dir . '/cache',
            'WMB_LIMIT_DIR' => $this->dir,
            'WMB_LIMIT_LISTEN' => $this->listen,
            'WMB_LIMIT_MAX' => (string) self::MAX,
            'WMB_LIMIT_PROCESSES' => (string) $this->processes,
            'WMB_LIMIT_CONNECTION_TIMEOUT' => (string) $this->connectionTimeout,
            'WMB_LIMIT_KEEPALIVE' => (string) $this->keepaliveTimeout,
        ];
    }

    /**
     * @param list<string> $arguments
     */
    private function command(array $arguments): void
    {
        $this->awaitCommand($this->startCommand($arguments));
    }

    /**
     * @param list<string> $arguments
     * @return resource
     */
    private function startCommand(array $arguments)
    {
        $output = ['file', $this->dir . '/command.log', 'a'];
        $process = \proc_open([\PHP_BINARY, self::APP, ...$arguments], [1 => $output, 2 => $output], $pipes, null, $this->environment());
        self::assertIsResource($process);

        return $process;
    }

    /**
     * @param resource $process
     */
    private function awaitCommand($process): void
    {
        $server = $this->server;
        self::assertTrue(Wait::until(static function () use ($process, $server): bool {
            if ($server !== null) {
                \proc_get_status($server);
            }

            return !\proc_get_status($process)['running'];
        }, 40), 'The command did not finish');
        \proc_close($process);
    }
}

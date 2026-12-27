<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\Fixtures\WorkerDrainKernel;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1267
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1322
 */
#[Group('e2e')]
final class WorkerDrainE2ETest extends TestCase
{
    private const APP = __DIR__ . '/Fixtures/worker_drain_app.php';

    private const END_WITHIN = 10;

    private const QUEUED = 5;

    private string $dir = '';

    private string $address = '';

    /** @var resource|null */
    private $server;

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->dir = \sys_get_temp_dir() . '/wmb1267-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            \touch($this->dir . '/release');
            $server = $this->server;
            \proc_terminate($server, \SIGINT);
            if (!Wait::until(static fn(): bool => !\proc_get_status($server)['running'], 20)) {
                \proc_terminate($server, \SIGKILL);
            }
            \proc_close($server);
            $this->server = null;
        }

        if ($this->dir !== '') {
            \exec('rm -rf ' . \escapeshellarg($this->dir));
        }
    }

    public function testGracefulStopClosesAnIdleKeepAliveConnection(): void
    {
        $this->start();
        $idle = $this->keptAlive();

        $start = \microtime(true);
        $this->command('stop -g');

        $this->assertClosed($idle);
        $this->assertStopped($start);
    }

    public function testGracefulReloadClosesAnIdleKeepAliveConnection(): void
    {
        $this->start();
        $idle = $this->keptAlive();
        $pid = $this->newPid();

        $start = \microtime(true);
        $this->command('reload -g');

        $this->assertClosed($idle);
        self::assertTrue(Wait::until(fn(): bool => !\in_array($this->newPid(), [0, $pid], true), self::END_WITHIN), 'No new worker answers');
        self::assertLessThan(self::END_WITHIN, \microtime(true) - $start);
        $this->assertNoKill();
    }

    #[TestWith(['stop'])]
    #[TestWith(['reload'])]
    public function testABusyClientDoesNotHoldTheWorker(string $command): void
    {
        $this->start();
        $client = $this->keptAlive();

        $start = \microtime(true);
        $this->command($command . ' -g');

        $response = '';
        $deadline = $start + self::END_WITHIN;
        do {
            self::assertLessThan($deadline, \microtime(true), 'The worker still keeps the busy client');
            $this->request($client, '/pid');
            $response = $this->readResponse($client);
        } while (!\str_contains($response, 'Connection: close'));

        $this->assertClosed($client);
        if ($command === 'stop') {
            $this->assertStopped($start);
        }
    }

    public function testGracefulStopLetsUploadDownloadAndNewConnectionFinish(): void
    {
        $this->start();
        $witness = $this->keptAlive();
        $download = $this->connect();
        $this->request($download, '/file');
        $received = (string) \fread($download, 8192);
        $upload = $this->connect();
        \fwrite($upload, "POST /body HTTP/1.1\r\nHost: localhost\r\nContent-Length: 10\r\n\r\n12345");
        $unused = $this->connect();
        $this->readResponseOf($this->keptAlive());

        $start = \microtime(true);
        $this->command('stop -g');
        $this->assertClosed($witness);

        $this->request($unused, '/pid');
        self::assertStringContainsString('Connection: close', $this->readResponse($unused));
        \fwrite($upload, '67890');
        $response = $this->readResponse($upload);
        self::assertStringContainsString('Connection: close', $response);
        self::assertStringEndsWith("\r\n\r\n10", $response);
        $received .= $this->readToEnd($download);
        self::assertSame(WorkerDrainKernel::DOWNLOAD_BYTES, \strlen(\substr($received, (int) \strpos($received, "\r\n\r\n") + 4)));
        $this->assertStopped($start);
    }

    public function testGracefulStopLetsATlsHandshakeFinish(): void
    {
        TlsTestCertificates::create($this->dir, 'secret');
        $this->start(scheme: 'https');
        $client = $this->connect();
        \stream_set_blocking($client, false);
        self::assertSame(0, \stream_socket_enable_crypto($client, true, \STREAM_CRYPTO_METHOD_TLS_CLIENT));
        $unused = $this->connect();
        self::assertTrue(\stream_socket_enable_crypto($unused, true, \STREAM_CRYPTO_METHOD_TLS_CLIENT));

        $start = \microtime(true);
        $this->command('stop -g');
        $this->assertClosed($unused);

        $handshake = 0;
        Wait::until(static function () use ($client, &$handshake): bool {
            $handshake = \stream_socket_enable_crypto($client, true, \STREAM_CRYPTO_METHOD_TLS_CLIENT);

            return $handshake !== 0;
        }, self::END_WITHIN);
        self::assertTrue($handshake);
        \stream_set_blocking($client, true);
        $this->request($client, '/pid');
        self::assertStringContainsString('Connection: close', $this->readResponse($client));
        $this->assertStopped($start);
    }

    public function testGracefulStopDoesNotAnswerAPipelinedRequestAfterTheClose(): void
    {
        $this->start();
        $witness = $this->keptAlive();
        $client = $this->connect();
        \fwrite($client, "GET /pid HTTP/1.1\r\n");

        $start = \microtime(true);
        $this->command('stop -g');
        $this->assertClosed($witness);
        \fwrite($client, "Host: localhost\r\n\r\n");
        $this->request($client, '/pid');

        $response = $this->readToEnd($client);
        self::assertSame(1, \substr_count($response, 'HTTP/1.1 200 OK'), $response);
        self::assertStringContainsString('Connection: close', $response);
        $this->assertStopped($start);
    }

    #[TestWith(['/slow', '/\r\n\r\n\d+$/'])]
    #[TestWith(['/stream', '/first .*last\r\n0\r\n\r\n$/s'])]
    public function testGracefulStopLetsARunningResponseFinish(string $path, string $expected): void
    {
        $this->start();
        $client = $this->connect();
        $this->request($client, $path);
        $this->waitForRunningRequest();

        $start = \microtime(true);
        $this->command('stop -g');
        \touch($this->dir . '/release');

        self::assertMatchesRegularExpression($expected, $this->readToEnd($client));
        $this->assertStopped($start);
    }

    #[TestWith(['reload'])]
    #[TestWith(['reload -g'])]
    #[TestWith(['', 2])]
    public function testQueuedConnectionsAreAnsweredAtAReloadWithReusePort(string $command, int $maxRequests = 0): void
    {
        if (\PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Only Linux gives each worker its own listen queue.');
        }

        $this->start(reusePort: true, maxRequests: $maxRequests);
        $idle = $this->keptAlive();
        $slow = $this->connect();
        $this->request($slow, '/slow');
        $this->waitForRunningRequest();

        $queued = [];
        for ($i = 0; $i < self::QUEUED; ++$i) {
            $queued[] = $client = $this->connect();
            $this->request($client, '/pid');
        }
        if ($command !== '') {
            $this->command($command);
            self::assertTrue(Wait::until(fn(): bool => \str_contains($this->log(), 'reloading'), self::END_WITHIN));
        }
        \touch($this->dir . '/release');

        $old = $this->pidIn($this->readResponse($slow));
        foreach ($queued as $client) {
            $response = $this->readResponse($client);
            self::assertStringContainsString('200 OK', $response);
            self::assertStringContainsString('Connection: close', $response);
            self::assertSame($old, $this->pidIn($response));
        }
        $this->assertClosed($idle);
        self::assertTrue(Wait::until(fn(): bool => !\in_array($this->newPid(), [0, $old], true), self::END_WITHIN), 'No new worker answers');
        $this->assertNoKill();
    }

    private function start(bool $reusePort = false, int $maxRequests = 0, string $scheme = 'http'): void
    {
        $probe = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $name = (string) \stream_socket_get_name($probe, false);
        \fclose($probe);
        $this->address = 'tcp://' . $name;
        $context = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]];
        \stream_context_set_default($context);

        $output = ['file', $this->dir . '/server.log', 'a'];
        $server = \proc_open([\PHP_BINARY, self::APP, 'start'], [1 => $output, 2 => $output], $pipes, null, \getenv() + [
            'WMB_DRAIN_DIR' => $this->dir,
            'APP_CACHE_DIR' => $this->dir . '/cache',
            'APP_LOG_DIR' => $this->dir . '/log',
            'WMB_DRAIN_LISTEN' => $scheme . '://' . $name,
            'WMB_DRAIN_REUSE_PORT' => $reusePort ? '1' : '',
            'WMB_DRAIN_MAX_REQUESTS' => (string) $maxRequests,
        ]);
        self::assertIsResource($server);
        $this->server = $server;

        self::assertTrue(Wait::until(fn(): bool => \str_contains($this->log(), '"drain" started') && $this->canConnect(), 30), 'No server: ' . \file_get_contents($this->dir . '/server.log'));
    }

    private function command(string $command): void
    {
        $master = (int) \file_get_contents($this->dir . '/workerman.pid');
        $signal = match ($command) {
            'stop -g' => \SIGQUIT,
            'reload -g' => \SIGUSR2,
            'reload' => \SIGUSR1,
            default => self::fail('Unknown command'),
        };
        self::assertTrue(\posix_kill($master, $signal));
    }

    private function canConnect(): bool
    {
        $client = @\stream_socket_client($this->address, $code, $error, 1.0);

        return $client !== false && \fclose($client);
    }

    private function newPid(): int
    {
        $client = @\stream_socket_client($this->address, $code, $error, 1.0);
        if ($client === false) {
            return 0;
        }
        $this->request($client, '/pid');
        \stream_set_timeout($client, 2);
        $pid = $this->pidIn((string) \fread($client, 8192));
        \fclose($client);

        return $pid;
    }

    private function pidIn(string $response): int
    {
        return \preg_match('/\r\n\r\n(\d+)$/', $response, $matches) === 1 ? (int) $matches[1] : 0;
    }

    /**
     * @return resource
     */
    private function connect()
    {
        $client = \stream_socket_client($this->address, $code, $error, 5.0);
        self::assertIsResource($client);

        return $client;
    }

    /**
     * @return resource
     */
    private function keptAlive()
    {
        $client = $this->connect();
        $this->request($client, '/pid');
        self::assertStringNotContainsString('Connection: close', $this->readResponse($client));

        return $client;
    }

    /**
     * @param resource $client
     */
    private function readResponseOf($client): void
    {
        $this->request($client, '/pid');
        $this->readResponse($client);
    }

    /**
     * @param resource $client
     */
    private function request($client, string $path): void
    {
        @\fwrite($client, "GET {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n");
    }

    /**
     * @param resource $client
     */
    private function readResponse($client): string
    {
        $response = '';
        $deadline = \microtime(true) + self::END_WITHIN;
        while (!$this->isComplete($response)) {
            self::assertLessThan($deadline, \microtime(true), 'No response: ' . \substr($response, 0, 500));
            $read = [$client];
            $write = $except = null;
            if (\stream_select($read, $write, $except, 0, 50_000) === 1) {
                $chunk = (string) @\fread($client, 8192);
                self::assertFalse($chunk === '' && \feof($client), 'The server closed the connection without a response');
                $response .= $chunk;
            }
        }

        return $response;
    }

    private function isComplete(string $response): bool
    {
        $end = \strpos($response, "\r\n\r\n");

        return $end !== false
            && \preg_match('/^Content-Length: (\d+)/mi', $response, $matches) === 1
            && \strlen($response) >= $end + 4 + (int) $matches[1];
    }

    /**
     * @param resource $client
     */
    private function readToEnd($client): string
    {
        $response = '';
        $deadline = \microtime(true) + self::END_WITHIN;
        while (!\feof($client)) {
            self::assertLessThan($deadline, \microtime(true), 'The connection stays open');
            $read = [$client];
            $write = $except = null;
            if (\stream_select($read, $write, $except, 0, 50_000) === 1) {
                $response .= (string) @\fread($client, 1_048_576);
            }
        }

        return $response;
    }

    /**
     * @param resource $client
     */
    private function assertClosed($client): void
    {
        self::assertSame('', $this->readToEnd($client));
    }

    private function assertStopped(float $start): void
    {
        $server = $this->server;
        self::assertNotNull($server);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($server)['running'], self::END_WITHIN), 'The server still runs');
        self::assertLessThan(self::END_WITHIN, \microtime(true) - $start);
        $this->assertNoKill();
    }

    private function assertNoKill(): void
    {
        self::assertStringNotContainsString('exit with status', $this->log());
    }

    private function waitForRunningRequest(): void
    {
        self::assertTrue(Wait::until(function (): bool {
            \clearstatcache();

            return \is_file($this->dir . '/running');
        }, self::END_WITHIN));
    }

    private function log(): string
    {
        return (string) @\file_get_contents($this->dir . '/workerman.log');
    }
}

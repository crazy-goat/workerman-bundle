<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('e2e')]
final class PipelinedResponseE2ETest extends TestCase
{
    use CleansUpOnSignal;

    private const APP = __DIR__ . '/Fixtures/pipeline_app.php';

    private const MIB = 1_048_576;

    private string $dir = '';

    private string $address = '';

    /** @var resource|null */
    private $server;

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->cleanUpOnSignal();
        $this->dir = \sys_get_temp_dir() . '/wmb-pipeline-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir . '/public', 0700, true);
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
     * @return iterable<string, array{string, list<array{string, int}>}>
     */
    public static function pipelines(): iterable
    {
        yield 'after a response that fills the buffer' => ['http', [['text', 8 * self::MIB], ['text', 10], ['text', 10]]];
        yield 'many large responses' => ['http', [['text', 3 * self::MIB], ['text', 3 * self::MIB], ['text', 3 * self::MIB]]];
        yield 'small file after a full buffer' => ['http', [['text', 8 * self::MIB], ['file', 1000], ['text', 10]]];
        yield 'during a file download' => ['http', [['file', 8 * self::MIB], ['text', 10], ['text', 10]]];
        yield 'between two file downloads' => ['http', [['file', 3 * self::MIB], ['file', 3 * self::MIB], ['text', 10]]];
        yield 'stream after a full buffer' => ['http', [['text', 8 * self::MIB], ['stream', 1000], ['text', 10]]];
        yield 'over TLS' => ['https', [['text', 8 * self::MIB], ['text', 10], ['file', 8 * self::MIB], ['text', 10]]];
    }

    /**
     * @param list<array{string, int}> $requests
     */
    #[DataProvider('pipelines')]
    public function testEveryPipelinedRequestGetsItsOwnResponse(string $scheme, array $requests): void
    {
        $this->start($scheme);
        $client = $this->connect();

        $pipeline = '';
        foreach ($requests as $number => [$route, $size]) {
            $pipeline .= \sprintf("GET /%s?id=%d&size=%d HTTP/1.1\r\nHost: localhost\r\n\r\n", $route, $number, $size);
        }
        \fwrite($client, $pipeline);
        \usleep(500_000);

        $buffer = '';
        foreach ($requests as $number => [$route, $size]) {
            $body = $this->readResponse($client, $buffer);
            $expected = \str_repeat(['text' => (string) $number, 'file' => 'f', 'stream' => 's'][$route], $size);

            self::assertSame(\strlen($expected), \strlen($body), 'response ' . $number);
            self::assertSame(\md5($expected), \md5($body), 'response ' . $number);
        }
        self::assertSame('', $buffer);
    }

    public function testAClientThatDoesNotReadIsClosedAndCostsNoMoreMemory(): void
    {
        $this->start('http', ['WMB_PIPELINE_TIMEOUT' => '3']);
        $before = $this->memory();
        $client = $this->connect();
        stream_set_blocking($client, false);
        $request = $this->paddedRequest(self::MIB);
        $pipeline = str_repeat($request, intdiv(3 * self::MIB, strlen($request)));

        $written = 0;
        for ($i = 0; $i < 50 && $written < strlen($pipeline); ++$i) {
            $written += (int) @fwrite($client, substr($pipeline, $written, 65536));
            usleep(10_000);
        }

        self::assertLessThan($before + 8 * self::MIB, $this->memory());
        sleep(9);
        stream_set_blocking($client, true);
        $received = '';
        while (($chunk = (string) @fread($client, 1 << 16)) !== '') {
            $received .= $chunk;
        }

        self::assertTrue(feof($client), 'The server did not close the connection');
        self::assertLessThan(intdiv(strlen($pipeline), strlen($request)), substr_count($received, 'HTTP/1.1 200 '));
    }

    public function testAnUnreadPipelineAboveThePackageLimitEndsWithAClose(): void
    {
        $this->start('http', ['WMB_PIPELINE_MAX_PACKAGE' => '100000']);
        $client = $this->connect();
        $request = $this->paddedRequest(2 * self::MIB);
        fwrite($client, str_repeat($request, 60));

        $buffer = '';
        $responses = 0;
        while (($chunk = (string) @fread($client, 1 << 16)) !== '') {
            $buffer .= $chunk;
            while (($end = strpos($buffer, "\r\n\r\n")) !== false && strlen($buffer) >= $end + 4 + 2 * self::MIB) {
                self::assertSame(md5(str_repeat('1', 2 * self::MIB)), md5(substr($buffer, $end + 4, 2 * self::MIB)));
                $buffer = substr($buffer, $end + 4 + 2 * self::MIB);
                ++$responses;
            }
        }

        fwrite(STDERR, "responses $responses rest " . strlen($buffer) . " eof " . (int) feof($client));
        self::assertTrue(feof($client), 'The server did not close the connection');
        self::assertSame('', $buffer, 'The last response is cut');
        self::assertGreaterThan(0, $responses);
        self::assertLessThan(60, $responses);
    }

    /**
     * @return iterable<string, array{string, string, string, list<string>}>
     */
    public static function closingDownloads(): iterable
    {
        yield 'Connection: close' => ['http', '/download', '1.1', ['Connection: close']];
        yield 'HTTP/1.0' => ['http', '/download', '1.0', []];
        yield 'static file, Connection: close' => ['http', '/big.bin', '1.1', ['Connection: close']];
        yield 'static file, HTTP/1.0' => ['http', '/big.bin', '1.0', []];
        yield 'x_sendfile' => ['http', '/sendfile', '1.1', ['Connection: close']];
        yield 'large range' => ['http', '/download', '1.1', ['Connection: close', 'Range: bytes=1000-9000999']];
        yield 'large range, HTTP/1.0' => ['http', '/download', '1.0', ['Range: bytes=1000-9000999']];
        yield 'over TLS' => ['https', '/download', '1.1', ['Connection: close']];
    }

    /**
     * @param list<string> $headers
     */
    #[DataProvider('closingDownloads')]
    public function testALargeFileIsCompleteBeforeTheConnectionCloses(string $scheme, string $path, string $version, array $headers): void
    {
        $content = $this->bigFile(50 * self::MIB);
        if (str_contains(implode('', $headers), 'Range: ')) {
            $content = substr($content, 1000, 9_000_000);
        }
        $this->start($scheme);
        $client = $this->connect();

        fwrite($client, implode("\r\n", ["GET {$path} HTTP/{$version}", 'Host: localhost', ...$headers]) . "\r\n\r\n");
        usleep(500_000);
        $received = (string) stream_get_contents($client);

        self::assertTrue(feof($client), 'The server did not close the connection');
        $body = substr($received, (int) strpos($received, "\r\n\r\n") + 4);
        self::assertSame(strlen($content), strlen($body));
        self::assertSame(hash('sha256', $content), hash('sha256', $body));
    }

    public function testADrainingWorkerSendsTheWholeFileAndThenCloses(): void
    {
        $content = $this->bigFile(50 * self::MIB);
        $this->start('http');
        $client = $this->connect();
        fwrite($client, "GET /drain HTTP/1.1\r\nHost: localhost\r\n\r\n");
        self::assertStringContainsString("Connection: close\r\n", (string) stream_get_contents($client));

        $client = $this->connect();
        fwrite($client, "GET /download HTTP/1.1\r\nHost: localhost\r\n\r\n");
        usleep(500_000);
        $received = (string) stream_get_contents($client);

        self::assertTrue(feof($client), 'The server did not close the connection');
        self::assertSame(hash('sha256', $content), hash('sha256', substr($received, (int) strpos($received, "\r\n\r\n") + 4)));
    }

    public function testALargeRangeDoesNotKeepALaterCloseOpen(): void
    {
        $this->bigFile(8 * self::MIB);
        $this->start('http');
        $client = $this->connect();
        fwrite($client, "GET /download HTTP/1.1\r\nHost: localhost\r\nRange: bytes=0-3999999\r\n\r\n");
        usleep(300_000);
        $received = '';
        while (strlen($received) < 4_000_000 || strlen($received) - strpos($received, "\r\n\r\n") - 4 < 4_000_000) {
            $this->readMore($client, $received);
        }

        fwrite($client, sprintf("GET /text?id=1&size=%d HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n", 8 * self::MIB));
        usleep(500_000);
        $received = (string) stream_get_contents($client);

        self::assertSame(8 * self::MIB, strlen($received) - strpos($received, "\r\n\r\n") - 4);
        self::assertTrue(feof($client), 'The server did not close the connection');
    }

    /**
     * @return iterable<string, array{bool, array<string, string>}>
     */
    public static function abandonedDownloads(): iterable
    {
        yield 'the client disconnects' => [true, []];
        yield 'the client stops reading' => [false, []];
        yield 'the client stops reading, no keep-alive timeout' => [false, ['WMB_PIPELINE_KEEPALIVE' => '0']];
    }

    /**
     * @param array<string, string> $environment
     */
    #[DataProvider('abandonedDownloads')]
    public function testAnAbandonedClosingDownloadIsEndedAndItsFileIsClosed(bool $disconnect, array $environment): void
    {
        $this->bigFile(50 * self::MIB);
        $this->start('http', ['WMB_PIPELINE_TIMEOUT' => '2', ...$environment]);
        $client = $this->connect();
        fwrite($client, "GET /download HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        usleep(500_000);
        self::assertStringStartsWith('1', $this->get('/handles'));

        if ($disconnect) {
            fclose($client);
        }

        self::assertTrue(Wait::until(fn(): bool => $this->get('/handles') === '0', 15), 'The file stayed open');
        if (!$disconnect) {
            $received = (string) stream_get_contents($client);
            self::assertTrue(feof($client), 'The server did not close the connection');
            self::assertLessThan(50 * self::MIB, strlen($received));
        }
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function dataSentDuringAClosingDownload(): iterable
    {
        $data = ['a second request' => "GET /text?id=1&size=10 HTTP/1.1\r\nHost: localhost\r\n\r\n", 'a CRLF' => "\r\n"];
        foreach ($data as $name => $late) {
            yield $name => ['http', $late, 50 * self::MIB];
            yield $name . ', the smallest file sent in parts' => ['http', $late, 2 * self::MIB];
            yield $name . ', a file sent in one write' => ['http', $late, self::MIB];
            yield $name . ' over TLS' => ['https', $late, 50 * self::MIB];
        }
    }

    #[DataProvider('dataSentDuringAClosingDownload')]
    public function testDataSentDuringAClosingDownloadDoesNotCutItOrKeepItOpen(string $scheme, string $late, int $size): void
    {
        $content = $this->bigFile($size);
        $this->start($scheme);
        $client = $this->connect();
        fwrite($client, "GET /download HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        usleep(300_000);
        fwrite($client, $late);
        usleep(200_000);

        [$received, $errors] = $this->readToTheEnd($client);

        self::assertSame([], $errors);
        self::assertTrue(feof($client), 'The server did not close the connection');
        $body = substr($received, (int) strpos($received, "\r\n\r\n") + 4);
        self::assertSame(strlen($content), strlen($body));
        self::assertSame(hash('sha256', $content), hash('sha256', $body));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function schemes(): iterable
    {
        yield 'http' => ['http'];
        yield 'over TLS' => ['https'];
    }

    #[DataProvider('schemes')]
    public function testAClientThatNeverClosesDoesNotKeepTheConnectionWithoutTimeouts(string $scheme): void
    {
        $this->bigFile(8 * self::MIB);
        $this->start($scheme, ['WMB_PIPELINE_TIMEOUT' => '0', 'WMB_PIPELINE_KEEPALIVE' => '0']);
        $client = $this->connect();
        fwrite($client, "GET /download HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        $this->readToTheEnd($client);

        self::assertTrue(Wait::until(fn(): bool => $this->get('/connections') === '1', 10), 'The connection stayed open');
    }

    public function testAGracefulStopLetsAClosingDownloadFinish(): void
    {
        $content = $this->bigFile(50 * self::MIB);
        $this->start('http');
        $client = $this->connect();
        fwrite($client, "GET /download HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        usleep(500_000);
        $server = $this->server;
        self::assertIsResource($server);

        proc_terminate($server, \SIGQUIT);
        usleep(500_000);
        [$received] = $this->readToTheEnd($client);

        self::assertSame(hash('sha256', $content), hash('sha256', substr($received, (int) strpos($received, "\r\n\r\n") + 4)));
        self::assertTrue(Wait::until(static fn(): bool => !proc_get_status($server)['running'], 10), 'The server did not stop');
    }

    public function testAGracefulStopDoesNotHangOnAStalledClosingDownload(): void
    {
        $this->bigFile(50 * self::MIB);
        $this->start('http', ['WMB_PIPELINE_STOP_TIMEOUT' => '2']);
        $client = $this->connect();
        fwrite($client, "GET /download HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        usleep(500_000);
        $server = $this->server;
        self::assertIsResource($server);

        proc_terminate($server, \SIGQUIT);

        self::assertTrue(Wait::until(static fn(): bool => !proc_get_status($server)['running'], 15), 'The server did not stop');
        [$received] = $this->readToTheEnd($client);
        self::assertLessThan(50 * self::MIB, strlen($received));
    }

    /**
     * @param resource $client
     * @return array{string, list<string>}
     */
    private function readToTheEnd($client): array
    {
        $errors = [];
        set_error_handler(static function (int $severity, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });
        try {
            $received = (string) stream_get_contents($client);
        } finally {
            restore_error_handler();
        }

        return [$received, $errors];
    }

    private function bigFile(int $size): string
    {
        $content = '';
        for ($i = 0; strlen($content) < $size; ++$i) {
            $content .= hash('sha512', (string) $i, true);
        }
        $content = substr($content, 0, $size);
        file_put_contents($this->dir . '/public/big.bin', $content);

        return $content;
    }

    private function get(string $path): string
    {
        $client = $this->connect();
        fwrite($client, "GET {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $buffer = '';
        $body = $this->readResponse($client, $buffer);
        fclose($client);

        return $body;
    }

    private function paddedRequest(int $size): string
    {
        return sprintf("GET /text?id=1&size=%d HTTP/1.1\r\nHost: localhost\r\nX-Padding: %s\r\n\r\n", $size, str_repeat('a', 8000));
    }

    private function memory(): int
    {
        $client = $this->connect();
        fwrite($client, "GET /memory HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $buffer = '';
        $body = $this->readResponse($client, $buffer);
        fclose($client);

        return (int) $body;
    }

    /**
     * @param resource $client
     */
    private function readResponse($client, string &$buffer): string
    {
        while (($end = \strpos($buffer, "\r\n\r\n")) === false) {
            $this->readMore($client, $buffer);
        }
        $head = \substr($buffer, 0, $end);
        $buffer = \substr($buffer, $end + 4);
        self::assertStringStartsWith('HTTP/1.1 200 ', $head);

        if (\preg_match('/^Content-Length: (\d+)/mi', $head, $matches) === 1) {
            while (\strlen($buffer) < (int) $matches[1]) {
                $this->readMore($client, $buffer);
            }
            $body = \substr($buffer, 0, (int) $matches[1]);
            $buffer = \substr($buffer, (int) $matches[1]);

            return $body;
        }

        $body = '';
        do {
            while (($line = \strpos($buffer, "\r\n")) === false) {
                $this->readMore($client, $buffer);
            }
            $length = (int) \hexdec(\substr($buffer, 0, $line));
            while (\strlen($buffer) < $line + 4 + $length) {
                $this->readMore($client, $buffer);
            }
            $body .= \substr($buffer, $line + 2, $length);
            $buffer = \substr($buffer, $line + 4 + $length);
        } while ($length > 0);

        return $body;
    }

    /**
     * @param resource $client
     */
    private function readMore($client, string &$buffer): void
    {
        $chunk = (string) @\fread($client, 1 << 16);
        self::assertNotSame('', $chunk, 'The response did not arrive: ' . \substr($buffer, 0, 200));
        $buffer .= $chunk;
    }

    /**
     * @return resource
     */
    private function connect()
    {
        $context = \stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $client = @\stream_socket_client($this->address, $code, $error, 5.0, \STREAM_CLIENT_CONNECT, $context);
        self::assertIsResource($client, (string) $error);
        \stream_set_timeout($client, 5);

        return $client;
    }

    /**
     * @param array<string, string> $environment
     */
    private function start(string $scheme, array $environment = []): void
    {
        if ($scheme === 'https') {
            TlsTestCertificates::create($this->dir, 'unused');
        }

        $probe = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $port = (int) \substr((string) \strrchr((string) \stream_socket_get_name($probe, false), ':'), 1);
        \fclose($probe);
        $this->address = ($scheme === 'https' ? 'tls' : 'tcp') . '://127.0.0.1:' . $port;

        $output = ['file', $this->dir . '/server.log', 'a'];
        $server = \proc_open(
            [\PHP_BINARY, self::APP, 'start'],
            [1 => $output, 2 => $output],
            $pipes,
            null,
            [
                ...\getenv(),
                ...$environment,
                'APP_CACHE_DIR' => $this->dir . '/cache',
                'WMB_PIPELINE_DIR' => $this->dir,
                'WMB_PIPELINE_LISTEN' => $scheme . '://127.0.0.1:' . $port,
            ],
        );
        self::assertIsResource($server);
        $this->server = $server;

        self::assertTrue(
            Wait::until(fn(): bool => \str_contains((string) @\file_get_contents($this->dir . '/workerman.log'), '"pipeline" started'), 30),
            'No start: ' . \file_get_contents($this->dir . '/server.log'),
        );
        self::assertTrue(Wait::until(static function () use ($port): bool {
            $client = @\stream_socket_client('tcp://127.0.0.1:' . $port, $code, $error, 0.2);

            return $client !== false && \fclose($client);
        }, 10));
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

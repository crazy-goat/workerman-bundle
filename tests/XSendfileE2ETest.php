<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1017
 */
#[Group('e2e')]
#[CoversNothing]
final class XSendfileE2ETest extends TestCase
{
    use CleansUpOnSignal;

    private const APP = __DIR__ . '/Fixtures/x_sendfile_app.php';

    private const CONTENT = '0123456789abcdefghij';

    private const BIG_SIZE = 8 * 1024 * 1024;

    private string $dir = '';

    private int $port = 0;

    private bool $started = false;

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->cleanUpOnSignal();
        $dir = \sys_get_temp_dir() . '/wmb1017-' . \bin2hex(\random_bytes(4));
        \mkdir($dir . '/private', 0700, true);
        \mkdir($dir . '/public', 0700);
        $this->dir = (string) \realpath($dir);
        \file_put_contents($this->dir . '/private/report.txt', self::CONTENT);
        \file_put_contents($this->dir . '/private/big.bin', \str_repeat('0123456789abcdef', self::BIG_SIZE / 16));
        \file_put_contents($this->dir . '/public/static.txt', 'static file');
        \file_put_contents($this->dir . '/secret.txt', 'top secret');
        \symlink($this->dir . '/secret.txt', $this->dir . '/private/link.txt');
        $this->port = $this->freePort();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->restoreSignalHandlers();
    }

    public function testSendsFilesFromTheRootsOnly(): void
    {
        $this->start(true);
        $file = $this->dir . '/private/report.txt';

        $response = $this->send($file, 'GET', ['Accept-Encoding: gzip']);
        self::assertSame(200, $response['status']);
        self::assertSame(self::CONTENT, $response['body']);
        self::assertArrayNotHasKey('x-sendfile', $response['headers']);
        self::assertArrayNotHasKey('content-encoding', $response['headers']);
        self::assertSame((string) \strlen(self::CONTENT), $response['headers']['content-length']);
        self::assertEqualsIgnoringCase('text/plain; charset=utf-8', $response['headers']['content-type']);
        self::assertSame('attachment; filename="report.txt"', $response['headers']['content-disposition']);
        self::assertSame('"app-etag"', $response['headers']['etag']);
        self::assertStringContainsString('max-age=60', $response['headers']['cache-control']);
        self::assertStringContainsString('private', $response['headers']['cache-control']);
        self::assertStringStartsWith('seen=1', $response['headers']['set-cookie']);
        self::assertStringNotContainsString($this->dir, $response['raw']);

        $head = $this->send($file, 'HEAD');
        self::assertSame(200, $head['status']);
        self::assertSame((string) \strlen(self::CONTENT), $head['headers']['content-length']);
        self::assertSame('', $head['body']);
        self::assertArrayNotHasKey('x-sendfile', $head['headers']);

        $range = $this->send($file, 'GET', ['Range: bytes=2-5']);
        self::assertSame(206, $range['status']);
        self::assertSame('2345', $range['body']);
        self::assertSame('bytes 2-5/20', $range['headers']['content-range']);

        $suffix = $this->send($file, 'GET', ['Range: bytes=-3']);
        self::assertSame(206, $suffix['status']);
        self::assertSame('hij', $suffix['body']);

        $several = $this->send($file, 'GET', ['Range: bytes=0-1,3-4']);
        self::assertSame(200, $several['status']);
        self::assertSame(self::CONTENT, $several['body']);

        $unsatisfiable = $this->send($file, 'GET', ['Range: bytes=99-200']);
        self::assertSame(416, $unsatisfiable['status']);
        self::assertSame('', $unsatisfiable['body']);
        self::assertSame('bytes */20', $unsatisfiable['headers']['content-range']);
        self::assertArrayNotHasKey('x-sendfile', $unsatisfiable['headers']);

        self::assertSame(206, $this->send($file, 'GET', ['Range: bytes=0-0', 'If-Range: "app-etag"'])['status']);
        self::assertSame(200, $this->send($file, 'GET', ['Range: bytes=0-0', 'If-Range: "old"'])['status']);

        $refused = [
            $this->dir . '/secret.txt',
            $this->dir . '/private/../secret.txt',
            $this->dir . '/private/%2e%2e/secret.txt',
            $this->dir . '/private/link.txt',
            $this->dir . '/private/missing.txt',
            $this->dir . '/private',
            'private/report.txt',
            'php://filter/resource=' . $file,
            '',
        ];
        foreach ($refused as $path) {
            foreach (['GET', 'HEAD'] as $method) {
                $response = $this->send($path, $method, ['Range: bytes=0-3']);
                self::assertSame(404, $response['status'], $path);
                self::assertSame($method === 'GET' ? 'Not Found' : '', $response['body'], $path);
                self::assertArrayNotHasKey('x-sendfile', $response['headers'], $path);
                self::assertStringNotContainsString($this->dir, $response['raw'], $path);
            }
        }

        foreach ([204, 302, 304, 500] as $status) {
            $response = $this->send($file, 'GET', [], ['status' => $status]);
            self::assertSame($status, $response['status']);
            self::assertSame('', $response['body']);
            self::assertArrayNotHasKey('x-sendfile', $response['headers']);
        }
        self::assertSame(self::CONTENT, $this->send($file, 'GET', [], ['body' => 'replaced'])['body']);

        foreach (['X-Sendfile', 'X-Accel-Redirect', 'X-LIGHTTPD-send-file'] as $type) {
            $response = $this->request('GET', '/binary', ['X-Sendfile-Type: ' . $type, 'X-Accel-Mapping: ' . $this->dir . '=/x']);
            self::assertSame(200, $response['status'], $type);
            self::assertSame(self::CONTENT, $response['body'], $type);
            self::assertStringNotContainsString($this->dir, $response['raw'], $type);
        }

        $handOff = $this->request('GET', '/hand-off');
        self::assertSame(self::CONTENT, $handOff['body']);
        self::assertArrayNotHasKey('x-sendfile', $handOff['headers']);

        $temporary = $this->request('GET', '/temporary');
        self::assertSame('temporary file', $temporary['body']);
        self::assertArrayNotHasKey('x-sendfile', $temporary['headers']);
        self::assertTrue(Wait::until(function (): bool {
            \clearstatcache();

            return !\file_exists($this->dir . '/temporary');
        }, 5), 'deleteFileAfterSend must still delete the file');

        self::assertSame('static file', $this->request('GET', '/static.txt')['body']);
        self::assertStringContainsString("/send\n", (string) \file_get_contents($this->dir . '/terminated'));
    }

    public function testMovedRootSymlinkCountsOnlyAfterAReload(): void
    {
        \rename($this->dir . '/private', $this->dir . '/release-1');
        \mkdir($this->dir . '/release-2', 0700);
        \file_put_contents($this->dir . '/release-2/report.txt', 'second release');
        \symlink($this->dir . '/release-1', $this->dir . '/private');
        $this->start(true);
        $current = $this->dir . '/private/report.txt';
        self::assertSame(self::CONTENT, $this->send($current)['body']);

        \unlink($this->dir . '/private');
        \symlink($this->dir . '/release-2', $this->dir . '/private');

        self::assertSame(404, $this->send($current)['status']);
        self::assertSame(404, $this->send($this->dir . '/release-2/report.txt')['status']);
        self::assertSame(self::CONTENT, $this->send($this->dir . '/release-1/report.txt')['body']);

        $this->console(['reload'], true);

        self::assertTrue(Wait::until(fn(): bool => $this->send($current)['body'] === 'second release', 15), 'A reload must use the new target');
        self::assertSame(404, $this->send($this->dir . '/release-1/report.txt')['status']);
    }

    public function testBigFileReachesASlowClientAndTheConnectionStaysOpen(): void
    {
        $this->start(true);
        $connection = $this->connect();
        $path = '/send?path=' . \rawurlencode($this->dir . '/private/big.bin');

        \fwrite($connection, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
        \usleep(500_000);
        $response = $this->read($connection, 'GET');
        self::assertSame(200, $response['status']);
        self::assertSame(self::BIG_SIZE, \strlen($response['body']));
        self::assertSame(\md5_file($this->dir . '/private/big.bin'), \md5($response['body']));

        \fwrite($connection, "GET /static.txt HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
        self::assertSame('static file', $this->read($connection, 'GET')['body']);
        \fclose($connection);
    }

    public function testWithTheOptionOffTheHeaderGoesOutAsBefore(): void
    {
        $this->start(false);
        $file = $this->dir . '/private/report.txt';

        $response = $this->send($file);
        self::assertSame(200, $response['status']);
        self::assertSame('', $response['body']);
        self::assertSame($file, $response['headers']['x-sendfile']);

        $handOff = $this->request('GET', '/binary', ['X-Sendfile-Type: X-Sendfile']);
        self::assertSame($file, $handOff['headers']['x-sendfile']);
        self::assertSame('', $handOff['body']);
    }

    private function cleanUp(): void
    {
        if ($this->started) {
            $this->started = false;
            $this->console(['stop'], true);
        }
        if ($this->dir !== '' && \is_dir($this->dir)) {
            \exec('rm -rf ' . \escapeshellarg($this->dir));
        }
    }

    private function start(bool $enabled): void
    {
        $this->started = true;
        $output = $this->console(['start', '-d'], $enabled);

        self::assertTrue(Wait::until(function (): bool {
            $socket = @\fsockopen('127.0.0.1', $this->port, $errorCode, $errorMessage, 0.2);
            if ($socket === false) {
                return false;
            }
            \fclose($socket);

            return true;
        }, 20), 'The server did not start: ' . $output);
    }

    /**
     * @param list<string> $arguments
     */
    private function console(array $arguments, bool $enabled): string
    {
        $output = $this->dir . '/command.log';
        $process = \proc_open(
            [\PHP_BINARY, self::APP, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            [
                ...\getenv(),
                'APP_CACHE_DIR' => $this->dir . '/cache',
                'WMB_XS_DIR' => $this->dir,
                'WMB_XS_LISTEN' => 'http://127.0.0.1:' . $this->port,
                'WMB_XS_ENABLED' => $enabled ? '1' : '0',
            ],
        );
        self::assertIsResource($process);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 20), 'The command did not finish');
        \proc_close($process);

        return (string) \file_get_contents($output);
    }

    /**
     * @param list<string> $headers
     * @param array<string, int|string> $query
     * @return array{status: int, headers: array<string, string>, body: string, raw: string}
     */
    private function send(string $path, string $method = 'GET', array $headers = [], array $query = []): array
    {
        return $this->request($method, '/send?' . \http_build_query(['path' => $path] + $query), $headers);
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, headers: array<string, string>, body: string, raw: string}
     */
    private function request(string $method, string $target, array $headers = []): array
    {
        $connection = $this->connect();
        $lines = [$method . ' ' . $target . ' HTTP/1.1', 'Host: 127.0.0.1', ...$headers];
        \fwrite($connection, \implode("\r\n", $lines) . "\r\n\r\n");
        $response = $this->read($connection, $method);
        \fclose($connection);

        return $response;
    }

    /**
     * @return resource
     */
    private function connect()
    {
        $connection = \fsockopen('127.0.0.1', $this->port, $errorCode, $errorMessage, 5);
        self::assertIsResource($connection, $errorMessage);
        \stream_set_timeout($connection, 10);

        return $connection;
    }

    /**
     * @param resource $connection
     * @return array{status: int, headers: array<string, string>, body: string, raw: string}
     */
    private function read($connection, string $method): array
    {
        $raw = (string) \fgets($connection);
        self::assertMatchesRegularExpression('#^HTTP/1\.1 \d{3} #', $raw);
        $status = (int) \substr($raw, 9, 3);

        $headers = [];
        while (($line = (string) \fgets($connection)) !== '' && $line !== "\r\n") {
            $raw .= $line;
            [$name, $value] = \explode(':', $line, 2);
            $headers[\strtolower($name)] = \trim($value);
        }

        $length = $method === 'HEAD' || $status === 204 || $status === 304 ? 0 : (int) ($headers['content-length'] ?? 0);
        $body = $length > 0 ? (string) \stream_get_contents($connection, $length) : '';

        return ['status' => $status, 'headers' => $headers, 'body' => $body, 'raw' => $raw . $body];
    }

    private function freePort(): int
    {
        $socket = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($socket);
        $name = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);

        return (int) \substr($name, (int) \strrpos($name, ':') + 1);
    }
}

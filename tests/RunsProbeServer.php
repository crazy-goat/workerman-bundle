<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Util\Wait;

trait RunsProbeServer
{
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
        $this->dir = \sys_get_temp_dir() . '/wmb-' . \bin2hex(\random_bytes(4));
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
     * @param array<string, string> $environment
     */
    private function start(array $environment = [], bool $unixSocket = false): void
    {
        $listen = 'http+unix://' . $this->dir . '/s.sock';
        $this->address = 'unix://' . $this->dir . '/s.sock';
        if (!$unixSocket) {
            $probe = \stream_socket_server(TestPorts::freeAddress());
            self::assertIsResource($probe);
            $port = (int) \substr((string) \strrchr((string) \stream_socket_get_name($probe, false), ':'), 1);
            \fclose($probe);
            $listen = 'http://127.0.0.1:' . $port;
            $this->address = 'tcp://127.0.0.1:' . $port;
        }

        $output = ['file', $this->dir . '/server.log', 'a'];
        $server = \proc_open(
            [\PHP_BINARY, __DIR__ . '/Fixtures/probe_app.php', 'start'],
            [1 => $output, 2 => $output],
            $pipes,
            null,
            [
                ...\getenv(),
                'APP_CACHE_DIR' => $this->dir . '/cache',
                'WMB_PROBE_DIR' => $this->dir,
                'WMB_PROBE_LISTEN' => $listen,
                'WMB_PROBE_PROXY' => '0',
                'WMB_PROBE_MAX_REQUESTS' => '1000',
                'WMB_PROBE_TRUSTED' => '',
                'WMB_PROBE_ACCESS_LOG' => '',
                'WMB_PROBE_LOG_HEALTH' => '1',
                ...$environment,
            ],
        );
        self::assertIsResource($server);
        $this->server = $server;

        self::assertTrue(
            Wait::until(function () use ($server): bool {
                self::assertTrue(\proc_get_status($server)['running'], 'No start: ' . \file_get_contents($this->dir . '/server.log'));
                if (!\str_contains((string) @\file_get_contents($this->dir . '/workerman.log'), '"probed" started')) {
                    return false;
                }
                $client = @\stream_socket_client($this->address, $code, $error, 0.2);

                return $client !== false && \fclose($client);
            }, 30),
            'No start: ' . \file_get_contents($this->dir . '/server.log'),
        );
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

    /**
     * @return resource
     */
    private function connect()
    {
        $client = \stream_socket_client($this->address, $code, $error, 5.0);
        self::assertIsResource($client);
        \stream_set_timeout($client, 10);

        return $client;
    }

    /**
     * @param resource $client
     * @return array{head: string, body: string}
     */
    private function read($client, bool $head = false): array
    {
        $headers = '';
        while (!\str_ends_with($headers, "\r\n\r\n")) {
            $line = \fgets($client);
            self::assertIsString($line, 'The connection closed after: ' . $headers);
            $headers .= $line;
        }

        $body = '';
        if (!$head && \preg_match('/^Content-Length: (\d+)/mi', $headers, $matches) === 1) {
            while (\strlen($body) < (int) $matches[1]) {
                $chunk = \fread($client, \max(1, (int) $matches[1] - \strlen($body)));
                self::assertNotEmpty($chunk);
                $body .= $chunk;
            }
        }

        return ['head' => $headers, 'body' => $body];
    }

    /**
     * @param resource|null $client
     * @return array{head: string, body: string}
     */
    private function request(string $method, string $target, string $headers = '', $client = null): array
    {
        $client ??= $this->connect();
        \fwrite($client, "{$method} {$target} HTTP/1.1\r\nHost: localhost\r\n{$headers}\r\n");

        return $this->read($client, $method === 'HEAD');
    }
}

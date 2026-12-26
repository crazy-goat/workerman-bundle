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
    private const APP = __DIR__ . '/Fixtures/connection_limit_app.php';

    private const MAX = 3;

    private string $dir = '';

    private string $listen = '';

    private string $address = '';

    private int $keepaliveTimeout = 60;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/wmb1002-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        if (\is_file($this->dir . '/workerman.pid')) {
            $this->command(['stop']);
        }

        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function transports(): iterable
    {
        yield 'tcp' => ['http'];
        yield 'tls' => ['https'];
        yield 'unix socket' => ['http+unix'];
    }

    #[DataProvider('transports')]
    public function testAFullWorkerAcceptsAgainAfterAConnectionCloses(string $scheme): void
    {
        $this->start($scheme);
        $held = $this->fill();

        $waiting = $this->assertNotAccepted();

        $this->closeOne($held);
        $held[] = $this->assertServed($waiting);

        $second = $this->assertNotAccepted();
        $this->closeOne($held);
        $this->assertServed($second);
    }

    #[DataProvider('transports')]
    public function testBrokenConnectionsDoNotStayInTheCount(string $scheme): void
    {
        $this->start($scheme);

        for ($i = 0; $i < 4 * self::MAX; ++$i) {
            $client = $this->connect('tcp');
            if ($i % 2 === 0) {
                \fwrite($client, "not a TLS handshake and not an HTTP request\r\n\r\n");
            }
            \fclose($client);
        }

        $held = $this->fill();
        $waiting = $this->assertNotAccepted();
        $this->closeOne($held);
        $this->assertServed($waiting);
    }

    public function testTheIdleTimeoutFreesAFullWorker(): void
    {
        $this->keepaliveTimeout = 4;
        $this->start('http');
        $held = $this->fill();

        $this->assertServed($this->assertNotAccepted());
        self::assertCount(self::MAX, $held);
    }

    public function testReloadAndStopOfAFullWorker(): void
    {
        $this->start('http');
        $held = $this->fill();
        $pid = $this->pidOf($held[0]);

        $waiting = $this->assertNotAccepted();
        $this->command(['reload']);
        self::assertNotSame($pid, $this->readPid($waiting), 'The new worker must take the waiting client');
        \fclose($waiting);
        \array_map(\fclose(...), $held);

        $held = $this->fill();
        $pid = $this->pidOf($held[0]);
        $waiting = $this->assertNotAccepted();
        $this->command(['reload', '-g']);
        $this->closeOne($held);
        self::assertFalse($this->hasResponse($waiting, 1.0), 'A stopping worker must not accept again');
        \array_map(\fclose(...), $held);
        self::assertNotSame($pid, $this->readPid($waiting), 'The new worker must take the waiting client');
        \fclose($waiting);

        foreach ([['stop'], ['stop', '-g']] as $stop) {
            $held = $this->fill();
            $waiting = $this->assertNotAccepted();
            if ($stop === ['stop', '-g']) {
                \array_map(\fclose(...), $held);
            }
            $this->command($stop);
            self::assertTrue(Wait::until(fn(): bool => !\is_file($this->dir . '/workerman.pid'), 15), \implode(' ', $stop));
            \fclose($waiting);
            if ($stop === ['stop']) {
                $this->command(['start', '-d']);
                self::assertTrue(Wait::until($this->isUp(...), 15));
            }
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

        $output = $this->command(['start', '-d']);

        self::assertTrue(Wait::until($this->isUp(...), 15), 'No response: ' . $output);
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
    private function fill(): array
    {
        $held = [];
        for ($i = 0; $i < self::MAX; ++$i) {
            $client = $this->connect();
            $this->request($client);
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
            self::assertSame(0, $this->handshake($client, 1.0), 'The TLS handshake must wait');

            return $client;
        }
        $this->request($client);
        self::assertFalse($this->hasResponse($client, 1.0), 'A full worker must not accept');

        return $client;
    }

    /**
     * @param resource $client
     * @return resource
     */
    private function assertServed($client)
    {
        if (\str_starts_with($this->address, 'tls://')) {
            self::assertTrue($this->handshake($client, 10.0), 'The TLS handshake did not finish');
            \stream_set_blocking($client, true);
            $this->request($client);
        }
        $this->readPid($client);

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
    private function request($client): void
    {
        @\fwrite($client, "GET /pid HTTP/1.1\r\nHost: localhost\r\n\r\n");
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
        $response = '';
        $deadline = \microtime(true) + 15;
        while (\preg_match('/\r\n\r\n(\d+)$/', $response, $matches) !== 1) {
            self::assertLessThan($deadline, \microtime(true), 'No response: ' . $response);
            if ($this->hasResponse($client, 0.2)) {
                $chunk = (string) \fread($client, 8192);
                self::assertFalse($chunk === '' && \feof($client), 'The server closed the connection');
                $response .= $chunk;
            }
        }

        return (int) $matches[1];
    }

    /**
     * @param list<string> $arguments
     */
    private function command(array $arguments): string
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
                'WMB_LIMIT_DIR' => $this->dir,
                'WMB_LIMIT_LISTEN' => $this->listen,
                'WMB_LIMIT_MAX' => (string) self::MAX,
                'WMB_LIMIT_KEEPALIVE' => (string) $this->keepaliveTimeout,
            ],
        );
        self::assertIsResource($process);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 40), 'The command did not finish');
        \proc_close($process);

        return (string) \file_get_contents($output);
    }
}

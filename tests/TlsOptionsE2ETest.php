<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/923
 */
#[Group('e2e')]
final class TlsOptionsE2ETest extends TestCase
{
    use CleansUpOnSignal;

    private const CONSOLE = __DIR__ . '/Fixtures/tls_console.php';

    private const PASSPHRASE = 'e2e-passphrase-that-must-not-appear';

    private string $dir = '';

    private string $address = '';

    /** @var resource|null */
    private $command;

    private bool $daemonMayStart = false;

    /** @var array<string, string> */
    private array $env = [];

    protected function setUp(): void
    {
        if (!\extension_loaded('pcntl') || !\extension_loaded('posix')) {
            self::markTestSkipped('pcntl and posix extensions are required.');
        }

        $this->cleanUpOnSignal();
        $this->dir = \sys_get_temp_dir() . '/wmb923-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700);
        TlsTestCertificates::create($this->dir, self::PASSPHRASE);

        $socket = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($socket);
        $this->address = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);

        $this->env = [
            'APP_CACHE_DIR' => $this->dir . '/cache',
            'WMB_TLS_DIR' => $this->dir,
            'WMB_TLS_LISTEN' => 'https://' . $this->address,
            'WMB_TLS_PASSPHRASE' => self::PASSPHRASE,
            'WMB_TLS_CAFILE' => $this->dir . '/ca.pem',
            'WMB_TLS_VERIFY_PEER' => '1',
            'WMB_TLS_VERSION' => '',
            'WMB_TLS_CIPHERS' => 'ECDHE-RSA-AES128-GCM-SHA256',
        ];
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->restoreSignalHandlers();
    }

    private function cleanUp(): void
    {
        $command = $this->command;
        if ($command !== null) {
            Wait::until(static fn(): bool => !\proc_get_status($command)['running'], 20);
            $this->command = null;
        }

        if ($this->dir === '' || !\is_dir($this->dir)) {
            return;
        }

        if ($this->daemonMayStart) {
            Wait::until(fn(): bool => \is_file($this->dir . '/workerman.pid'), 5);
        }

        if (\is_file($this->dir . '/workerman.pid')) {
            $this->console(['stop']);
        }

        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }

    public function testClientCertificatesCiphersAndPassphrase(): void
    {
        $output = $this->console(['start', '-d']);
        $this->waitForServer($output);

        $tls12 = \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        self::assertSame('TLSv1.2 ECDHE-RSA-AES128-GCM-SHA256', $this->request('client', $tls12));
        self::assertStringStartsWith('TLSv1.3 ', (string) $this->request('client'));
        foreach ([$tls12, \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT] as $method) {
            self::assertNull($this->request(null, $method), 'A client without a certificate must get no response');
            self::assertNull($this->request('stranger', $method), 'A certificate of another CA must get no response');
        }

        $cache = $this->dir . '/cache/test/workerman/config.cache.php';
        self::assertSame(0600, \fileperms($cache) & 0777);
        $visible = $this->console(['status']) . $output;
        foreach (['workerman.log', 'stdout.log'] as $log) {
            $visible .= (string) @\file_get_contents($this->dir . '/' . $log);
        }
        self::assertStringNotContainsString(self::PASSPHRASE, $visible);
    }

    public function testMinimumVersionAndARefusedRestart(): void
    {
        $this->env['WMB_TLS_VERSION'] = 'TLSv1.3';
        $this->env['WMB_TLS_VERIFY_PEER'] = '0';

        $this->waitForServer($this->console(['start', '-d']));

        self::assertNull($this->request(null, \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT), 'A TLS 1.2 client must be refused');
        self::assertStringStartsWith('TLSv1.3 ', (string) $this->request(null));

        $masterPid = \file_get_contents($this->dir . '/workerman.pid');
        $this->env['WMB_TLS_CAFILE'] = $this->dir . '/missing.pem';
        $output = $this->console(['restart', '-d', '-vvv'], ['-d', 'zend.exception_ignore_args=0']);

        self::assertStringContainsString('SSL CA certificate path must be a regular file', (string) \preg_replace('/\s+/', ' ', $output));
        self::assertStringNotContainsString(self::PASSPHRASE, $output);
        self::assertStringContainsString('The running server was not stopped', (string) \preg_replace('/\s+/', ' ', $output));
        self::assertSame($masterPid, \file_get_contents($this->dir . '/workerman.pid'));
        self::assertNotNull($this->request(null), 'The old server must still answer');

        $this->env['WMB_TLS_CAFILE'] = '';
        $this->console(['restart', '-d']);
        self::assertTrue(Wait::until(fn(): bool => \file_get_contents($this->dir . '/workerman.pid') !== $masterPid, 15));
        $this->waitForServer('');
    }

    public function testBadOptionsStopTheStart(): void
    {
        $cases = [
            'is encrypted' => ['WMB_TLS_PASSPHRASE' => ''],
            'does not open the SSL private key' => ['WMB_TLS_PASSPHRASE' => 'wrong-' . self::PASSPHRASE],
            'OpenSSL rejects "ssl_options.ciphers"' => ['WMB_TLS_CIPHERS' => 'no-such-cipher'],
            'needs "ssl_options.cafile"' => ['WMB_TLS_CAFILE' => ''],
        ];
        $env = $this->env;
        foreach ($cases as $message => $change) {
            $this->env = [...$env, ...$change];
            $output = $this->console(['start', '-d', '-vvv'], ['-d', 'zend.exception_ignore_args=0']);

            self::assertStringContainsString($message, (string) \preg_replace('/\s+/', ' ', $output));
            self::assertStringNotContainsString(self::PASSPHRASE, $output, $message);
            self::assertFileDoesNotExist($this->dir . '/workerman.pid', $message);
            $this->daemonMayStart = false;
        }
    }

    public function testSslOptionsWithoutTlsGiveAWarning(): void
    {
        $this->env['WMB_TLS_LISTEN'] = 'http://' . $this->address;

        $this->console(['start', '-d']);

        self::assertTrue(Wait::until(fn(): bool => \str_contains(
            (string) @\file_get_contents($this->dir . '/workerman.log'),
            'The server "tls" ignores "local_cert", "local_pk", "ssl_options"',
        ), 15));
    }

    private function waitForServer(string $output): void
    {
        self::assertTrue(Wait::until(fn(): bool => $this->request('client') !== null, 15), 'No response: ' . $output);
    }

    private function request(?string $certificate, int $method = \STREAM_CRYPTO_METHOD_TLS_CLIENT): ?string
    {
        $options = ['cafile' => $this->dir . '/ca.pem', 'peer_name' => 'localhost'];
        if ($certificate !== null) {
            $options['local_cert'] = $this->dir . '/' . $certificate . '.pem';
            $options['local_pk'] = $this->dir . '/' . $certificate . '.key';
        }
        $code = 0;
        $error = '';
        $client = @\stream_socket_client('tcp://' . $this->address, $code, $error, 5.0, \STREAM_CLIENT_CONNECT, \stream_context_create(['ssl' => $options]));
        if ($client === false) {
            return null;
        }
        \stream_set_timeout($client, 5);

        try {
            if (@\stream_socket_enable_crypto($client, true, $method) !== true) {
                return null;
            }
            @\fwrite($client, "GET /hello HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            if (!\str_ends_with((string) @\stream_get_contents($client), 'hello')) {
                return null;
            }
            $crypto = \stream_get_meta_data($client)['crypto'] ?? [];

            return ($crypto['protocol'] ?? '') . ' ' . ($crypto['cipher_name'] ?? '');
        } finally {
            \fclose($client);
        }
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $php
     */
    private function console(array $arguments, array $php = []): string
    {
        $this->daemonMayStart = match ($arguments[0]) {
            'start', 'restart' => true,
            'stop' => false,
            default => $this->daemonMayStart,
        };
        $output = $this->dir . '/command.log';
        $process = \proc_open(
            [\PHP_BINARY, ...$php, self::CONSOLE, 'workerman:server', ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            [...\getenv(), ...$this->env],
        );
        self::assertIsResource($process);
        $this->command = $process;
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 20), 'The command did not finish');
        $this->command = null;
        \proc_close($process);

        return (string) \file_get_contents($output);
    }
}

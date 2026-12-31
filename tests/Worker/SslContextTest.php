<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Test\TlsTestCertificates;
use CrazyGoat\WorkermanBundle\Util\Wait;
use CrazyGoat\WorkermanBundle\Worker\SslContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/923
 */
final class SslContextTest extends TestCase
{
    private const PASSPHRASE = 'unit-passphrase-that-must-not-appear';

    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = \sys_get_temp_dir() . '/wmb923-unit-' . \bin2hex(\random_bytes(4));
        \mkdir(self::$dir, 0755);
        TlsTestCertificates::create(self::$dir, self::PASSPHRASE);
        \file_put_contents(self::$dir . '/broken-bundle.pem', \file_get_contents(self::$dir . '/ca.pem') . "-----BEGIN CERTIFICATE-----\nbroken\n-----END CERTIFICATE-----\n");
        \file_put_contents(self::$dir . '/no-certificate.pem', "not a certificate\n");
        \symlink(self::$dir . '/ca.pem', self::$dir . '/link.pem');
    }

    public static function tearDownAfterClass(): void
    {
        \array_map(\unlink(...), \glob(self::$dir . '/*') ?: []);
        \rmdir(self::$dir);
    }

    public function testEveryOptionGoesIntoTheStreamContext(): void
    {
        $context = SslContext::fromServerConfig($this->server([
            'passphrase' => self::PASSPHRASE,
            'cafile' => self::$dir . '/ca.pem',
            'verify_peer' => true,
            'crypto_method' => 'TLSv1.3',
            'ciphers' => 'ECDHE-RSA-AES128-GCM-SHA256',
            'disable_compression' => false,
        ], 'server.enc.key'));

        self::assertSame(['ssl' => [
            'local_cert' => self::$dir . '/server.pem',
            'local_pk' => self::$dir . '/server.enc.key',
            'passphrase' => self::PASSPHRASE,
            'cafile' => self::$dir . '/ca.pem',
            'verify_peer' => true,
            'min_proto_version' => \STREAM_CRYPTO_PROTO_TLSv1_3,
            'ciphers' => 'ECDHE-RSA-AES128-GCM-SHA256',
            'disable_compression' => false,
        ]], $context);
    }

    public function testNullAndEmptyValuesAddNothing(): void
    {
        $context = SslContext::fromServerConfig($this->server([
            'passphrase' => '',
            'cafile' => null,
            'crypto_method' => '',
            'ciphers' => '',
        ]));

        self::assertSame(['local_cert', 'local_pk', 'passphrase'], \array_keys($context['ssl']));
        self::assertSame('', $context['ssl']['passphrase']);
    }

    public function testTheMapCannotChangeTheCertificateOrTheKey(): void
    {
        $context = SslContext::fromServerConfig($this->server(['local_cert' => '/elsewhere', 'local_pk' => '/elsewhere']));

        self::assertSame(self::$dir . '/server.pem', $context['ssl']['local_cert']);
        self::assertSame(self::$dir . '/server.key', $context['ssl']['local_pk']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, 2?: string}>
     */
    public static function badOptions(): iterable
    {
        yield 'no passphrase' => [[], 'is encrypted, set "ssl_options.passphrase"', 'server.enc.key'];
        yield 'wrong passphrase' => [['passphrase' => 'wrong-' . self::PASSPHRASE], 'does not open the SSL private key', 'server.enc.key'];
        yield 'verify_peer without cafile' => [['verify_peer' => true], 'needs "ssl_options.cafile"'];
        yield 'verify_peer as a string' => [['verify_peer' => 'false'], 'must be true or false'];
        yield 'disable_compression as a number' => [['disable_compression' => 1], 'must be true or false'];
        yield 'passphrase as a number' => [['passphrase' => 1], '"ssl_options.passphrase" option must be a string'];
        yield 'unknown version' => [['crypto_method' => 'TLSv1.1'], 'must be one of: TLSv1.2, TLSv1.3'];
        yield 'missing cafile' => [['cafile' => '{dir}/missing.pem'], 'SSL CA certificate path must be a regular file'];
        yield 'symlinked cafile' => [['cafile' => '{dir}/link.pem'], 'SSL CA certificate path must not be a symlink'];
        yield 'cafile without a certificate' => [['cafile' => '{dir}/no-certificate.pem'], 'not a valid X.509 certificate'];
        yield 'cafile with a broken certificate' => [['cafile' => '{dir}/broken-bundle.pem'], 'not a valid X.509 certificate'];
        yield 'unknown cipher' => [['ciphers' => 'no-such-cipher'], 'OpenSSL rejects "ssl_options.ciphers" "no-such-cipher": no cipher match'];
        yield 'only a security level' => [['ciphers' => '@SECLEVEL=0'], 'OpenSSL rejects "ssl_options.ciphers" "@SECLEVEL=0": no cipher match'];
        yield 'TLS 1.3 suite as a cipher' => [['ciphers' => 'TLS_AES_128_GCM_SHA256'], 'no cipher match'];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('badOptions')]
    public function testBadOptionThrowsWithoutTheSecret(array $options, string $message, string $key = 'server.key'): void
    {
        $options = \array_map(static fn(mixed $value): mixed => \is_string($value) ? \str_replace('{dir}', self::$dir, $value) : $value, $options);
        $options += ['passphrase' => $key === 'server.key' ? self::PASSPHRASE : null];
        $ignoreArgs = (string) \ini_set('zend.exception_ignore_args', '0');

        try {
            SslContext::fromServerConfig($this->server($options, $key));
            self::fail('No exception');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
            $frames = \array_filter($exception->getTrace(), static fn(array $frame): bool => ($frame['class'] ?? '') === SslContext::class);
            self::assertStringNotContainsString(self::PASSPHRASE, $exception->getMessage() . \print_r($frames, true));
        } finally {
            \ini_set('zend.exception_ignore_args', $ignoreArgs);
        }
    }

    public function testWithoutALocalSocketTheCipherListIsNotChecked(): void
    {
        $log = self::$dir . '/error.log';
        $previous = (string) \ini_set('error_log', $log);

        try {
            (new \ReflectionMethod(SslContext::class, 'assertOpenSslAcceptsCiphers'))->invoke(null, 'no-such-cipher', 'tcp://192.0.2.1:0');
        } finally {
            \ini_set('error_log', $previous);
        }

        self::assertStringContainsString('"ssl_options.ciphers" is not checked', (string) \file_get_contents($log));
    }

    public function testAReplacedEncryptedKeyFailsTheHandshakeWithoutAPrompt(): void
    {
        $key = self::$dir . '/rotated.key';
        \copy(self::$dir . '/server.key', $key);
        $context = SslContext::fromServerConfig($this->server([], 'rotated.key'));
        \copy(self::$dir . '/server.enc.key', $key);

        $script = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create(json_decode($argv[1], true)));
            $client = stream_socket_client('tcp://' . stream_socket_get_name($server, false));
            $peer = stream_socket_accept($server);
            stream_set_blocking($client, false);
            stream_set_blocking($peer, false);
            stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            echo @stream_socket_enable_crypto($peer, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === false ? 'refused' : 'accepted';
            PHP;
        $process = \proc_open(
            [\PHP_BINARY, '-r', $script, (string) \json_encode($context)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $ended = Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 10);
        if (!$ended) {
            \proc_terminate($process, \SIGKILL);
        }
        $output = \stream_get_contents($pipes[1]) . \stream_get_contents($pipes[2]);
        \proc_close($process);

        self::assertTrue($ended, 'The handshake blocks, on a passphrase prompt');
        self::assertSame('refused', $output);
    }

    public function testAKeyThatIsTooSmallForTheSecurityLevelIsRefused(): void
    {
        $this->writeCertificate('small', ['private_key_bits' => 1024, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/OpenSSL refuses the SSL certificate or private key.*small\.pem.*ee key too small/');

        SslContext::fromServerConfig(['local_cert' => self::$dir . '/small.pem', 'local_pk' => self::$dir . '/small.key', 'ssl_options' => ['ciphers' => 'DEFAULT@SECLEVEL=2']]);
    }

    public function testALowerSecurityLevelInTheCiphersAllowsASmallKey(): void
    {
        $this->writeCertificate('low', ['private_key_bits' => 1024, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);

        $context = SslContext::fromServerConfig(['local_cert' => self::$dir . '/low.pem', 'local_pk' => self::$dir . '/low.key', 'ssl_options' => ['ciphers' => 'DEFAULT@SECLEVEL=0']]);

        self::assertSame('DEFAULT@SECLEVEL=0', $context['ssl']['ciphers']);
    }

    public function testAnEllipticCurveCertificateIsAccepted(): void
    {
        $this->writeCertificate('ec', ['curve_name' => 'prime256v1', 'private_key_type' => \OPENSSL_KEYTYPE_EC]);

        $context = SslContext::fromServerConfig(['local_cert' => self::$dir . '/ec.pem', 'local_pk' => self::$dir . '/ec.key']);

        self::assertSame(self::$dir . '/ec.pem', $context['ssl']['local_cert']);
    }

    public function testWithoutALocalSocketTheCertificateIsNotChecked(): void
    {
        $log = self::$dir . '/certificate.log';
        $previous = (string) \ini_set('error_log', $log);

        try {
            (new \ReflectionMethod(SslContext::class, 'assertOpenSslAcceptsCertificate'))->invoke(null, ['local_cert' => 'a', 'local_pk' => 'b'], 'tcp://192.0.2.1:0');
        } finally {
            \ini_set('error_log', $previous);
        }

        self::assertStringContainsString('The SSL certificate is not checked', (string) \file_get_contents($log));
    }

    /**
     * @param array<string, int|string> $keyOptions
     */
    private function writeCertificate(string $name, array $keyOptions): void
    {
        $options = ['config' => self::$dir . '/openssl.cnf', 'digest_alg' => 'sha256', 'x509_extensions' => 'server'];
        $key = \openssl_pkey_new($keyOptions);
        self::assertNotFalse($key);
        $request = \openssl_csr_new(['commonName' => $name], $key, $options);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $request);
        $certificate = \openssl_csr_sign($request, null, $key, 1, $options);
        self::assertNotFalse($certificate);
        \openssl_x509_export_to_file($certificate, self::$dir . '/' . $name . '.pem');
        \openssl_pkey_export_to_file($key, self::$dir . '/' . $name . '.key');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function workerFiles(): iterable
    {
        yield 'certificate' => ['server.pem', 'certificate'];
        yield 'private key' => ['server.key', 'private key'];
        yield 'CA file' => ['ca.pem', 'CA certificate'];
    }

    #[DataProvider('workerFiles')]
    public function testRootRefusesAFileThatTheWorkersCannotRead(string $file, string $label): void
    {
        $server = $this->rootServer();
        self::assertArrayHasKey('cafile', SslContext::fromServerConfig($server, 'nobody')['ssl']);

        \chmod(self::$dir . '/' . $file, 0600);
        try {
            self::assertArrayHasKey('cafile', SslContext::fromServerConfig($server)['ssl']);
            $this->expectExceptionMessage(\sprintf('SSL %s file is not readable by the user "nobody"', $label));
            SslContext::fromServerConfig($server, 'nobody');
        } finally {
            \chmod(self::$dir . '/' . $file, 0644);
        }
    }

    public function testRootAcceptsARootOnlyFileWhenWorkermanKeepsTheWorkersAsRoot(): void
    {
        $server = $this->rootServer();
        \chmod(self::$dir . '/server.key', 0600);

        try {
            self::assertArrayHasKey('cafile', SslContext::fromServerConfig($server, 'nobody', 'no-such-group-923')['ssl']);
            self::assertArrayHasKey('cafile', SslContext::fromServerConfig($server, 'no-such-user-923')['ssl']);
        } finally {
            \chmod(self::$dir . '/server.key', 0644);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function rootServer(): array
    {
        if (!\function_exists('posix_geteuid') || \posix_geteuid() !== 0 || \posix_getpwnam('nobody') === false) {
            self::markTestSkipped('Needs root and the user "nobody".');
        }

        \chmod(self::$dir, 0755);
        foreach (['server.pem', 'server.key', 'ca.pem'] as $file) {
            \chmod(self::$dir . '/' . $file, 0644);
        }

        return $this->server(['cafile' => self::$dir . '/ca.pem']);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function server(array $options, string $key = 'server.key'): array
    {
        return ['local_cert' => self::$dir . '/server.pem', 'local_pk' => self::$dir . '/' . $key, 'ssl_options' => $options];
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Test\TlsTestCertificates;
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

        self::assertSame(['local_cert', 'local_pk'], \array_keys($context['ssl']));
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
        yield 'unknown cipher' => [['ciphers' => 'no-such-cipher'], 'OpenSSL rejects'];
        yield 'TLS 1.3 suite as a cipher' => [['ciphers' => 'TLS_AES_128_GCM_SHA256'], 'OpenSSL rejects'];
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

    public function testRootChecksTheCaFileForTheUserOfTheWorkers(): void
    {
        if (!\function_exists('posix_geteuid') || \posix_geteuid() !== 0 || \posix_getpwnam('nobody') === false) {
            self::markTestSkipped('Needs root and the user "nobody".');
        }

        $server = $this->server(['cafile' => self::$dir . '/ca.pem']);
        \chmod(self::$dir, 0755);
        \chmod(self::$dir . '/ca.pem', 0644);
        self::assertArrayHasKey('cafile', SslContext::fromServerConfig($server, 'nobody')['ssl']);

        \chmod(self::$dir . '/ca.pem', 0600);
        self::assertArrayHasKey('cafile', SslContext::fromServerConfig($server)['ssl']);
        $this->expectExceptionMessage('not readable by the user "nobody"');
        SslContext::fromServerConfig($server, 'nobody');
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

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

final class TlsTestCertificates
{
    private const CONFIG = <<<'CNF'
        [req]
        distinguished_name = dn
        [dn]
        [ca]
        basicConstraints = critical, CA:TRUE
        keyUsage = critical, keyCertSign
        [server]
        subjectAltName = DNS:localhost, IP:127.0.0.1
        extendedKeyUsage = serverAuth
        [client]
        extendedKeyUsage = clientAuth
        CNF;

    public static function create(string $dir, string $passphrase): void
    {
        \file_put_contents($dir . '/openssl.cnf', self::CONFIG);

        $ca = self::issue($dir, 'ca', 'ca', null);
        $intermediate = self::issue($dir, 'intermediate', 'ca', $ca);
        $server = self::issue($dir, 'server', 'server', $intermediate);
        self::issue($dir, 'client', 'client', $ca);
        self::issue($dir, 'stranger', 'client', self::issue($dir, 'other-ca', 'ca', null));

        \file_put_contents($dir . '/server.pem', \file_get_contents($dir . '/intermediate.pem'), \FILE_APPEND);
        \openssl_pkey_export_to_file($server[1], $dir . '/server.enc.key', $passphrase);
    }

    /**
     * @param array{\OpenSSLCertificate, \OpenSSLAsymmetricKey}|null $issuer
     * @return array{\OpenSSLCertificate, \OpenSSLAsymmetricKey}
     */
    private static function issue(string $dir, string $name, string $extensions, ?array $issuer): array
    {
        $options = ['config' => $dir . '/openssl.cnf', 'digest_alg' => 'sha256', 'x509_extensions' => $extensions];
        $key = \openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        \assert($key !== false);
        $request = \openssl_csr_new(['commonName' => $name], $key, $options);
        \assert($request instanceof \OpenSSLCertificateSigningRequest);
        $certificate = \openssl_csr_sign($request, $issuer[0] ?? null, $issuer[1] ?? $key, 1, $options, \random_int(1, \PHP_INT_MAX));
        \assert($certificate !== false);

        \openssl_x509_export_to_file($certificate, $dir . '/' . $name . '.pem');
        \openssl_pkey_export_to_file($key, $dir . '/' . $name . '.key');

        return [$certificate, $key];
    }
}

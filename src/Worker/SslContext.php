<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

/**
 * @internal
 */
final class SslContext
{
    /**
     * @param mixed[] $serverConfig
     * @return array{ssl: array{local_cert: string, local_pk: string}}
     * @throws \InvalidArgumentException
     */
    public static function fromServerConfig(array $serverConfig): array
    {
        $cert = $serverConfig['local_cert'] ?? null;
        $key = $serverConfig['local_pk'] ?? null;

        if (!is_string($cert) || $cert === '') {
            throw new \InvalidArgumentException(
                'SSL configuration requires "local_cert" option for HTTPS server.',
            );
        }

        if (!is_string($key) || $key === '') {
            throw new \InvalidArgumentException(
                'SSL configuration requires "local_pk" option for HTTPS server.',
            );
        }

        if (is_link($cert)) {
            throw new \InvalidArgumentException(
                sprintf('SSL certificate path must not be a symlink: %s', $cert),
            );
        }

        if (is_link($key)) {
            throw new \InvalidArgumentException(
                sprintf('SSL private key path must not be a symlink: %s', $key),
            );
        }

        if (!is_file($cert)) {
            throw new \InvalidArgumentException(
                sprintf('SSL certificate path must be a regular file: %s', $cert),
            );
        }

        if (!is_file($key)) {
            throw new \InvalidArgumentException(
                sprintf('SSL private key path must be a regular file: %s', $key),
            );
        }

        if (!is_readable($cert)) {
            throw new \InvalidArgumentException(
                sprintf('SSL certificate file is not readable: %s', $cert),
            );
        }

        if (!is_readable($key)) {
            throw new \InvalidArgumentException(
                sprintf('SSL private key file is not readable: %s', $key),
            );
        }

        $certContents = file_get_contents($cert);
        if ($certContents === false) {
            throw new \InvalidArgumentException(
                sprintf('SSL certificate file could not be read: %s', $cert),
            );
        }

        $x509 = @\openssl_x509_read($certContents);
        if ($x509 === false) {
            throw new \InvalidArgumentException(
                sprintf('SSL certificate is not a valid X.509 certificate: %s', $cert),
            );
        }

        $keyContents = file_get_contents($key);
        if ($keyContents === false) {
            throw new \InvalidArgumentException(
                sprintf('SSL private key file could not be read: %s', $key),
            );
        }

        $privateKey = \openssl_pkey_get_private($keyContents);
        if ($privateKey === false) {
            throw new \InvalidArgumentException(
                sprintf('SSL private key is not a valid private key: %s', $key),
            );
        }

        if (!\openssl_x509_check_private_key($x509, $privateKey)) {
            throw new \InvalidArgumentException(
                sprintf('SSL certificate and private key do not match: %s and %s', $cert, $key),
            );
        }

        return [
            'ssl' => [
                'local_cert' => $cert,
                'local_pk' => $key,
            ],
        ];
    }
}

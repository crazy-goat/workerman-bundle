<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Worker;

/**
 * @internal
 */
final class SslContext
{
    public const CRYPTO_METHODS = [
        'TLSv1.2' => \STREAM_CRYPTO_PROTO_TLSv1_2,
        'TLSv1.3' => \STREAM_CRYPTO_PROTO_TLSv1_3,
    ];

    /**
     * @param mixed[] $serverConfig
     * @return array{ssl: array<string, bool|int|string>}
     * @throws \InvalidArgumentException
     */
    public static function fromServerConfig(
        #[\SensitiveParameter]
        array $serverConfig,
        ?string $user = null,
        ?string $group = null,
    ): array {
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

        $options = is_array($serverConfig['ssl_options'] ?? null) ? $serverConfig['ssl_options'] : [];
        $passphrase = self::stringOption($options, 'passphrase');
        $ciphers = self::stringOption($options, 'ciphers');
        $cafile = self::stringOption($options, 'cafile');
        $version = self::stringOption($options, 'crypto_method');
        $verifyPeer = self::boolOption($options, 'verify_peer');
        $disableCompression = self::boolOption($options, 'disable_compression');

        if ($version !== null && !isset(self::CRYPTO_METHODS[$version])) {
            throw new \InvalidArgumentException(sprintf(
                'The "ssl_options.crypto_method" option is the minimum TLS version and must be one of: %s.',
                implode(', ', array_keys(self::CRYPTO_METHODS)),
            ));
        }

        if ($verifyPeer === true && $cafile === null) {
            throw new \InvalidArgumentException(
                'The "ssl_options.verify_peer" option needs "ssl_options.cafile": the certificate of the CA that signs your client certificates.',
            );
        }

        self::assertCertificateAndKey($cert, $key, $passphrase);
        self::assertReadableByWorkerUser($cert, 'certificate', $user, $group);
        self::assertReadableByWorkerUser($key, 'private key', $user, $group);
        if ($cafile !== null) {
            self::assertCaFile($cafile);
            self::assertReadableByWorkerUser($cafile, 'CA certificate', $user, $group);
        }

        $context = array_filter(
            [
                'local_cert' => $cert,
                'local_pk' => $key,
                'passphrase' => $passphrase ?? '',
                'cafile' => $cafile,
                'verify_peer' => $verifyPeer,
                'min_proto_version' => $version === null ? null : self::CRYPTO_METHODS[$version],
                'ciphers' => $ciphers,
                'disable_compression' => $disableCompression,
            ],
            static fn(mixed $value): bool => $value !== null,
        );

        if ($ciphers !== null) {
            self::assertOpenSslAcceptsCiphers($ciphers);
        }
        self::assertOpenSslAcceptsCertificate($context);

        return ['ssl' => $context];
    }

    /**
     * @param mixed[] $options
     */
    private static function stringOption(#[\SensitiveParameter] array $options, string $name): ?string
    {
        $value = $options[$name] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new \InvalidArgumentException(sprintf('The "ssl_options.%s" option must be a string.', $name));
        }

        return $value === '' ? null : $value;
    }

    /**
     * @param mixed[] $options
     */
    private static function boolOption(#[\SensitiveParameter] array $options, string $name): ?bool
    {
        $value = $options[$name] ?? null;
        if ($value !== null && !is_bool($value)) {
            throw new \InvalidArgumentException(sprintf(
                'The "ssl_options.%s" option must be true or false. For an env variable, use "%%env(bool:NAME)%%".',
                $name,
            ));
        }

        return $value;
    }

    private static function assertCertificateAndKey(string $cert, string $key, #[\SensitiveParameter] ?string $passphrase): void
    {
        self::assertNotSymlink($cert, 'certificate');
        self::assertNotSymlink($key, 'private key');
        self::assertRegularFile($cert, 'certificate');
        self::assertRegularFile($key, 'private key');
        self::assertReadable($cert, 'certificate');
        self::assertReadable($key, 'private key');

        $x509 = self::readCertificate($cert, 'certificate');

        $keyContents = file_get_contents($key);
        if ($keyContents === false) {
            throw new \InvalidArgumentException(
                sprintf('SSL private key file could not be read: %s', $key),
            );
        }

        $privateKey = \openssl_pkey_get_private($keyContents, $passphrase ?? '');
        if ($privateKey === false) {
            throw new \InvalidArgumentException(sprintf(match (true) {
                !str_contains($keyContents, 'ENCRYPTED') => 'SSL private key is not a valid private key: %s',
                $passphrase === null => 'SSL private key is encrypted, set "ssl_options.passphrase": %s',
                default => 'The "ssl_options.passphrase" option does not open the SSL private key: %s',
            }, $key));
        }

        if (!\openssl_x509_check_private_key($x509, $privateKey)) {
            throw new \InvalidArgumentException(
                sprintf('SSL certificate and private key do not match: %s and %s', $cert, $key),
            );
        }
    }

    private static function assertCaFile(string $cafile): void
    {
        self::assertNotSymlink($cafile, 'CA certificate');
        self::assertRegularFile($cafile, 'CA certificate');
        self::assertReadable($cafile, 'CA certificate');
        self::assertEveryCertificateParses($cafile);
    }

    private static function assertEveryCertificateParses(string $cafile): void
    {
        $contents = (string) file_get_contents($cafile);
        preg_match_all('/-----BEGIN [A-Z0-9 ]*CERTIFICATE-----.*?-----END [A-Z0-9 ]*CERTIFICATE-----/s', $contents, $blocks);
        $begins = preg_match_all('/-----BEGIN [A-Z0-9 ]*CERTIFICATE-----/', $contents);
        $valid = array_filter($blocks[0], static fn(string $block): bool => @\openssl_x509_read($block) !== false);

        if ($begins === 0 || count($valid) !== $begins) {
            throw new \InvalidArgumentException(
                sprintf('SSL CA certificate is not a valid X.509 certificate: %s', $cafile),
            );
        }
    }

    private static function assertNotSymlink(string $path, string $label): void
    {
        if (is_link($path)) {
            throw new \InvalidArgumentException(
                sprintf('SSL %s path must not be a symlink: %s', $label, $path),
            );
        }
    }

    private static function assertRegularFile(string $path, string $label): void
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException(
                sprintf('SSL %s path must be a regular file: %s', $label, $path),
            );
        }
    }

    private static function assertReadable(string $path, string $label): void
    {
        if (!is_readable($path)) {
            throw new \InvalidArgumentException(
                sprintf('SSL %s file is not readable: %s', $label, $path),
            );
        }
    }

    private static function readCertificate(string $path, string $label): \OpenSSLCertificate
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \InvalidArgumentException(
                sprintf('SSL %s file could not be read: %s', $label, $path),
            );
        }

        $x509 = @\openssl_x509_read($contents);
        if ($x509 === false) {
            throw new \InvalidArgumentException(
                sprintf('SSL %s is not a valid X.509 certificate: %s', $label, $path),
            );
        }

        return $x509;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function assertReadableByWorkerUser(string $path, string $label, ?string $user, ?string $group): void
    {
        if ($user === null || $user === '' || posix_geteuid() !== 0) {
            return;
        }

        $account = posix_getpwnam($user);
        $groupInfo = $group === null || $group === '' ? null : posix_getgrnam($group);
        if ($account === false || $account['uid'] === 0 || $groupInfo === false) {
            return;
        }

        $gid = $groupInfo['gid'] ?? $account['gid'];
        $pid = pcntl_fork();
        if ($pid === 0) {
            $unreadable = posix_setgid($gid)
                && posix_initgroups($account['name'], $gid)
                && posix_setuid($account['uid'])
                && !is_readable($path);
            pcntl_signal(\SIGTERM, \SIG_DFL);
            posix_kill(posix_getpid(), $unreadable ? \SIGTERM : \SIGKILL);
        }

        $status = 0;
        if ($pid > 0 && pcntl_waitpid($pid, $status) === $pid && pcntl_wifsignaled($status) && pcntl_wtermsig($status) === \SIGTERM) {
            throw new \InvalidArgumentException(
                sprintf('SSL %s file is not readable by the user "%s" of the workers: %s', $label, $user, $path),
            );
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function assertOpenSslAcceptsCiphers(string $ciphers, string $loopback = 'tcp://127.0.0.1:0'): void
    {
        [$result, $warnings] = self::enableCryptoOnLoopback(['ciphers' => $ciphers], false, $loopback);

        if ($result === null) {
            error_log(sprintf('[WARN] "ssl_options.ciphers" is not checked, no local socket for the check: %s', implode(' ', $warnings)));

            return;
        }

        if ($result === false) {
            throw new \InvalidArgumentException(sprintf(
                'OpenSSL rejects "ssl_options.ciphers" "%s": %s',
                $ciphers,
                $warnings === [] ? 'no cipher match, the list selects no cipher for TLS 1.2 or older.' : implode(' ', $warnings),
            ));
        }
    }

    /**
     * @param array<string, bool|int|string> $context
     * @throws \InvalidArgumentException
     */
    private static function assertOpenSslAcceptsCertificate(
        #[\SensitiveParameter]
        array $context,
        string $loopback = 'tcp://127.0.0.1:0',
    ): void {
        while (\openssl_error_string() !== false) {
        }

        $options = array_intersect_key($context, ['local_cert' => true, 'local_pk' => true, 'passphrase' => true, 'ciphers' => true]);
        [$result, $reasons] = self::enableCryptoOnLoopback($options, true, $loopback);

        if ($result === null) {
            error_log(sprintf('[WARN] The SSL certificate is not checked, no local socket for the check: %s', implode(' ', $reasons)));

            return;
        }

        if ($result !== false) {
            return;
        }

        while (($error = \openssl_error_string()) !== false) {
            $reasons[] = $error;
        }

        throw new \InvalidArgumentException(sprintf(
            'OpenSSL refuses the SSL certificate or private key, so each TLS handshake would fail: %s and %s: %s',
            $context['local_cert'],
            $context['local_pk'],
            implode(' ', $reasons),
        ));
    }

    /**
     * @param array<string, bool|int|string> $options
     * @return array{int|bool|null, list<string>}
     */
    private static function enableCryptoOnLoopback(
        #[\SensitiveParameter]
        array $options,
        bool $asServer,
        string $loopback,
    ): array {
        $warnings = [];
        set_error_handler(static function (int $type, string $message) use (&$warnings): bool {
            $warnings[] = (string) preg_replace('/\s+/', ' ', $message);

            return true;
        });

        try {
            $context = stream_context_create(['ssl' => $options]);
            $server = stream_socket_server($loopback, context: $context);
            $client = $server === false ? false : stream_socket_client(
                'tcp://' . stream_socket_get_name($server, false),
                timeout: 5,
                context: $asServer ? null : $context,
            );
            $peer = $client !== false && $asServer ? stream_socket_accept($server, 5) : $client;
            $result = $peer !== false && stream_set_blocking($peer, false)
                ? stream_socket_enable_crypto($peer, true, $asServer ? \STREAM_CRYPTO_METHOD_TLS_SERVER : \STREAM_CRYPTO_METHOD_TLS_CLIENT)
                : null;
        } finally {
            restore_error_handler();
        }

        return [$result, $warnings];
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Worker;

use CrazyGoat\WorkermanBundle\Worker\IgnoredServerOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IgnoredServerOptionsTest extends TestCase
{
    private const SOCKET = ['socket_mode' => '0600', 'socket_user' => 'app', 'socket_group' => 'app'];
    private const TLS = ['local_cert' => '/cert.pem', 'local_pk' => '/key.pem'];

    /**
     * @return iterable<string, array{string, array<string, mixed>, list<string>}>
     */
    public static function ignoredOptions(): iterable
    {
        yield 'socket options on http' => ['http://0.0.0.0:80', self::SOCKET, ['socket_mode', 'socket_user', 'socket_group']];
        yield 'socket options on https' => ['https://0.0.0.0:443', self::SOCKET + self::TLS, ['socket_mode', 'socket_user', 'socket_group']];
        yield 'certificate on http' => ['http://0.0.0.0:443', self::TLS, ['local_cert', 'local_pk']];
        yield 'certificate on a unix socket' => ['http+unix:///run/app.sock', self::TLS, ['local_cert', 'local_pk']];
        yield 'both groups on http' => ['http://0.0.0.0:80', self::TLS + ['socket_mode' => '0600'], ['local_cert', 'local_pk', 'socket_mode']];
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $ignored
     */
    #[DataProvider('ignoredOptions')]
    public function testNamesTheServerAndEachIgnoredOption(string $listen, array $options, array $ignored): void
    {
        $warning = (string) IgnoredServerOptions::warning(['name' => 'web', 'listen' => $listen] + $options);

        self::assertStringStartsWith('[WARN] The server "web" ignores ', $warning);
        foreach (['local_cert', 'local_pk', 'socket_mode', 'socket_user', 'socket_group'] as $option) {
            self::assertSame(\in_array($option, $ignored, true), \str_contains($warning, '"' . $option . '"'), $warning);
        }
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function correctServers(): iterable
    {
        $unset = ['socket_mode' => null, 'socket_user' => null, 'socket_group' => null, 'local_cert' => null, 'local_pk' => null, 'ssl_options' => []];
        yield 'http' => ['http://0.0.0.0:80', $unset];
        yield 'https' => ['https://0.0.0.0:443', self::TLS + $unset];
        yield 'unix socket' => ['http+unix:///run/app.sock', self::SOCKET + $unset];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('correctServers')]
    public function testCorrectServerGivesNoWarning(string $listen, array $options): void
    {
        self::assertNull(IgnoredServerOptions::warning(['name' => 'web', 'listen' => $listen] + $options));
    }
}

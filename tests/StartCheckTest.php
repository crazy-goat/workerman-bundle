<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\StartCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1244
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1286
 */
final class StartCheckTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed[], string}>
     */
    public static function refusedConfigs(): iterable
    {
        $server = ['name' => 'main', 'listen' => 'http://127.0.0.1:8080'];

        yield 'send buffer' => [['max_send_buffer_size' => 1], 'max_send_buffer_size'];
        yield 'log stream' => [['log_file' => 'php://stdout'], 'log_file'];
        yield 'scheme' => [['servers' => [['listen' => 'ftp://127.0.0.1:21'] + $server]], 'ftp'];
        yield 'text port' => [['servers' => [['listen' => 'http://127.0.0.1:abc'] + $server]], 'Invalid listen address "http://127.0.0.1:abc"'];
        yield 'port over the limit with reuse_port' => [['servers' => [['listen' => 'http://127.0.0.1:70000', 'reuse_port' => true] + $server]], 'Invalid listen address "http://127.0.0.1:70000"'];
        yield 'backlog' => [['servers' => [$server + ['socket' => ['backlog' => 0]]]], 'backlog'];
        yield 'connections' => [['servers' => [$server + ['max_connections' => 0]]], 'max_connections'];
        yield 'execution time' => [['servers' => [$server + ['max_execution_time' => -1]]], 'max_execution_time'];
        yield 'proxy protocol' => [['servers' => [$server + ['proxy_protocol' => ['enabled' => true]]]], 'trusted_sources'];
        yield 'socket directory' => [['servers' => [['listen' => 'http+unix:///does/not/exist.sock'] + $server]], 'does not exist'];
        yield 'socket mode' => [['servers' => [['listen' => 'http+unix:///run.sock', 'socket_mode' => 'x'] + $server]], 'socket_mode'];
    }

    /**
     * @param mixed[] $config
     */
    #[DataProvider('refusedConfigs')]
    public function testAConfigThatCannotStartIsRefused(array $config, string $message): void
    {
        $this->expectExceptionMessage($message);

        StartCheck::assertServers($config, __DIR__);
    }

    public function testAValidConfigPasses(): void
    {
        $this->expectNotToPerformAssertions();

        StartCheck::assertServers([
            'max_send_buffer_size' => 2_097_152,
            'servers' => [['name' => 'main', 'listen' => 'http://127.0.0.1:8080']],
        ], __DIR__);
    }
}

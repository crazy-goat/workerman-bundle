<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Workerman\Connection\TcpConnection;

final class SocketOptionsKernel extends Kernel
{
    use MicroKernelTrait;

    public const BIG_RESPONSE_SIZE = 8_388_608;

    public function __construct(private readonly string $runtimeDir)
    {
        parent::__construct('test', false);
    }

    public function boot(): void
    {
        parent::boot();
        $size = (int) \getenv('WMB_SOCKET_APP_BUFFER');
        if ($size > 0) {
            TcpConnection::$defaultMaxSendBufferSize = $size;
        }
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new WorkermanBundle()];
    }

    public function getCacheDir(): string
    {
        return $this->runtimeDir . '/cache/' . $this->environment;
    }

    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    public function getLogDir(): string
    {
        return $this->runtimeDir . '/log';
    }

    public function buffer(): Response
    {
        return new Response((string) TcpConnection::$defaultMaxSendBufferSize);
    }

    public function big(): Response
    {
        return new Response(\str_repeat('x', self::BIG_RESPONSE_SIZE));
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true]);

        $server = ['name' => 'socket', 'listen' => '%env(WMB_SOCKET_LISTEN)%', 'processes' => 2];
        if (\getenv('WMB_SOCKET_BACKLOG') !== false) {
            $server['socket']['backlog'] = '%env(int:WMB_SOCKET_BACKLOG)%';
        }
        if (\getenv('WMB_SOCKET_V6ONLY') !== false) {
            $server['socket']['ipv6_v6only'] = '%env(bool:WMB_SOCKET_V6ONLY)%';
        }
        if (\getenv('WMB_SOCKET_REUSE_PORT') !== false) {
            $server['reuse_port'] = true;
        }
        if (\str_starts_with((string) \getenv('WMB_SOCKET_LISTEN'), 'https://')) {
            $server['local_cert'] = $this->runtimeDir . '/server.pem';
            $server['local_pk'] = $this->runtimeDir . '/server.key';
        }

        $config = [
            'pid_file' => $this->runtimeDir . '/workerman.pid',
            'log_file' => $this->runtimeDir . '/workerman.log',
            'stdout_file' => $this->runtimeDir . '/stdout.log',
            'servers' => [$server],
        ];
        if (\getenv('WMB_SOCKET_IPV4_LISTEN') !== false) {
            $config['servers'][] = ['name' => 'ipv4', 'listen' => '%env(WMB_SOCKET_IPV4_LISTEN)%', 'processes' => 1];
        }
        if (\getenv('WMB_SOCKET_SEND_BUFFER') !== false) {
            $config['max_send_buffer_size'] = '%env(int:WMB_SOCKET_SEND_BUFFER)%';
        }

        if (\getenv('WMB_SOCKET_LOG_MAX') !== false) {
            $config['log_file_max_size'] = '%env(int:WMB_SOCKET_LOG_MAX)%';
        }

        $container->extension('workerman', $config);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        foreach (['buffer', 'big'] as $name) {
            $routes->add($name, '/' . $name)->controller('kernel::' . $name);
        }
    }
}

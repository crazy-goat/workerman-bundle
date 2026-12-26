<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class ProxyProtocolKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $runtimeDir)
    {
        parent::__construct('test', false);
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

    public function ip(Request $request): JsonResponse
    {
        Request::setTrustedProxies(['::1', '127.0.0.1'], Request::HEADER_X_FORWARDED_FOR);

        return new JsonResponse([
            'address' => $request->server->get('REMOTE_ADDR'),
            'port' => $request->server->get('REMOTE_PORT'),
            'connection' => $request->headers->get('x-connection-ip'),
            'client' => $request->getClientIp(),
        ]);
    }

    public function whoami(Request $request): JsonResponse
    {
        return new JsonResponse([
            'address' => $request->server->get('REMOTE_ADDR'),
            'port' => $request->server->get('REMOTE_PORT'),
            'peer' => $request->headers->get('x-proxy-peer'),
            'length' => \strlen($request->getContent()),
        ]);
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true]);
        $container->services()->set(ProxyProtocolPeerMiddleware::class);

        $container->extension('workerman', [
            'pid_file' => $this->runtimeDir . '/workerman.pid',
            'log_file' => $this->runtimeDir . '/workerman.log',
            'stdout_file' => $this->runtimeDir . '/stdout.log',
            'connection_timeout' => (int) \getenv('WMB_PROXY_CONNECTION_TIMEOUT'),
            'keepalive_timeout' => 30,
            'servers' => [[
                'name' => 'behind-lb',
                'listen' => '%env(WMB_PROXY_LISTEN)%',
                'processes' => 1,
                'body_size_cap' => 4096,
                'max_connections' => 4,
                'middlewares' => [ProxyProtocolPeerMiddleware::class],
                'proxy_protocol' => [
                    'enabled' => '%env(bool:WMB_PROXY_ENABLED)%',
                    'trusted_sources' => '%env(csv:WMB_PROXY_TRUSTED)%',
                ],
            ]],
        ]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('whoami', '/whoami')->controller('kernel::whoami');
        $routes->add('ip', '/ip')->controller('kernel::ip');
    }
}

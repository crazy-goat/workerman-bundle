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

final class UnixSocketKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $runtimeDir, private readonly string $socket, private readonly string $trustedProxies)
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

    public function whoami(Request $request): JsonResponse
    {
        return new JsonResponse([
            'ip' => $request->getClientIp(),
            'remote_addr' => $request->server->get('REMOTE_ADDR'),
            'secure' => $request->isSecure(),
            'url' => $request->getUri(),
            'pid' => \getmypid(),
        ]);
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $framework = ['test' => true];
        if ($this->trustedProxies !== '') {
            $framework['trusted_proxies'] = $this->trustedProxies;
            $framework['trusted_headers'] = ['x-forwarded-for', 'x-forwarded-proto'];
        }
        $container->extension('framework', $framework);

        $container->extension('workerman', [
            'pid_file' => $this->runtimeDir . '/workerman.pid',
            'log_file' => $this->runtimeDir . '/workerman.log',
            'stdout_file' => $this->runtimeDir . '/stdout.log',
            'servers' => [
                ['name' => 'unix', 'listen' => 'http+unix://' . $this->socket, 'processes' => 1],
            ],
        ]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('whoami', '/whoami')->controller('kernel::whoami');
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class DotenvKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(string $environment, bool $debug, private readonly string $appDir)
    {
        parent::__construct($environment, $debug);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new WorkermanBundle()];
    }

    public function getProjectDir(): string
    {
        return $this->appDir;
    }

    public function value(): JsonResponse
    {
        return new JsonResponse([
            'param' => $this->getContainer()->getParameter('wmb.value'),
            'server' => $_SERVER['WMB_VALUE'] ?? null,
            'real' => $_SERVER['WMB_REAL'] ?? null,
            'pid' => \getmypid(),
        ]);
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true]);
        $container->parameters()->set('wmb.value', '%env(WMB_VALUE)%');
        foreach ([DotenvTask::class, DotenvProcess::class] as $service) {
            $container->services()->set($service)
                ->autoconfigure()
                ->args([$this->appDir . '/var', '%env(WMB_VALUE)%']);
        }
        $container->extension('workerman', [
            'pid_file' => $this->appDir . '/var/workerman.pid',
            'log_file' => $this->appDir . '/var/workerman.log',
            'stdout_file' => $this->appDir . '/var/stdout.log',
            'servers' => [
                ['name' => 'dotenv', 'listen' => 'http+unix://' . $this->appDir . '/var/app.sock', 'processes' => 1],
            ],
            'reload_strategy' => ['file_monitor' => ['active' => true, 'polling_interval' => 1]],
        ]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('value', '/value')->controller('kernel::value');
    }
}

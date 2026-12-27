<?php

declare(strict_types=1);

namespace App;

use App\Controller\TestController;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [
            new FrameworkBundle(),
            new WorkermanBundle(),
        ];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', [
                'test' => true,
                'router' => [
                    'resource' => 'kernel::loadRoutes',
                    'type' => 'service',
                ],
                'http_method_override' => false,
            ]);

            $container->loadFromExtension('workerman', [
                'servers' => [
                    [
                        'name' => 'Integration test server',
                        'listen' => 'http://127.0.0.1:8887',
                        'processes' => 1,
                        'serve_files' => false,
                    ],
                ],
            ]);

            $container->register(TestController::class)
                ->setArguments(['%kernel.cache_dir%', '%kernel.logs_dir%'])
                ->addTag('controller.service_arguments');

            $container->register('kernel', self::class)
                ->addTag('controller.service_arguments')
                ->addTag('routing.route_loader');
        });
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(__DIR__ . '/Controller/', 'attribute');
    }
}

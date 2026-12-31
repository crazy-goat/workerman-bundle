<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\phar_app\src;

use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new WorkermanBundle()];
    }

    public function probe(): Response
    {
        return new Response('ok');
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'probe', 'http_method_override' => false]);
        $container->extension('workerman', [
            'servers' => [[
                'name' => 'Probe server',
                'listen' => '%env(PROBE_LISTEN)%',
                'processes' => 1,
                'serve_files' => false,
            ]],
        ]);
        $container->services()->set(ProbeCommand::class)->autoconfigure()->autowire();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('probe', '/probe')->controller('kernel::probe');
        if (is_file($this->getProjectDir() . '/added_route')) {
            $routes->add('added', '/added')->controller('kernel::probe');
        }
    }
}

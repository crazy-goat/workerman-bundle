<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Bundle\WebProfilerBundle\WebProfilerBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class ProfilerKernel extends BaseKernel
{
    use MicroKernelTrait;

    public function __construct(
        string $environment,
        bool $debug,
        private readonly string $workDir,
        private readonly string $listen,
    ) {
        parent::__construct($environment, $debug);
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return $this->workDir . '/cache/' . $this->environment;
    }

    public function getLogDir(): string
    {
        return $this->workDir . '/log';
    }

    public function registerBundles(): iterable
    {
        return [
            new FrameworkBundle(),
            new TwigBundle(),
            new WebProfilerBundle(),
            new WorkermanBundle(),
        ];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', [
                'secret' => 'profiler-test',
                'router' => ['resource' => 'kernel::loadRoutes', 'type' => 'service', 'utf8' => true],
                'profiler' => ['dsn' => 'file:' . $this->workDir . '/profiler'],
            ]);
            $container->loadFromExtension('web_profiler', ['toolbar' => true]);
            $container->loadFromExtension('workerman', [
                'pid_file' => $this->workDir . '/workerman.pid',
                'log_file' => $this->workDir . '/workerman.log',
                'stdout_file' => $this->workDir . '/workerman.stdout.log',
                'servers' => [['name' => 'profiler', 'listen' => $this->listen, 'processes' => 1]],
                'reload_strategy' => ['exception' => ['active' => false]],
            ]);

            $container->register('kernel', self::class)
                ->setSynthetic(true)
                ->setPublic(true)
                ->addTag('controller.service_arguments')
                ->addTag('routing.route_loader');
        });
    }

    public function page(Request $request, LoggerInterface $logger): Response
    {
        $marker = $request->attributes->getString('marker');
        $logger->warning('profiler marker ' . $marker);

        return new Response('<html><body>' . $marker . '</body></html>', Response::HTTP_OK, [
            'X-Worker-Pid' => (string) \getmypid(),
            'X-Memory-Usage' => (string) \memory_get_usage(),
        ]);
    }

    public function fail(Request $request, LoggerInterface $logger): never
    {
        $marker = $request->attributes->getString('marker');
        $logger->warning('profiler marker ' . $marker);

        throw new \RuntimeException('failure of ' . $marker);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routing = \dirname((string) (new \ReflectionClass(WebProfilerBundle::class))->getFileName()) . '/Resources/config/routing';
        $extension = \is_file($routing . '/wdt.php') ? 'php' : 'xml';
        $routes->import($routing . '/wdt.' . $extension)->prefix('/_wdt');
        $routes->import($routing . '/profiler.' . $extension)->prefix('/_profiler');

        $routes->add('page', '/page/{marker}')->controller('kernel::page');
        $routes->add('fail', '/fail/{marker}')->controller('kernel::fail');
    }
}

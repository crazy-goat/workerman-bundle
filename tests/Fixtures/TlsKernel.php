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

final class TlsKernel extends Kernel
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

    public function hello(): Response
    {
        return new Response('hello');
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        foreach (['PASSPHRASE', 'CAFILE', 'VERSION', 'CIPHERS'] as $name) {
            $container->parameters()->set('env(WMB_TLS_' . $name . ')', '');
        }
        $container->extension('framework', ['test' => true]);
        $container->extension('workerman', [
            'pid_file' => $this->runtimeDir . '/workerman.pid',
            'log_file' => $this->runtimeDir . '/workerman.log',
            'stdout_file' => $this->runtimeDir . '/stdout.log',
            'servers' => [[
                'name' => 'tls',
                'listen' => '%env(WMB_TLS_LISTEN)%',
                'processes' => 1,
                'local_cert' => $this->runtimeDir . '/server.pem',
                'local_pk' => $this->runtimeDir . '/server.enc.key',
                'ssl_options' => [
                    'passphrase' => '%env(WMB_TLS_PASSPHRASE)%',
                    'cafile' => '%env(WMB_TLS_CAFILE)%',
                    'verify_peer' => '%env(bool:WMB_TLS_VERIFY_PEER)%',
                    'crypto_method' => '%env(WMB_TLS_VERSION)%',
                    'ciphers' => '%env(WMB_TLS_CIPHERS)%',
                ],
            ]],
        ]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('hello', '/hello')->controller('kernel::hello');
    }
}

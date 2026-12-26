<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class ConnectionLimitKernel extends Kernel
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

    public function pid(): Response
    {
        return new Response((string) \getmypid());
    }

    public function stream(): StreamedResponse
    {
        return new StreamedResponse(static function (): void {
            echo 'first ';
            \flush();
            echo 'last';
        });
    }

    public function file(): BinaryFileResponse
    {
        $path = $this->runtimeDir . '/big-' . \bin2hex(\random_bytes(4));
        \file_put_contents($path, \str_repeat('x', 16 * 1024 * 1024));

        return (new BinaryFileResponse($path, \Symfony\Component\HttpFoundation\Response::HTTP_OK, ['Content-Type' => 'application/octet-stream']))->deleteFileAfterSend();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true]);
        $container->services()->set(ConnectionLimitMiddleware::class);

        $server = [
            'name' => 'limited',
            'listen' => '%env(WMB_LIMIT_LISTEN)%',
            'processes' => (int) \getenv('WMB_LIMIT_PROCESSES'),
            'middlewares' => [ConnectionLimitMiddleware::class],
            'max_connections' => '%env(int:WMB_LIMIT_MAX)%',
        ];
        if (\str_starts_with((string) \getenv('WMB_LIMIT_LISTEN'), 'https://')) {
            $server['local_cert'] = $this->runtimeDir . '/cert.pem';
            $server['local_pk'] = $this->runtimeDir . '/key.pem';
        }

        $container->extension('workerman', [
            'pid_file' => $this->runtimeDir . '/workerman.pid',
            'log_file' => $this->runtimeDir . '/workerman.log',
            'stdout_file' => $this->runtimeDir . '/stdout.log',
            'connection_timeout' => (int) \getenv('WMB_LIMIT_CONNECTION_TIMEOUT'),
            'graceful_stop_timeout' => 2,
            'reload_strategy' => ['exception' => ['active' => false]],
            'keepalive_timeout' => (int) \getenv('WMB_LIMIT_KEEPALIVE'),
            'servers' => [$server],
        ]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        foreach (['pid', 'stream', 'file'] as $name) {
            $routes->add($name, '/' . $name)->controller('kernel::' . $name);
        }
    }
}

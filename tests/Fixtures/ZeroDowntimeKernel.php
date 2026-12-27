<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Util\Wait;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class ZeroDowntimeKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $dir, private readonly string $release)
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new WorkermanBundle()];
    }

    public function getCacheDir(): string
    {
        return $this->dir . '/release-' . $this->release . '/cache/' . $this->environment;
    }

    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    public function getLogDir(): string
    {
        return $this->dir . '/log';
    }

    public function release(): Response
    {
        return new Response($this->release);
    }

    public function slow(): Response
    {
        \touch($this->dir . '/slow-running');
        Wait::until(function (): bool {
            \clearstatcache();

            return \is_file($this->dir . '/slow-release');
        }, 10);
        \file_put_contents($this->dir . '/slow-master', (string) \posix_getppid());

        return new Response($this->release);
    }

    public function stuck(): Response
    {
        $server = \stream_socket_server('tcp://127.0.0.1:0');
        \assert($server !== false);
        $client = \stream_socket_client('tcp://' . \stream_socket_get_name($server, false));
        \assert($client !== false);
        \stream_set_timeout($client, 60);
        \touch($this->dir . '/stuck-running');

        return new Response((string) \fread($client, 1));
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $server = [
            'name' => 'main',
            'listen' => 'http://127.0.0.1:' . \getenv('WMB_ZDT_PORT'),
            'processes' => 2,
            'reuse_port' => \getenv('WMB_ZDT_REUSE_PORT') !== '0',
            'middlewares' => [ZeroDowntimeBootGate::class],
        ];
        if (\getenv('WMB_ZDT_UNIX') === '1') {
            $server['listen'] = 'http+unix://' . $this->dir . '/app.sock';
        }

        $server['hard_execution_time'] = (int) \getenv('WMB_ZDT_HARD_LIMIT');

        $user = (string) \getenv('WMB_ZDT_USER');

        $container->extension('framework', ['test' => true]);
        $container->extension('workerman', [
            ...(\getenv('WMB_ZDT_METRICS') === false ? [] : ['metrics' => ['enabled' => true, 'listen' => '127.0.0.1:' . \getenv('WMB_ZDT_METRICS')]]),
            'pid_file' => (\getenv('WMB_ZDT_RUN_DIR') ?: $this->dir) . '/workerman.pid',
            ...($user === '' ? [] : ['user' => $user]),
            'log_file' => $this->dir . '/workerman.log',
            'stdout_file' => $this->dir . '/stdout.log',
            'graceful_stop_timeout' => 3,
            'servers' => [$server],
        ]);
        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->set(ZeroDowntimeBootGate::class)->public();
        if (\getenv('WMB_ZDT_TASKS') !== '0') {
            $services->set(ZeroDowntimeTask::class)->autoconfigure()->args([$this->dir, $this->release]);
        }
        $services->set(ZeroDowntimeProcess::class)->autoconfigure()->args([$this->dir, $this->release]);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('release', '/release')->controller('kernel::release');
        $routes->add('slow', '/slow')->controller('kernel::slow');
        $routes->add('stuck', '/stuck')->controller('kernel::stuck');
    }
}

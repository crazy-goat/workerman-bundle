<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
use CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

final class StartFailureKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $runtimeDir, private readonly string $listen)
    {
        parent::__construct('test', (bool) getenv('WMB_START_DEBUG'));
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new WorkermanBundle()];
    }

    public function boot(): void
    {
        if (!$this->booted && is_file($this->runtimeDir . '/noboot')) {
            throw new \RuntimeException('Cannot reach redis://user:topsecret@cache:6379');
        }

        parent::boot();
    }

    public function getCacheDir(): string
    {
        return $_SERVER['APP_CACHE_DIR'] . '/' . $this->environment;
    }

    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    public function getLogDir(): string
    {
        return $this->runtimeDir . '/log';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true]);
        $container->services()->set(StartFailureMiddleware::class)->args([$this->runtimeDir]);
        if ((bool) getenv('WMB_START_BACKGROUND')) {
            $container->services()->set(StartFailureBackground::class)->args([$this->runtimeDir])->autoconfigure();
        }
        $options = [];
        if (getenv('WMB_START_BACKLOG') !== false) {
            $options['socket'] = ['backlog' => '%env(int:WMB_START_BACKLOG)%'];
        }
        if (getenv('WMB_START_ROOT') !== false) {
            $options += ['serve_files' => true, 'root_dir' => getenv('WMB_START_ROOT')];
        }
        if (getenv('WMB_START_REUSE_PORT') !== false) {
            $options['reuse_port'] = true;
        }
        $middlewares = getenv('WMB_START_NO_MIDDLEWARE') ? [] : [StartFailureMiddleware::class];
        if (getenv('WMB_START_STATIC') !== false) {
            $static = $container->services()->set(StaticFilesMiddleware::class)->args([getenv('WMB_START_LITERAL') ? getenv('WMB_START_STATIC') : '%env(WMB_START_STATIC)%']);
            $lazy = (string) getenv('WMB_START_LAZY');
            if ($lazy !== '') {
                $static->lazy($lazy === 'interface' ? MiddlewareInterface::class : true);
            }
            array_unshift($middlewares, StaticFilesMiddleware::class);
        }
        $container->extension('workerman', [
            'user' => getenv('WMB_START_USER') ?: null,
            'pid_file' => $this->runtimeDir . '/workerman.pid',
            'log_file' => getenv('WMB_START_LOG') ?: $this->runtimeDir . '/workerman.log',
            'stdout_file' => $this->runtimeDir . '/stdout.log',
            'restart' => ['delay' => (int) getenv('WMB_START_RESTART_DELAY')],
            'servers' => [
                [
                    'name' => 'main',
                    'listen' => $this->listen,
                    'processes' => 1,
                    'middlewares' => $middlewares,
                    'local_cert' => getenv('WMB_START_CERT') ?: null,
                    'local_pk' => getenv('WMB_START_KEY') ?: null,
                ] + $options,
            ],
        ]);
    }
}

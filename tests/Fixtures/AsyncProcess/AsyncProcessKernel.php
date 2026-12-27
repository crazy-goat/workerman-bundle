<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\AsyncProcess;

use CrazyGoat\WorkermanBundle\Event\ProcessErrorEvent;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel;

final class AsyncProcessKernel extends Kernel
{
    /**
     * @param mixed[] $workerman
     */
    public function __construct(private readonly string $directory, private readonly string $scenario, private readonly array $workerman)
    {
        parent::__construct('async_process', false);
    }

    public function getProjectDir(): string
    {
        return $this->directory;
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new WorkermanBundle()];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', ['secret' => 'test', 'http_method_override' => false]);
            $container->loadFromExtension('workerman', $this->workerman + [
                'pid_file' => $this->directory . '/var/run/workerman.pid',
                'log_file' => $this->directory . '/var/log/workerman.log',
                'stdout_file' => $this->directory . '/var/log/stdout.log',
            ]);

            $container->register(Journal::class)
                ->setArguments([$this->directory . '/journal'])
                ->addTag('kernel.event_listener', ['event' => ProcessErrorEvent::class, 'method' => 'onError']);

            if ($this->scenario === 'attribute') {
                $container->register(AttributeProcess::class)->setAutowired(true)->setAutoconfigured(true);

                return;
            }

            $container->register('app.process', ScenarioProcess::class)
                ->setAutowired(true)
                ->addTag('workerman.process', ['name' => $this->scenario, 'method' => $this->scenario, 'async' => true]);
        });
    }
}

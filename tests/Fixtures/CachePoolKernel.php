<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class CachePoolKernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $cache
     */
    public function __construct(private readonly array $cache, private readonly string $testProjectDir)
    {
        parent::__construct('test', false);
    }

    public function getProjectDir(): string
    {
        return $this->testProjectDir;
    }

    public function compiledContainer(): ContainerBuilder
    {
        $this->initializeBundles();
        $container = $this->buildContainer();
        $container->compile();

        return $container;
    }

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
            $container->loadFromExtension('framework', ['secret' => 'apcu', 'cache' => $this->cache]);
        });
    }
}

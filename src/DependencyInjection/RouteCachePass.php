<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
final class RouteCachePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if ($container->hasParameter('router.cache_dir')) {
            $container->getDefinition('workerman.config_loader')->addMethodCall('setRouteCacheDir', ['%router.cache_dir%']);
        }
    }
}

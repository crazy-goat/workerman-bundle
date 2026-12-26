<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\DependencyInjection;

use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * @internal
 */
final class ApcuPoolPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $used = false;
        DefinitionWalker::walk($container, static function (string $label, Definition $definition) use (&$used): void {
            $used = $used || (!$definition->isAbstract() && $definition->getClass() === ApcuAdapter::class);
        });

        if ($used) {
            $container->getDefinition('workerman.config_loader')->addMethodCall('setApcuPoolUsed');
        }
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\DependencyInjection;

use CrazyGoat\WorkermanBundle\Command\DebugStateCommand;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * @internal
 */
final class DebugStatePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(DebugStateCommand::class)) {
            return;
        }

        $services = [];
        DefinitionWalker::walk($container, static function (string $label, Definition $definition) use (&$services): void {
            $class = $definition->getClass();
            if ($class === null || !$definition->isShared() || $definition->isSynthetic() || $definition->isAbstract() || $definition->hasTag('kernel.reset')) {
                return;
            }

            $methods = array_values(array_map(static fn(array $call): string => (string) $call[0], $definition->getMethodCalls()));
            $services[$label . "\0" . $class] = [$label, $class, $methods];
        });
        ksort($services);

        $container->getDefinition(DebugStateCommand::class)->setArgument(0, array_values($services));
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\DependencyInjection;

use CrazyGoat\WorkermanBundle\Command\DebugStateCommand;
use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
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
        foreach ($container->getDefinitions() as $id => $definition) {
            $this->collect((string) $id, $definition, $services);
        }
        ksort($services);

        $container->getDefinition(DebugStateCommand::class)->setArgument(0, array_values($services));
    }

    /**
     * @param array<string, array{string, string, list<string>}> $services
     */
    private function collect(string $label, mixed $value, array &$services): void
    {
        if ($value instanceof ArgumentInterface) {
            $value = $value->getValues();
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $this->collect($label, $item, $services);
            }

            return;
        }

        if (!$value instanceof Definition) {
            return;
        }

        $class = $value->getClass();
        if ($class !== null && $value->isShared() && !$value->isSynthetic() && !$value->isAbstract() && !$value->hasTag('kernel.reset')) {
            $methods = array_values(array_map(static fn(array $call): string => (string) $call[0], $value->getMethodCalls()));
            $services[$label . "\0" . $class] = [$label, $class, $methods];
        }

        $inlined = str_ends_with($label, ' (inlined)') ? $label : $label . ' (inlined)';
        $this->collect($inlined, [$value->getArguments(), $value->getProperties(), $value->getMethodCalls(), $value->getFactory(), $value->getConfigurator()], $services);
    }
}

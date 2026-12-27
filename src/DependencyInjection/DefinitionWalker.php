<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\DependencyInjection;

use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * @internal
 */
final class DefinitionWalker
{
    /** @var array<int, true> */
    private array $visited = [];

    /**
     * @param \Closure(string, Definition): void $visitor
     */
    private function __construct(private readonly \Closure $visitor)
    {
    }

    /**
     * @param \Closure(string, Definition): void $visitor
     */
    public static function walk(ContainerBuilder $container, \Closure $visitor): void
    {
        $walker = new self($visitor);
        $definitions = $container->getDefinitions();
        foreach ($definitions as $definition) {
            $walker->visited[spl_object_id($definition)] = true;
        }

        foreach ($definitions as $id => $definition) {
            $walker->visit((string) $id, $definition);
        }
    }

    private function visit(string $label, Definition $definition): void
    {
        ($this->visitor)($label, $definition);

        $inlined = str_ends_with($label, ' (inlined)') ? $label : $label . ' (inlined)';
        $this->descend($inlined, [$definition->getArguments(), $definition->getProperties(), $definition->getMethodCalls(), $definition->getFactory(), $definition->getConfigurator()]);
    }

    private function descend(string $label, mixed $value): void
    {
        if ($value instanceof ArgumentInterface) {
            $value = $value->getValues();
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $this->descend($label, $item);
            }
        } elseif ($value instanceof Definition && !isset($this->visited[spl_object_id($value)])) {
            $this->visited[spl_object_id($value)] = true;
            $this->visit($label, $value);
        }
    }
}

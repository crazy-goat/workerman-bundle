<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\DependencyInjection;

use CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class StaticRootsCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $configLoader = $container->getDefinition('workerman.config_loader');
        $calls = $configLoader->getMethodCalls();

        foreach ($calls as $index => [$method, $arguments]) {
            if ($method !== 'setWorkermanConfig' || !is_array($arguments[0] ?? null)) {
                continue;
            }

            $arguments[0] = $this->addStaticRoots($container, $arguments[0]);
            $calls[$index] = [$method, $arguments];
        }

        $configLoader->setMethodCalls($calls);
    }

    /**
     * @param mixed[] $config
     * @return mixed[]
     */
    private function addStaticRoots(ContainerBuilder $container, array $config): array
    {
        $roots = [];
        $unchecked = [];

        foreach ($this->middlewareIds($config) as $id) {
            $root = $this->rootArgument($container, $id);
            if ($root === null) {
                continue;
            }

            $usedEnvs = [];
            $container->resolveEnvPlaceholders($root, null, $usedEnvs);

            if ($usedEnvs !== []) {
                $unchecked[] = $id;
            } elseif (!str_starts_with($root, 'phar://')) {
                $roots[] = $root;
            }
        }

        $config['static_roots'] = array_values(array_unique($roots));
        $config['unchecked_static_roots'] = array_values(array_unique($unchecked));

        return $config;
    }

    /**
     * @param mixed[] $config
     * @return list<string>
     */
    private function middlewareIds(array $config): array
    {
        $ids = [];
        $servers = $config['servers'] ?? [];
        foreach (is_array($servers) ? $servers : [] as $server) {
            $middlewares = is_array($server) ? ($server['middlewares'] ?? []) : [];
            foreach (is_array($middlewares) ? $middlewares : [] as $id) {
                if (is_string($id)) {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    private function rootArgument(ContainerBuilder $container, string $id): ?string
    {
        $definition = $this->staticFilesDefinition($container, $id);
        if (!$definition instanceof Definition || $definition->getFactory() !== null) {
            return null;
        }

        $arguments = $definition->getArguments();
        $root = $arguments['$rootDirectory'] ?? $arguments[0] ?? null;
        if (!is_string($root)) {
            return null;
        }

        $root = $container->getParameterBag()->resolveValue($root);

        return is_string($root) ? $root : null;
    }

    private function staticFilesDefinition(ContainerBuilder $container, string $id): ?Definition
    {
        if (!$container->has($id)) {
            return null;
        }

        $definition = $container->findDefinition($id);
        $visited = [];
        while (is_string($inner = $definition->getTag('container.decorator')[0]['inner'] ?? null)
            && !isset($visited[$inner])
            && $container->has($inner)
        ) {
            $visited[$inner] = true;
            $definition = $container->findDefinition($inner);
        }

        return $definition->getClass() === StaticFilesMiddleware::class ? $definition : null;
    }
}

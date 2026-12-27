<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\DependencyInjection;

use CrazyGoat\WorkermanBundle\Exception\InvalidMiddlewareException;
use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class MiddlewareInterfacePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinition('workerman.config_loader')->getMethodCalls() as [$method, $arguments]) {
            if ($method !== 'setWorkermanConfig') {
                continue;
            }

            foreach ((array) ($arguments[0]['servers'] ?? []) as $server) {
                foreach ((array) ($server['middlewares'] ?? []) as $id) {
                    if (\is_string($id)) {
                        $this->assertMiddleware($container, $id);
                    }
                }
            }
        }
    }

    private function assertMiddleware(ContainerBuilder $container, string $id): void
    {
        if (!$container->has($id)) {
            return;
        }

        $definition = $container->findDefinition($id);
        if ($definition->isSynthetic() || $definition->getFactory() !== null) {
            return;
        }

        $class = $container->getParameterBag()->resolveValue($definition->getClass());
        $reflection = \is_string($class) ? $container->getReflectionClass($class, false) : null;
        if ($reflection instanceof \ReflectionClass && !$reflection->implementsInterface(MiddlewareInterface::class)) {
            throw new InvalidMiddlewareException(sprintf('Service "%s" from "workerman.servers[].middlewares" must implement "%s"', $id, MiddlewareInterface::class));
        }
    }
}

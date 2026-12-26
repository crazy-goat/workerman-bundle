<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\DependencyInjection;

use CrazyGoat\WorkermanBundle\Http\HttpRequestHandler;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class RequestHandlerCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $custom = $container->findDefinition('workerman.http_request_handler')->getClass() !== HttpRequestHandler::class;
        $configLoader = $container->getDefinition('workerman.config_loader');
        $calls = $configLoader->getMethodCalls();

        foreach ($calls as $index => [$method, $arguments]) {
            if ($method === 'setWorkermanConfig' && is_array($arguments[0] ?? null)) {
                $calls[$index] = [$method, [[...$arguments[0], 'custom_request_handler' => $custom]]];
            }
        }

        $configLoader->setMethodCalls($calls);
    }
}

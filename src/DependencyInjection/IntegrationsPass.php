<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\DependencyInjection;

use CrazyGoat\WorkermanBundle\Middleware\DoctrineConnectionMiddleware;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @internal
 */
final class IntegrationsPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('workerman.integrations')) {
            return;
        }

        /** @var array{doctrine: array{enabled: bool, check_interval: int}} $config */
        $config = $container->getParameter('workerman.integrations');

        if ($config['doctrine']['enabled'] && $container->has('doctrine')) {
            $this->addDoctrine($container, $config['doctrine']['check_interval']);
        }
    }

    private function addDoctrine(ContainerBuilder $container, int $checkInterval): void
    {
        $container
            ->register('workerman.doctrine_connection_middleware', DoctrineConnectionMiddleware::class)
            ->setArguments([
                new Reference('doctrine'),
                $checkInterval,
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->addTag('kernel.reset', ['method' => 'reset']);

        $container->getDefinition('workerman.http_request_handler')
            ->setArgument('$doctrine', new Reference('workerman.doctrine_connection_middleware'));
    }
}

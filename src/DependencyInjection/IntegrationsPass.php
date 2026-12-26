<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\DependencyInjection;

use CrazyGoat\WorkermanBundle\Event\WorkerStoppingEvent;
use CrazyGoat\WorkermanBundle\Integration\OpenTelemetryFlusher;
use CrazyGoat\WorkermanBundle\Integration\SentryRequestScope;
use CrazyGoat\WorkermanBundle\Middleware\DoctrineConnectionMiddleware;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @internal
 */
final readonly class IntegrationsPass implements CompilerPassInterface
{
    public function __construct(private string $openTelemetryClass = \OpenTelemetry\SDK\Trace\TracerProvider::class)
    {
    }

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('workerman.integrations')) {
            return;
        }

        /** @var array{doctrine: array{enabled: bool, check_interval: int}, sentry: bool, opentelemetry: bool} $config */
        $config = $container->getParameter('workerman.integrations');

        if ($config['doctrine']['enabled'] && $container->has('doctrine')) {
            $this->addDoctrine($container, $config['doctrine']['check_interval']);
        }

        if ($config['sentry'] && $container->has('sentry.client')) {
            $this->addSentry($container);
        }

        if ($config['opentelemetry'] && class_exists($this->openTelemetryClass)) {
            $this->addOpenTelemetry($container);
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

    private function addOpenTelemetry(ContainerBuilder $container): void
    {
        $container
            ->register('workerman.opentelemetry', OpenTelemetryFlusher::class)
            ->setArguments(['%workerman.stop_timeout%'])
            ->setPublic(true)
            ->addTag('kernel.event_listener', ['event' => WorkerStoppingEvent::class, 'method' => 'flush', 'priority' => -1024]);
    }

    private function addSentry(ContainerBuilder $container): void
    {
        $sentry = $container->has('Sentry\SentryBundle\Sentry') ? 'Sentry\SentryBundle\Sentry' : 'Sentry\State\HubInterface';

        $container
            ->register('workerman.sentry_request_scope', SentryRequestScope::class)
            ->setArguments([new Reference($sentry, ContainerInterface::NULL_ON_INVALID_REFERENCE)])
            ->addTag('kernel.event_listener', ['event' => WorkerStoppingEvent::class, 'method' => 'flush', 'priority' => -1024]);

        $container->getDefinition('workerman.http_request_handler')
            ->setArgument('$sentry', new Reference('workerman.sentry_request_scope'));
    }
}

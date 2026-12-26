<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\DependencyInjection;

use CrazyGoat\WorkermanBundle\DependencyInjection\IntegrationsPass;
use CrazyGoat\WorkermanBundle\Event\WorkerStoppingEvent;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class IntegrationsPassTest extends TestCase
{
    public function testBothIntegrationsAreOnByDefaultWithACheckEvery30Seconds(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(new WorkermanBundle(), null, 'workerman'), [[]]);

        $this->assertSame(['doctrine' => ['enabled' => true, 'check_interval' => 30], 'sentry' => true], $config['integrations']);
    }

    public function testNothingIsAddedWithoutTheBundles(): void
    {
        $container = $this->process(true, []);

        $this->assertFalse($container->has('workerman.doctrine_connection_middleware'));
        $this->assertFalse($container->has('workerman.sentry_request_scope'));
        $this->assertSame([], $container->getDefinition('workerman.http_request_handler')->getArguments());
    }

    public function testTheInstalledBundlesAreWiredToTheHandler(): void
    {
        $container = $this->process(true, ['doctrine', 'sentry.client', 'Sentry\State\HubInterface']);

        $handler = $container->getDefinition('workerman.http_request_handler');
        $this->assertSame('workerman.doctrine_connection_middleware', (string) $handler->getArgument('$doctrine'));
        $this->assertSame('workerman.sentry_request_scope', (string) $handler->getArgument('$sentry'));
        $this->assertTrue($container->getDefinition('workerman.doctrine_connection_middleware')->hasTag('kernel.reset'));
        $this->assertSame(
            WorkerStoppingEvent::class,
            $container->getDefinition('workerman.sentry_request_scope')->getTag('kernel.event_listener')[0]['event'],
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function services(): iterable
    {
        yield 'doctrine' => ['workerman.doctrine_connection_middleware'];
        yield 'sentry' => ['workerman.sentry_request_scope'];
    }

    #[DataProvider('services')]
    public function testTheOptionsTurnTheIntegrationsOff(string $service): void
    {
        $this->assertFalse($this->process(false, ['doctrine', 'sentry.client'])->has($service));
    }

    /**
     * @param list<string> $installed
     */
    private function process(bool $enabled, array $installed): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('workerman.integrations', [
            'doctrine' => ['enabled' => $enabled, 'check_interval' => 30],
            'sentry' => $enabled,
        ]);
        $container->register('workerman.http_request_handler', \stdClass::class);
        foreach ($installed as $id) {
            $container->register($id, \stdClass::class);
        }

        (new IntegrationsPass())->process($container);

        return $container;
    }
}

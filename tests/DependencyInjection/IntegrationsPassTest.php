<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\DependencyInjection;

use CrazyGoat\WorkermanBundle\DependencyInjection\IntegrationsPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class IntegrationsPassTest extends TestCase
{
    public function testNothingIsAddedWithoutTheBundles(): void
    {
        $container = $this->process(true, []);

        $this->assertFalse($container->has('workerman.doctrine_connection_middleware'));
        $this->assertSame([], $container->getDefinition('workerman.http_request_handler')->getArguments());
    }

    public function testTheInstalledBundlesAreWiredToTheHandler(): void
    {
        $container = $this->process(true, ['doctrine']);

        $handler = $container->getDefinition('workerman.http_request_handler');
        $this->assertSame('workerman.doctrine_connection_middleware', (string) $handler->getArgument('$doctrine'));
        $this->assertTrue($container->getDefinition('workerman.doctrine_connection_middleware')->hasTag('kernel.reset'));
    }

    public function testTheOptionTurnsDoctrineOff(): void
    {
        $this->assertFalse($this->process(false, ['doctrine'])->has('workerman.doctrine_connection_middleware'));
    }

    /**
     * @param list<string> $installed
     */
    private function process(bool $enabled, array $installed): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('workerman.integrations', [
            'doctrine' => ['enabled' => $enabled, 'check_interval' => 30],
        ]);
        $container->register('workerman.http_request_handler', \stdClass::class);
        foreach ($installed as $id) {
            $container->register($id, \stdClass::class);
        }

        (new IntegrationsPass())->process($container);

        return $container;
    }
}

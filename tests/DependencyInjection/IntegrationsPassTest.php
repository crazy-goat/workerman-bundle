<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\DependencyInjection;

use CrazyGoat\WorkermanBundle\DependencyInjection\IntegrationsPass;
use CrazyGoat\WorkermanBundle\Integration\TelemetryFlusher;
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

        $this->assertSame(['doctrine' => ['enabled' => true, 'check_interval' => 30], 'sentry' => true, 'opentelemetry' => true], $config['integrations']);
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
            'workerman.sentry_request_scope',
            (string) $container->getDefinition('workerman.telemetry')->getArgument(1),
        );
    }

    public function testSentryAloneAddsTheFlusherWithoutOpenTelemetry(): void
    {
        $flusher = $this->process(true, ['sentry.client'], 'OpenTelemetry\\SDK\\Trace\\NotInstalled')->getDefinition('workerman.telemetry');

        $this->assertTrue($flusher->isPublic());
        $this->assertFalse($flusher->getArgument(2));
    }

    public function testOpenTelemetryAddsAPublicServiceWhenTheSdkIsInstalled(): void
    {
        $this->assertTrue($this->process(true, [])->getDefinition('workerman.telemetry')->isPublic());
    }

    public function testWithoutTheOpenTelemetrySdkNothingIsAdded(): void
    {
        $container = $this->process(true, [], 'OpenTelemetry\\SDK\\Trace\\NotInstalled');

        $this->assertFalse($container->has('workerman.telemetry'));
        $this->assertNull(TelemetryFlusher::fromContainer($container));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function services(): iterable
    {
        yield 'doctrine' => ['workerman.doctrine_connection_middleware'];
        yield 'sentry' => ['workerman.sentry_request_scope'];
        yield 'telemetry' => ['workerman.telemetry'];
    }

    #[DataProvider('services')]
    public function testTheOptionsTurnTheIntegrationsOff(string $service): void
    {
        $this->assertFalse($this->process(false, ['doctrine', 'sentry.client'])->has($service));
    }

    /**
     * @param list<string> $installed
     */
    private function process(bool $enabled, array $installed, ?string $openTelemetryClass = null): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('workerman.integrations', [
            'doctrine' => ['enabled' => $enabled, 'check_interval' => 30],
            'sentry' => $enabled,
            'opentelemetry' => $enabled,
        ]);
        $container->register('workerman.http_request_handler', \stdClass::class);
        foreach ($installed as $id) {
            $container->register($id, \stdClass::class);
        }

        ($openTelemetryClass === null ? new IntegrationsPass() : new IntegrationsPass($openTelemetryClass))->process($container);

        return $container;
    }
}

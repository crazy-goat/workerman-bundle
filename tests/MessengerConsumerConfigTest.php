<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\DependencyInjection\ConfigurationTreeBuilder;
use CrazyGoat\WorkermanBundle\DependencyInjection\MessengerConsumersPass;
use CrazyGoat\WorkermanBundle\Exception\InvalidMessengerConfigException;
use CrazyGoat\WorkermanBundle\Messenger\ConsumerConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Loader\DefinitionFileLoader;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/995
 */
final class MessengerConsumerConfigTest extends TestCase
{
    private const RECEIVERS = ['async', 'failed'];

    public function testOptionsBecomeOptionsOfTheConsumeCommand(): void
    {
        [$consumer] = ConsumerConfig::listFromConfig($this->process([[
            'transports' => ['async', 'failed'],
            'processes' => 2,
            'limit' => 10,
            'memory_limit' => '128M',
            'time_limit' => 3600,
            'failure_limit' => 3,
            'sleep' => 0,
            'bus' => 'command.bus',
            'queues' => ['high'],
        ]]), self::RECEIVERS);

        $this->assertSame('async,failed', $consumer->name());
        $this->assertSame(2, $consumer->processes);
        $this->assertSame([
            'limit' => 10,
            'time-limit' => 3600,
            'failure-limit' => 3,
            'sleep' => 0,
            'memory-limit' => '128M',
            'bus' => 'command.bus',
            'queues' => ['high'],
        ], $consumer->options);
    }

    public function testOnlyTheTransportsAreRequired(): void
    {
        [$consumer] = ConsumerConfig::listFromConfig($this->process([['transports' => ['async'], 'limit' => null]]), self::RECEIVERS);

        $this->assertSame(1, $consumer->processes);
        $this->assertSame([], $consumer->options);
    }

    public function testNoBlockGivesAnEmptyList(): void
    {
        $this->assertSame([], $this->process([]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidEntries(): iterable
    {
        yield 'no transports' => [[]];
        yield 'empty transports' => [['transports' => []]];
        yield 'negative processes' => [['transports' => ['async'], 'processes' => -1]];
        yield 'zero limit' => [['transports' => ['async'], 'limit' => 0]];
        yield 'zero time_limit' => [['transports' => ['async'], 'time_limit' => 0]];
        yield 'zero failure_limit' => [['transports' => ['async'], 'failure_limit' => 0]];
        yield 'negative sleep' => [['transports' => ['async'], 'sleep' => -1]];
        yield 'memory_limit unit' => [['transports' => ['async'], 'memory_limit' => '10X']];
        yield 'memory_limit zero' => [['transports' => ['async'], 'memory_limit' => 0]];
        yield 'unknown key' => [['transports' => ['async'], 'no_reset' => true]];
    }

    /**
     * @param array<string, mixed> $entry
     */
    #[DataProvider('invalidEntries')]
    public function testInvalidValuesFailAtBuildTime(array $entry): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process([$entry]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidResolvedEntries(): iterable
    {
        yield 'no transports' => [[], 'at least one transport'];
        yield 'transport type' => [['transports' => [5]], 'transports" must be a list of names'];
        yield 'queue type' => [['transports' => ['async'], 'queues' => ['']], 'queues" must be a list of names'];
        yield 'processes string' => [['transports' => ['async'], 'processes' => '2'], '%env(int:NAME)%'];
        yield 'zero limit' => [['transports' => ['async'], 'limit' => 0], 'limit" must be an integer of at least 1'];
        yield 'memory_limit' => [['transports' => ['async'], 'memory_limit' => 'lots'], 'memory_limit" must be'];
        yield 'unknown transport' => [['transports' => ['nope']], 'Known transports: async, failed.'];
    }

    /**
     * @param array<string, mixed> $entry
     */
    #[DataProvider('invalidResolvedEntries')]
    public function testResolvedValuesAreCheckedAtStart(array $entry, string $message): void
    {
        $this->expectException(InvalidMessengerConfigException::class);
        $this->expectExceptionMessage($message);

        ConsumerConfig::listFromConfig([$entry], self::RECEIVERS);
    }

    public function testCompilerPassRecordsTheTransportNames(): void
    {
        $container = $this->container([['transports' => ['async']]]);

        (new MessengerConsumersPass())->process($container);

        $calls = $container->getDefinition('workerman.config_loader')->getMethodCalls();
        $this->assertSame(['setMessengerReceivers', [self::RECEIVERS]], $calls[1]);
    }

    public function testCompilerPassLeavesAnApplicationWithoutTheBlockAlone(): void
    {
        $container = $this->container([]);

        (new MessengerConsumersPass())->process($container);

        $this->assertCount(1, $container->getDefinition('workerman.config_loader')->getMethodCalls());
    }

    public function testCompilerPassRejectsAnUnknownTransport(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown transport "nope" in "workerman.messenger[0].transports". Known transports: async, failed.');

        (new MessengerConsumersPass())->process($this->container([['transports' => ['nope']]]));
    }

    public function testCompilerPassLeavesAnEnvValueToTheStart(): void
    {
        $container = $this->container([]);
        $placeholder = $container->getParameterBag()->get('env(WMB_TRANSPORT)');
        $container = $this->container([['transports' => [$placeholder]]], $container);

        (new MessengerConsumersPass())->process($container);

        $this->assertCount(2, $container->getDefinition('workerman.config_loader')->getMethodCalls());
    }

    /**
     * @param list<array<string, mixed>> $messenger
     */
    private function container(array $messenger, ?ContainerBuilder $container = null): ContainerBuilder
    {
        $container ??= new ContainerBuilder();
        $container->setDefinition('workerman.config_loader', (new Definition())->addMethodCall('setWorkermanConfig', [['messenger' => $messenger]]));
        $command = (new Definition())->setArguments([null, null, null, null, self::RECEIVERS]);
        $container->setDefinition('console.command.messenger_consume_messages', $command);

        return $container;
    }

    /**
     * @param list<array<string, mixed>> $messenger
     * @return mixed[]
     */
    private function process(array $messenger): array
    {
        $treeBuilder = new TreeBuilder('workerman');
        $loader = new DefinitionFileLoader($treeBuilder, new FileLocator(), new ContainerBuilder());
        (new ConfigurationTreeBuilder())->configure(new DefinitionConfigurator($treeBuilder, $loader, __DIR__, __FILE__));
        $config = (new Processor())->process($treeBuilder->buildTree(), [['messenger' => $messenger]]);
        $this->assertIsArray($config['messenger']);

        return $config['messenger'];
    }
}

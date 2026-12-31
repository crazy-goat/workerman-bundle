<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\DependencyInjection;

use CrazyGoat\WorkermanBundle\DependencyInjection\ConfigurationTreeBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Loader\DefinitionFileLoader;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;

final class MaxRequestsConfigurationTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, int>}>
     */
    public static function provideInvalidMaxRequestsOverrides(): iterable
    {
        yield 'requests zero' => [['requests' => 0]];
        yield 'requests negative' => [['requests' => -5]];
        yield 'dispersion negative' => [['dispersion' => -1]];
        yield 'dispersion above 100' => [['dispersion' => 101]];
    }

    /**
     * @param array<string, int> $override
     */
    #[DataProvider('provideInvalidMaxRequestsOverrides')]
    public function testConfiguredTreeRejectsOutOfRangeMaxRequestsValues(array $override): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $this->expectException(InvalidConfigurationException::class);

        $processor->process($node, [[
            'reload_strategy' => [
                'max_requests' => $override,
            ],
        ]]);
    }

    public function testConfiguredTreeAcceptsMaxRequestsBoundaries(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $config = $processor->process($node, [[
            'reload_strategy' => [
                'max_requests' => [
                    'active' => true,
                    'requests' => 1,
                    'dispersion' => 100,
                ],
            ],
        ]]);

        self::assertSame(1, $config['reload_strategy']['max_requests']['requests']);
        self::assertSame(100, $config['reload_strategy']['max_requests']['dispersion']);
    }

    public function testConfiguredTreeAcceptsZeroDispersion(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $config = $processor->process($node, [[
            'reload_strategy' => [
                'max_requests' => [
                    'requests' => 1000,
                    'dispersion' => 0,
                ],
            ],
        ]]);

        self::assertSame(1000, $config['reload_strategy']['max_requests']['requests']);
        self::assertSame(0, $config['reload_strategy']['max_requests']['dispersion']);
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();
    }

    private function createDefinitionConfigurator(): DefinitionConfigurator
    {
        $treeBuilder = new TreeBuilder('workerman');
        $fileLocator = new FileLocator();
        $loader = new DefinitionFileLoader($treeBuilder, $fileLocator);

        return new DefinitionConfigurator($treeBuilder, $loader, __FILE__, __FILE__);
    }
}

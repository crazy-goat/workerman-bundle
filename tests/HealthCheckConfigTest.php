<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\DependencyInjection\ConfigurationTreeBuilder;
use CrazyGoat\WorkermanBundle\Http\HealthCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Loader\DefinitionFileLoader;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;

final class HealthCheckConfigTest extends TestCase
{
    public function testItIsOffByDefaultAndTakesAPath(): void
    {
        self::assertNull($this->process([])['health_check']);
        self::assertSame('/_health', $this->process(['health_check' => '/_health'])['health_check']);

        $handler = static function (): void {
        };
        self::assertSame($handler, HealthCheck::decorate($handler, null));
        self::assertSame($handler, HealthCheck::decorate($handler, ''));
    }

    /**
     * @return iterable<array{mixed}>
     */
    public static function badPaths(): iterable
    {
        yield ['_health'];
        yield ['/'];
        yield ['/a b'];
        yield ['/a?b'];
        yield ['/a#b'];
        yield ["/a\n"];
        yield [1];
    }

    #[DataProvider('badPaths')]
    public function testABadPathFails(mixed $path): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['health_check' => $path]);
    }

    /**
     * @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    private function process(array $server): array
    {
        $tree = new TreeBuilder('workerman');
        $loader = new DefinitionFileLoader($tree, new FileLocator(__DIR__));
        (new ConfigurationTreeBuilder())->configure(new DefinitionConfigurator($tree, $loader, __DIR__, __FILE__));
        $config = (new Processor())->process($tree->buildTree(), [['servers' => [['name' => 's', ...$server]]]]);

        return $config['servers'][0];
    }
}

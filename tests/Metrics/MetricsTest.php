<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Metrics;

use CrazyGoat\WorkermanBundle\DependencyInjection\ConfigurationTreeBuilder;
use CrazyGoat\WorkermanBundle\Metrics\MetricsEndpoint;
use CrazyGoat\WorkermanBundle\Metrics\MetricsRenderer;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Loader\DefinitionFileLoader;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;

final class MetricsTest extends TestCase
{
    public function testLabelsAndReasonsCannotBreakTheFormat(): void
    {
        $text = (new MetricsRenderer())->render([[
            'server' => "a\"b\\c\nd",
            'worker' => 0,
            'values' => ['requests' => '7"} 1', 'reloads' => ['ttl' => 2, 'x"} 9' => 1]],
        ]]);

        self::assertStringContainsString('workerman_requests_total{server="a\"b\\\\c\nd",worker="0"} 7' . "\n", $text);
        self::assertStringContainsString('reason="ttl"} 2', $text);
        self::assertStringNotContainsString('x"}', $text);
    }

    public function testTheEndpointIsOffByDefault(): void
    {
        self::assertNull(MetricsEndpoint::fromConfig([], '/nowhere'));
        self::assertNull(MetricsEndpoint::fromConfig(['metrics' => ['enabled' => false]], '/nowhere'));
    }

    #[TestWith(['127.0.0.1:9100', true])]
    #[TestWith(['[::1]:9100', true])]
    #[TestWith(['localhost:9100', true])]
    #[TestWith(['9100', false])]
    #[TestWith(['127.0.0.1:0', false])]
    #[TestWith(['127.0.0.1:70000', false])]
    #[TestWith(['http://127.0.0.1:9100', false])]
    public function testAddress(string $listen, bool $valid): void
    {
        self::assertSame($valid, MetricsEndpoint::isAddress($listen));
    }

    public function testAnEmptyAddressStopsTheBuild(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('metrics.listen');

        $this->compile(['enabled' => true, 'listen' => '']);
    }

    public function testAnAddressFromAnEnvironmentVariableIsAccepted(): void
    {
        BaseNode::setPlaceholder('env_metrics_listen', ['string' => '']);
        try {
            self::assertSame('env_metrics_listen', $this->compile(['enabled' => true, 'listen' => 'env_metrics_listen'])['listen']);
        } finally {
            BaseNode::resetPlaceholders();
        }
    }

    public function testAnAddressFromTheEnvironmentIsCheckedAtStart(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        MetricsEndpoint::fromConfig(['metrics' => ['enabled' => true, 'listen' => 'nonsense']], '/nowhere');
    }

    /**
     * @param array<string, mixed> $metrics
     * @return array<string, mixed>
     */
    private function compile(array $metrics): array
    {
        $tree = new TreeBuilder('workerman');
        $loader = new DefinitionFileLoader($tree, new FileLocator(__DIR__));
        (new ConfigurationTreeBuilder())->configure(new DefinitionConfigurator($tree, $loader, __DIR__, __FILE__));

        return (new Processor())->process($tree->buildTree(), [['metrics' => $metrics]])['metrics'];
    }
}

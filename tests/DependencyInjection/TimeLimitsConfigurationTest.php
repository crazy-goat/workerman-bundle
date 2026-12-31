<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\DependencyInjection;

use CrazyGoat\WorkermanBundle\Reboot\TimedReload;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;

final class TimeLimitsConfigurationTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideWrongValues(): iterable
    {
        yield 'ttl seconds' => [['reload_strategy' => ['ttl' => ['seconds' => 0]]]];
        yield 'ttl jitter' => [['reload_strategy' => ['ttl' => ['jitter' => -1]]]];
        yield 'idle_ttl seconds' => [['reload_strategy' => ['idle_ttl' => ['seconds' => 0]]]];
        yield 'max_execution_time' => [['servers' => [['name' => 'web', 'max_execution_time' => -1]]]];
        yield 'hard_execution_time' => [['servers' => [['name' => 'web', 'hard_execution_time' => -1]]]];
        yield 'hard limit not above the soft limit' => [['servers' => [['name' => 'web', 'max_execution_time' => 5, 'hard_execution_time' => 5]]]];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('provideWrongValues')]
    public function testWrongValuesStopTheBuild(array $config): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load($config);
    }

    public function testBothStrategiesAreOffByDefault(): void
    {
        self::assertFalse($this->load([])->hasDefinition(TimedReload::SERVICE_ID));
    }

    public function testStrategyArguments(): void
    {
        $container = $this->load(['reload_strategy' => [
            'ttl' => ['active' => true, 'seconds' => 60, 'jitter' => 5],
        ]]);

        self::assertSame([60, 5, null], $container->getDefinition(TimedReload::SERVICE_ID)->getArguments());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder(new EnvPlaceholderParameterBag([
            'kernel.environment' => 'test',
            'kernel.debug' => false,
            'kernel.project_dir' => __DIR__,
            'kernel.cache_dir' => __DIR__,
            'kernel.build_dir' => __DIR__,
        ]));
        $extension = (new WorkermanBundle())->getContainerExtension();
        self::assertNotNull($extension);
        $container->registerExtension($extension);
        $extension->load([$config], $container);

        return $container;
    }
}

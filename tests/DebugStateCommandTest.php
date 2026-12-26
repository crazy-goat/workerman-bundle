<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Command\DebugStateCommand;
use CrazyGoat\WorkermanBundle\DependencyInjection\DebugStatePass;
use CrazyGoat\WorkermanBundle\DependencyInjection\ServicesConfigurator;
use CrazyGoat\WorkermanBundle\Test\Fixtures\State\CartCalculator;
use CrazyGoat\WorkermanBundle\Test\Fixtures\State\InlinedCounter;
use CrazyGoat\WorkermanBundle\Test\Fixtures\State\ReadonlyHolder;
use CrazyGoat\WorkermanBundle\Test\Fixtures\State\ResettableCounter;
use CrazyGoat\WorkermanBundle\Test\Fixtures\State\TaggedCounter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1006
 */
final class DebugStateCommandTest extends TestCase
{
    public function testItListsTheMutablePropertiesOfSharedServices(): void
    {
        $output = $this->run1006([]);

        self::assertMatchesRegularExpression('/app\.cart\s+\S+CartCalculator\s+(\$\w+(, )?)+/', $output);
        preg_match('/CartCalculator\s+(.+?)\s*$/m', $output, $match);
        $properties = explode(', ', $match[1] ?? '');
        sort($properties);
        self::assertSame(['$count', '$discount', '$items', '$log', '$setterOnly', '$tenant', '$total'], $properties);
        self::assertMatchesRegularExpression('/app\.holder \(inlined\)\s+\S+InlinedCounter\s+\$count/', $output);
    }

    public function testItSkipsResettableReadonlyAndNotSharedServices(): void
    {
        $output = $this->run1006([]);

        self::assertStringNotContainsString('ResettableCounter', $output);
        self::assertStringNotContainsString('TaggedCounter', $output);
        self::assertStringNotContainsString('ReadonlyHolder', $output);
        self::assertStringNotContainsString('app.not_shared', $output);
        self::assertStringContainsString('cannot see', $output);
    }

    public function testTheNamespaceOptionFiltersTheClasses(): void
    {
        self::assertStringContainsString('CartCalculator', $this->run1006(['--namespace' => 'CrazyGoat\WorkermanBundle\Test']));
        self::assertStringContainsString('No service with a mutable property found', $this->run1006(['--namespace' => 'App']));
    }

    public function testVendorClassesNeedTheVendorOption(): void
    {
        $services = [['vendor.input', \Symfony\Component\Console\Input\ArrayInput::class, []]];

        $without = new CommandTester(new DebugStateCommand($services, \dirname(__DIR__)));
        $without->execute([]);
        $with = new CommandTester(new DebugStateCommand($services, \dirname(__DIR__)));
        $with->execute(['--vendor' => true]);

        self::assertStringNotContainsString('vendor.input', $without->getDisplay());
        self::assertStringContainsString('vendor.input', $with->getDisplay());
    }

    public function testOnlyTheVendorDirectoryOfTheProjectIsSkipped(): void
    {
        $tester = new CommandTester(new DebugStateCommand([['vendor.input', \Symfony\Component\Console\Input\ArrayInput::class, []]], __DIR__));
        $tester->execute([]);

        self::assertStringContainsString('vendor.input', $tester->getDisplay());
    }

    public function testItCountsTheClassesThatItCannotRead(): void
    {
        $tester = new CommandTester(new DebugStateCommand([
            ['app.gone', 'App\Gone', []],
            ['app.gone_again', 'App\Gone', []],
            ['app.interface', \Countable::class, []],
            ['app.type', 'callable', []],
        ], __DIR__));
        $tester->execute([]);

        self::assertStringContainsString('1 classes could not be read', $tester->getDisplay());
    }

    public function testThePassEndsOnADefinitionThatHoldsItself(): void
    {
        $container = new ContainerBuilder();
        $container->register(DebugStateCommand::class)->setArguments([[], __DIR__]);
        $inline = new Definition(InlinedCounter::class);
        $inline->setArguments([$inline]);
        $container->register('app.holder', \stdClass::class)->addArgument($inline);
        (new DebugStatePass())->process($container);

        /** @var list<array{string, string, list<string>}> $services */
        $services = $container->getDefinition(DebugStateCommand::class)->getArgument(0);
        self::assertContains(['app.holder (inlined)', InlinedCounter::class, []], $services);
    }

    public function testTheCommandExistsOnlyInDebugMode(): void
    {
        foreach ([true, false] as $debug) {
            $container = new ContainerBuilder();
            $container->setParameter('kernel.project_dir', __DIR__);
            $container->setParameter('kernel.cache_dir', __DIR__);
            $container->setParameter('kernel.debug', $debug);
            $container->setParameter('kernel.environment', 'test');
            (new ServicesConfigurator())->configure([
                'response_chunk_size' => 1,
                'cache_warmup_timeout' => 1,
                'trusted_hosts' => [],
                'integrations' => [],
                'stop_timeout' => 2,
                'build' => [],
                'reload_strategy' => [
                    'always' => ['active' => false],
                    'max_requests' => ['active' => false],
                    'exception' => ['active' => false],
                    'memory' => ['active' => false],
                ],
            ], $container);

            self::assertSame($debug, $container->hasDefinition(DebugStateCommand::class));
        }
    }

    /**
     * @param array<string, string> $input
     */
    private function run1006(array $input): string
    {
        $container = new ContainerBuilder();
        $container->addCompilerPass(new DebugStatePass(), PassConfig::TYPE_AFTER_REMOVING);
        $container->register(DebugStateCommand::class)->setArguments([[], \dirname(__DIR__)])->setPublic(true);
        $container->register('app.cart', CartCalculator::class)->addMethodCall('setLogger', [new Definition(\stdClass::class)])->setPublic(true);
        $container->register('app.resettable', ResettableCounter::class)->setPublic(true);
        $container->register('app.tagged', TaggedCounter::class)->addTag('kernel.reset', ['method' => 'clear'])->setPublic(true);
        $container->register('app.not_shared', CartCalculator::class)->setShared(false)->setPublic(true);
        $container->register('app.inlined', InlinedCounter::class);
        $container->register('app.holder', ReadonlyHolder::class)->addArgument(new \Symfony\Component\DependencyInjection\Reference('app.inlined'))->setPublic(true);
        $container->compile();

        $command = $container->get(DebugStateCommand::class);
        self::assertInstanceOf(DebugStateCommand::class, $command);
        $tester = new CommandTester($command);
        $tester->execute($input, ['interactive' => false]);
        self::assertSame(0, $tester->getStatusCode());

        return $tester->getDisplay();
    }
}

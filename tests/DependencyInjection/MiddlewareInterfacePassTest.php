<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\DependencyInjection;

use CrazyGoat\WorkermanBundle\DependencyInjection\MiddlewareInterfacePass;
use CrazyGoat\WorkermanBundle\Exception\InvalidMiddlewareException;
use CrazyGoat\WorkermanBundle\Middleware\CompressionMiddleware;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class MiddlewareInterfacePassTest extends TestCase
{
    private ContainerBuilder $container;

    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
        $this->container->addCompilerPass(new MiddlewareInterfacePass(), PassConfig::TYPE_BEFORE_REMOVING);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function wrongServices(): iterable
    {
        yield 'definition' => ['wrong'];
        yield 'alias' => ['alias'];
        yield 'child definition' => ['child'];
    }

    #[DataProvider('wrongServices')]
    public function testAServiceThatIsNotAMiddlewareStopsTheBuild(string $id): void
    {
        $this->container->register('wrong', \stdClass::class)->setPublic(true);
        $this->container->setAlias('alias', 'wrong')->setPublic(true);
        $this->container->setDefinition('child', new ChildDefinition('wrong'))->setPublic(true);
        $this->configure($id);

        $this->expectException(InvalidMiddlewareException::class);
        $this->expectExceptionMessage(sprintf('Service "%s" from', $id));

        $this->container->compile();
    }

    public function testAMiddlewareAndServicesWithAnUnknownClassPass(): void
    {
        $this->container->register('right', CompressionMiddleware::class)->setPublic(true);
        $this->container->register('factory', \stdClass::class)->setFactory([self::class, 'wrongServices'])->setPublic(true);
        $this->container->register('synthetic', \stdClass::class)->setSynthetic(true)->setPublic(true);
        $this->container->register('decorated', \stdClass::class)->setPublic(true);
        $this->container->register('decorator', CompressionMiddleware::class)->setDecoratedService('decorated');
        $this->configure('right', 'factory', 'synthetic', 'decorated');

        $this->container->compile();

        $this->assertTrue($this->container->hasDefinition('right'));
    }

    private function configure(string ...$middlewares): void
    {
        $this->container->register('workerman.config_loader', WorkermanBundle::class)
            ->setPublic(true)
            ->addMethodCall('setWorkermanConfig', [['servers' => [['middlewares' => $middlewares]]]]);
    }
}

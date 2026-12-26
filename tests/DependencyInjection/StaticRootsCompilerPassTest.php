<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\DependencyInjection;

use CrazyGoat\WorkermanBundle\DependencyInjection\StaticRootsCompilerPass;
use CrazyGoat\WorkermanBundle\Middleware\StaticFilesMiddleware;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class StaticRootsCompilerPassTest extends TestCase
{
    private ContainerBuilder $container;

    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
        $this->container->addCompilerPass(new StaticRootsCompilerPass(), PassConfig::TYPE_BEFORE_REMOVING);
    }

    public function testRootDirectoryFromTheDefinitionIsRecorded(): void
    {
        $this->container->setParameter('app.public_dir', '/does/not/exist/public');
        $this->register('static_middleware')->setArguments(['%app.public_dir%']);
        $this->register('named_middleware')->setArguments(['$rootDirectory' => __DIR__]);
        $this->container->register('other', \stdClass::class)->setPublic(true);
        $this->container->setAlias('aliased', 'static_middleware')->setPublic(true);

        $this->compile(['aliased', 'named_middleware', 'other']);

        $this->assertSame(['/does/not/exist/public', __DIR__], $this->recorded('static_roots'));
    }

    public function testRootDirectoryFromABindingIsRecorded(): void
    {
        $this->register('static_middleware')->setBindings(['string $rootDirectory' => '/does/not/exist/bound']);

        $this->compile(['static_middleware']);

        $this->assertSame(['/does/not/exist/bound'], $this->recorded('static_roots'));
    }

    public function testRootDirectoryFromAParentDefinitionIsRecorded(): void
    {
        $this->container->register('parent_middleware', StaticFilesMiddleware::class)
            ->setAbstract(true)
            ->setArguments(['/does/not/exist/parent']);
        $this->container->setDefinition('child_middleware', new ChildDefinition('parent_middleware'))->setPublic(true);

        $this->compile(['child_middleware']);

        $this->assertSame(['/does/not/exist/parent'], $this->recorded('static_roots'));
    }

    public function testRootDirectoryOfADecoratedMiddlewareIsRecorded(): void
    {
        $this->register('static_middleware')->setArguments(['/does/not/exist/decorated']);
        foreach (['first_decorator', 'second_decorator'] as $id) {
            $this->container->register($id, \ArrayObject::class)
                ->setDecoratedService('static_middleware')
                ->setArguments([[new Reference('.inner')]]);
        }

        $this->compile(['static_middleware']);

        $this->assertSame(['/does/not/exist/decorated'], $this->recorded('static_roots'));
    }

    public function testRootDirectoryBehindADecoratorOfADecoratorIsRecorded(): void
    {
        $this->register('static_middleware')->setArguments(['/does/not/exist/decorated']);
        foreach (['first_decorator' => 'static_middleware', 'second_decorator' => 'first_decorator'] as $id => $decorated) {
            $this->container->register($id, \ArrayObject::class)
                ->setDecoratedService($decorated)
                ->setArguments([[new Reference('.inner')]]);
        }

        $this->compile(['static_middleware']);

        $this->assertSame(['/does/not/exist/decorated'], $this->recorded('static_roots'));
    }

    public function testBundleRegistersThePassSoABoundRootIsRecorded(): void
    {
        $this->container = new ContainerBuilder();
        (new WorkermanBundle())->build($this->container);
        $this->container->setParameter('workerman.trusted_hosts', []);
        foreach ([KernelInterface::class, 'logger', EventDispatcherInterface::class] as $id) {
            $this->container->register($id, \stdClass::class)->setSynthetic(true)->setPublic(true);
        }
        $this->register('static_middleware')->setBindings(['string $rootDirectory' => '/does/not/exist/bound']);

        $this->compile(['static_middleware']);

        $this->assertSame(['/does/not/exist/bound'], $this->recorded('static_roots'));
    }

    public function testRootDirectoryFromEnvVarIsListedAsUnchecked(): void
    {
        $this->register('env_middleware')->setArguments(['%env(APP_DIR)%/public']);
        $this->register('phar_middleware')->setArguments(['phar:///app.phar/public']);

        $this->compile(['env_middleware', 'phar_middleware']);

        $this->assertSame([], $this->recorded('static_roots'));
        $this->assertSame(['env_middleware'], $this->recorded('unchecked_static_roots'));
    }

    public function testFactoryBuiltMiddlewareArgumentsAreIgnored(): void
    {
        $this->register('factory_middleware')
            ->setFactory([new Reference('app.static_files_factory'), 'create'])
            ->setArguments(['shop']);
        $this->container->register('app.static_files_factory', \stdClass::class);

        $this->compile(['factory_middleware']);

        $this->assertSame([], $this->recorded('static_roots'));
        $this->assertSame([], $this->recorded('unchecked_static_roots'));
    }

    private function register(string $id): Definition
    {
        return $this->container->register($id, StaticFilesMiddleware::class)->setPublic(true);
    }

    /**
     * @param list<string> $middlewares
     */
    private function compile(array $middlewares): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class)
            ->setPublic(true)
            ->addMethodCall('setWorkermanConfig', [['servers' => [['name' => 'a', 'middlewares' => $middlewares]]]]);

        $this->container->compile();
    }

    /**
     * @return list<string>
     */
    private function recorded(string $key): array
    {
        [[, $arguments]] = $this->container->getDefinition('workerman.config_loader')->getMethodCalls();

        return $arguments[0][$key];
    }
}

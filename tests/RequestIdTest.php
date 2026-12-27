<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\DependencyInjection\ConfigurationTreeBuilder;
use CrazyGoat\WorkermanBundle\DependencyInjection\ServicesConfigurator;
use CrazyGoat\WorkermanBundle\Http\RequestId;
use CrazyGoat\WorkermanBundle\Integration\RequestIdLogProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1312
 */
final class RequestIdTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
    }

    /**
     * @return iterable<string, array{string, mixed, bool}>
     */
    public static function headers(): iterable
    {
        yield 'UUID' => ['10.0.0.1', '8d0f9e2a-1c57-4a43-9f3e-0b7f1a2c9d10', true];
        yield '128 characters' => ['10.0.0.1', \str_repeat('a', 128), true];
        yield 'untrusted peer' => ['203.0.113.1', 'abc', false];
        yield 'too long' => ['10.0.0.1', \str_repeat('a', 129), false];
        yield 'empty' => ['10.0.0.1', '', false];
        yield 'space' => ['10.0.0.1', 'a b', false];
        yield 'two headers' => ['10.0.0.1', 'a,b', false];
        yield 'trailing newline' => ['10.0.0.1', "abc\n", false];
        yield 'control byte' => ['10.0.0.1', "a\x1bb", false];
        yield 'not set' => ['10.0.0.1', null, false];
    }

    #[DataProvider('headers')]
    public function testWhichHeaderIsKept(string $peer, mixed $header, bool $kept): void
    {
        Request::setTrustedProxies(['10.0.0.0/8'], Request::HEADER_X_FORWARDED_FOR);

        $id = RequestId::choose($peer, $header);

        if ($kept) {
            self::assertSame($header, $id);
        } else {
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $id);
        }
    }

    public function testTheProcessorLeavesARecordOutsideARequest(): void
    {
        self::assertSame(['extra' => []], (new RequestIdLogProcessor())(['extra' => []]));
    }

    #[TestWith([true, true])]
    #[TestWith([false, false])]
    public function testTheProcessorIsRegisteredOnlyWithTheOption(bool $enabled, bool $registered): void
    {
        $container = new \Symfony\Component\DependencyInjection\ContainerBuilder();
        $container->setParameter('kernel.project_dir', __DIR__);
        $container->setParameter('kernel.cache_dir', __DIR__);
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.environment', 'test');

        $config = (new \Symfony\Component\Config\Definition\Processor())->process(
            $this->tree(),
            [['servers' => [['name' => 'web', 'listen' => 'http://127.0.0.1:8080', 'request_id' => $enabled]]]],
        );
        (new ServicesConfigurator())->configure($config, $container);

        self::assertSame($registered, $container->hasDefinition('workerman.request_id_processor'));
    }

    private function tree(): \Symfony\Component\Config\Definition\NodeInterface
    {
        $builder = new \Symfony\Component\Config\Definition\Builder\TreeBuilder('workerman');
        $loader = new \Symfony\Component\Config\Definition\Loader\DefinitionFileLoader($builder, new \Symfony\Component\Config\FileLocator(__DIR__));
        (new ConfigurationTreeBuilder())->configure(new \Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator($builder, $loader, __DIR__, __FILE__));

        return $builder->buildTree();
    }
}

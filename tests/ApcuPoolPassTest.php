<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\Fixtures\CachePoolKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1012
 */
final class ApcuPoolPassTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function cacheConfigs(): iterable
    {
        $apcu = ['adapter' => 'cache.adapter.apcu'];
        yield 'default config, also with cache.system' => [[], false];
        yield 'a filesystem pool' => [['pools' => ['app.shared' => ['adapter' => 'cache.adapter.filesystem']]], false];
        yield 'an APCu pool' => [['pools' => ['app.shared' => $apcu]], true];
        yield 'cache.app' => [['app' => 'cache.adapter.apcu'], true];
        yield 'a pool with an APCu parent' => [['pools' => ['app.parent' => $apcu, 'app.child' => ['adapter' => 'app.parent']]], true];
        yield 'a chain' => [['pools' => ['app.chain' => ['adapters' => ['cache.adapter.apcu', 'cache.adapter.filesystem']]]], true];
    }

    /**
     * @param array<string, mixed> $cache
     */
    #[DataProvider('cacheConfigs')]
    public function testItFindsTheApcuPoolsOfTheApplication(array $cache, bool $used): void
    {
        $container = (new CachePoolKernel($cache, \dirname(__DIR__)))->compiledContainer();

        $calls = \array_column($container->getDefinition('workerman.config_loader')->getMethodCalls(), 0);

        self::assertSame($used, \in_array('setApcuPoolUsed', $calls, true));
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\DependencyInjection;

use CrazyGoat\WorkermanBundle\DependencyInjection\ConfigurationTreeBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Loader\DefinitionFileLoader;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\Config\FileLocator;

final class ConfigurationTreeBuilderTest extends TestCase
{
    public function testConfigureBuildsValidTree(): void
    {
        $configurator = $this->createDefinitionConfigurator();

        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);
    }

    public function testXSendfileIsOffByDefault(): void
    {
        self::assertSame(['enabled' => false, 'header' => 'X-Sendfile', 'roots' => []], $this->processXSendfile([]));
    }

    /**
     * @return iterable<string, array{mixed[]}>
     */
    public static function provideInvalidXSendfileOptions(): iterable
    {
        yield 'enabled without roots' => [['enabled' => true]];
        yield 'unknown header' => [['header' => 'X-LIGHTTPD-send-file']];
    }

    /**
     * @param mixed[] $options
     */
    #[DataProvider('provideInvalidXSendfileOptions')]
    public function testInvalidXSendfileOptionsAreRejected(array $options): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processXSendfile($options);
    }

    /**
     * @param mixed[] $options
     * @return mixed[]
     */
    private function processXSendfile(array $options): array
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);
        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $config = (new Processor())->process($root->getNode(true), [$options === [] ? [] : ['x_sendfile' => $options]]);

        return $config['x_sendfile'];
    }

    public function testConfiguredTreeProcessesFullConfig(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $config = $processor->process($node, [[
            'user' => 'www-data',
            'group' => 'www-data',
            'stop_timeout' => 5,
            'cache_warmup_timeout' => 60,
            'status_timeout' => 10,
            'pid_file' => '/tmp/workerman.pid',
            'log_file' => '/tmp/workerman.log',
            'stdout_file' => '/tmp/workerman.stdout.log',
            'servers' => [
                [
                    'name' => 'web',
                    'listen' => 'http://0.0.0.0:80',
                    'processes' => 4,
                ],
            ],
        ]]);

        self::assertSame('www-data', $config['user']);
        self::assertSame('www-data', $config['group']);
        self::assertSame(5, $config['stop_timeout']);
        self::assertSame(60, $config['cache_warmup_timeout']);
        self::assertSame(10, $config['status_timeout']);
        self::assertSame('/tmp/workerman.pid', $config['pid_file']);
        self::assertCount(1, $config['servers']);
        self::assertSame('web', $config['servers'][0]['name']);
    }

    public function testConfiguredTreeAppliesDefaults(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $config = $processor->process($node, [[]]);

        self::assertSame(2, $config['stop_timeout']);
        self::assertFalse($config['graceful_sigterm']);
        self::assertSame(30, $config['graceful_stop_timeout']);
        self::assertSame(30, $config['cache_warmup_timeout']);
        self::assertSame(5, $config['status_timeout']);
        self::assertSame(120, $config['connection_timeout']);
        self::assertSame(30, $config['keepalive_timeout']);
        self::assertSame(8192, $config['response_chunk_size']);
        self::assertFalse($config['reload_strategy']['max_requests']['active']);
        self::assertTrue($config['reload_strategy']['exception']['active']);
        self::assertFalse($config['reload_strategy']['file_monitor']['active']);
        self::assertSame(3, $config['reload_strategy']['file_monitor']['polling_interval']);
        self::assertSame(500, $config['reload_strategy']['file_monitor']['max_files_per_tick']);
        self::assertFalse($config['reload_strategy']['always']['active']);
        self::assertFalse($config['reload_strategy']['memory']['active']);
    }

    public function testConfiguredTreeParsesGracefulSigterm(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $config = $processor->process($root->getNode(true), [[
            'graceful_sigterm' => true,
            'graceful_stop_timeout' => 10,
        ]]);

        self::assertTrue($config['graceful_sigterm']);
        self::assertSame(10, $config['graceful_stop_timeout']);
    }

    public function testConfiguredTreeRejectsNonPositiveGracefulStopTimeout(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();

        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);

        $processor->process($root->getNode(true), [['graceful_stop_timeout' => 0]]);
    }

    public function testConfiguredTreeParsesConnectionTimeouts(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $config = $processor->process($node, [[
            'connection_timeout' => 60,
            'keepalive_timeout' => 15,
        ]]);

        self::assertSame(60, $config['connection_timeout']);
        self::assertSame(15, $config['keepalive_timeout']);
    }

    public function testConfiguredTreeAcceptsZeroTimeouts(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $config = $processor->process($node, [[
            'connection_timeout' => 0,
            'keepalive_timeout' => 0,
        ]]);

        self::assertSame(0, $config['connection_timeout']);
        self::assertSame(0, $config['keepalive_timeout']);
    }

    /**
     * @return iterable<string, array{array<string, int>}>
     */
    public static function provideNegativeTimeoutOverrides(): iterable
    {
        yield 'connection_timeout' => [['connection_timeout' => -1]];
        yield 'keepalive_timeout' => [['keepalive_timeout' => -1]];
    }

    /**
     * @param array<string, int> $override
     */
    #[DataProvider('provideNegativeTimeoutOverrides')]
    public function testConfiguredTreeRejectsNegativeTimeouts(array $override): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);

        $processor->process($node, [$override]);
    }

    /**
     * @return iterable<string, array{array<string, int>}>
     */
    public static function provideInvalidFileMonitorPollingOverrides(): iterable
    {
        yield 'polling_interval zero' => [['polling_interval' => 0]];
        yield 'polling_interval negative' => [['polling_interval' => -1]];
        yield 'max_files_per_tick zero' => [['max_files_per_tick' => 0]];
        yield 'max_files_per_tick negative' => [['max_files_per_tick' => -1]];
    }

    /**
     * @param array<string, int> $override
     */
    #[DataProvider('provideInvalidFileMonitorPollingOverrides')]
    public function testConfiguredTreeRejectsNonPositiveFileMonitorPollingValues(array $override): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);

        $processor->process($node, [[
            'reload_strategy' => [
                'file_monitor' => $override,
            ],
        ]]);
    }

    public function testConfiguredTreeParsesFileMonitorPollingValues(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $config = $processor->process($node, [[
            'reload_strategy' => [
                'file_monitor' => [
                    'active' => true,
                    'polling_interval' => 10,
                    'max_files_per_tick' => 250,
                ],
            ],
        ]]);

        self::assertSame(10, $config['reload_strategy']['file_monitor']['polling_interval']);
        self::assertSame(250, $config['reload_strategy']['file_monitor']['max_files_per_tick']);
    }

    public function testConfiguredTreeAcceptsFileMonitorPollingBoundaryOne(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $config = $processor->process($node, [[
            'reload_strategy' => [
                'file_monitor' => [
                    'polling_interval' => 1,
                    'max_files_per_tick' => 1,
                ],
            ],
        ]]);

        self::assertSame(1, $config['reload_strategy']['file_monitor']['polling_interval']);
        self::assertSame(1, $config['reload_strategy']['file_monitor']['max_files_per_tick']);
    }

    public function testConfiguredTreeParsesServerBodySizeCap(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $config = $processor->process($node, [[
            'servers' => [
                [
                    'name' => 'api',
                    'listen' => 'http://0.0.0.0:80',
                    'body_size_cap' => 1048576,
                ],
                [
                    'name' => 'upload',
                    'listen' => 'http://0.0.0.0:8080',
                ],
            ],
        ]]);

        self::assertCount(2, $config['servers']);
        self::assertSame(1048576, $config['servers'][0]['body_size_cap']);
        self::assertNull($config['servers'][1]['body_size_cap']);
    }

    /**
     * @return iterable<string, array{array<string, int|string>}>
     */
    public static function provideInvalidServerProcessesOverrides(): iterable
    {
        yield 'zero' => [['name' => 'web', 'listen' => 'http://0.0.0.0:80', 'processes' => 0]];
        yield 'negative' => [['name' => 'web', 'listen' => 'http://0.0.0.0:80', 'processes' => -1]];
    }

    /**
     * @param array<string, int|string> $override
     */
    #[DataProvider('provideInvalidServerProcessesOverrides')]
    public function testConfiguredTreeRejectsNonPositiveServerProcesses(array $override): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);

        $processor->process($node, [[
            'servers' => [$override],
        ]]);
    }

    public function testConfiguredTreeAcceptsMinimumServerProcesses(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $config = $processor->process($node, [[
            'servers' => [
                [
                    'name' => 'web',
                    'listen' => 'http://0.0.0.0:80',
                    'processes' => 1,
                ],
                [
                    'name' => 'other',
                    'listen' => 'http://0.0.0.0:8080',
                ],
            ],
        ]]);

        self::assertSame(1, $config['servers'][0]['processes']);
        self::assertNull($config['servers'][1]['processes']);
    }

    public function testConfiguredTreeValidatesRequiredServerName(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);

        $processor->process($node, [[
            'servers' => [
                [
                    'listen' => 'http://0.0.0.0:80',
                ],
            ],
        ]]);
    }

    public function testMemoryNodeDoesNotSetDefaultForActive(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $config = $processor->process($node, [[]]);

        self::assertFalse($config['reload_strategy']['memory']['active']);
        self::assertSame(134_217_728, $config['reload_strategy']['memory']['limit']);
        self::assertSame(100_663_296, $config['reload_strategy']['memory']['gc_limit']);
        self::assertSame(60, $config['reload_strategy']['memory']['gc_cooldown']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideDeprecatedNodes(): iterable
    {
        yield 'serve_files' => [['serve_files' => true]];
        yield 'root_dir' => [['root_dir' => '/tmp']];
        yield 'static_files' => [['static_files' => ['allowed_extensions' => ['png']]]];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('provideDeprecatedNodes')]
    public function testConfiguredTreeDeprecatesLegacyStaticFileNodes(array $override): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $node = $root->getNode(true);

        $deprecationMessage = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$deprecationMessage): bool {
            if ($errno === \E_USER_DEPRECATED) {
                $deprecationMessage = $errstr;

                return true;
            }

            return false;
        });

        try {
            $processor->process($node, [[
                'servers' => [
                    [
                        'name' => 'web',
                        'listen' => 'http://0.0.0.0:80',
                    ] + $override,
                ],
            ]]);
        } finally {
            restore_error_handler();
        }

        self::assertNotNull($deprecationMessage, 'Expected a config deprecation for the deprecated node');
        self::assertStringContainsString('Will be removed in 1.0', $deprecationMessage);
    }

    public function testRuntimeDirIsDeprecatedOnlyWhenItIsSet(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);
        $root = $configurator->rootNode();
        $node = $root->getNode(true);
        $messages = [];
        set_error_handler(static function (int $level, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            $processor = new Processor();
            $processor->process($node, [[]]);
            $withoutTheOption = \count($messages);

            $processor->process($node, [['runtime_dir' => '/var/run/app']]);
        } finally {
            restore_error_handler();
        }

        self::assertSame(0, $withoutTheOption);
        self::assertCount(1, $messages);
        self::assertStringContainsString('WORKERMAN_RUNTIME_DIR', \implode('', $messages));
    }

    public function testDeprecatedStaticFileNodeInfoTextsAreDistinct(): void
    {
        $infos = $this->legacyStaticFileNodeInfos();

        self::assertNotSame(
            $infos['serve_files'],
            $infos['root_dir'],
            'serve_files and root_dir must not share identical info() text',
        );
    }

    public function testDeprecatedStaticFileNodeInfoNamesDeprecationAndReplacement(): void
    {
        foreach ($this->legacyStaticFileNodeInfos() as $name => $info) {
            self::assertStringContainsStringIgnoringCase(
                'deprecat',
                $info,
                sprintf('%s info() must name the deprecation', $name),
            );
            self::assertStringContainsString(
                'StaticFilesMiddleware',
                $info,
                sprintf('%s info() must name the StaticFilesMiddleware replacement', $name),
            );
        }
    }

    /**
     * @return array<string, string>
     */
    private function legacyStaticFileNodeInfos(): array
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $rootNode = $root->getNode(true);
        self::assertInstanceOf(ArrayNode::class, $rootNode);

        $servers = $rootNode->getChildren()['servers'] ?? null;
        self::assertInstanceOf(PrototypedArrayNode::class, $servers);

        $prototype = $servers->getPrototype();
        self::assertInstanceOf(ArrayNode::class, $prototype);

        $infos = [];
        foreach (['serve_files', 'root_dir', 'static_files'] as $name) {
            $node = $prototype->getChildren()[$name] ?? null;
            self::assertInstanceOf(BaseNode::class, $node, sprintf('missing config node %s', $name));
            $infos[$name] = (string) $node->getInfo();
        }

        return $infos;
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();
    }

    public function testRestartDefaultsAreOff(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $config = $processor->process($root->getNode(true), [[]]);

        self::assertSame([
            'delay' => 0,
            'max_delay' => 60,
            'max_failures' => 10,
            'healthy_after' => 30,
        ], $config['restart']);
    }

    public function testRestartAcceptsValues(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $config = $processor->process($root->getNode(true), [[
            'restart' => [
                'delay' => 2,
                'max_delay' => 30,
                'max_failures' => 5,
                'healthy_after' => 60,
            ],
        ]]);

        self::assertSame(2, $config['restart']['delay']);
        self::assertSame(30, $config['restart']['max_delay']);
        self::assertSame(5, $config['restart']['max_failures']);
        self::assertSame(60, $config['restart']['healthy_after']);
    }

    /**
     * @return iterable<string, array{array<string, int>}>
     */
    public static function provideNegativeRestartOverrides(): iterable
    {
        foreach (['delay', 'max_delay', 'max_failures', 'healthy_after'] as $key) {
            yield $key => [[$key => -1]];
        }
    }

    /**
     * @param array<string, int> $override
     */
    #[DataProvider('provideNegativeRestartOverrides')]
    public function testRestartRejectsNegativeValues(array $override): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();

        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);

        $processor->process($root->getNode(true), [['restart' => $override]]);
    }

    /**
     * @return iterable<string, array{array<string, int>}>
     */
    public static function provideInvalidChunkSizeOverrides(): iterable
    {
        yield 'zero' => [['response_chunk_size' => 0]];
        yield 'negative' => [['response_chunk_size' => -1]];
    }

    /**
     * @param array<string, int> $override
     */
    #[DataProvider('provideInvalidChunkSizeOverrides')]
    public function testConfiguredTreeRejectsNonPositiveChunkSize(array $override): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();

        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);

        $processor->process($root->getNode(true), [$override]);
    }

    public function testConfiguredTreeAcceptsMinimumChunkSize(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $config = $processor->process($root->getNode(true), [['response_chunk_size' => 1]]);

        self::assertSame(1, $config['response_chunk_size']);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function provideStreamLogFileOverrides(): iterable
    {
        yield 'dev stderr' => [['log_file' => '/dev/stderr']];
        yield 'dev stdout' => [['log_file' => '/dev/stdout']];
        yield 'dev fd 1' => [['log_file' => '/dev/fd/1']];
        yield 'dev fd 2' => [['log_file' => '/dev/fd/2']];
        yield 'php stderr' => [['log_file' => 'php://stderr']];
        yield 'php stdout' => [['log_file' => 'php://stdout']];
        yield 'php filter' => [['log_file' => 'php://filter/write=string.toupper/resource=/tmp/x']];
        yield 'upper-case php' => [['log_file' => 'PHP://stderr']];
        yield 'proc fd' => [['log_file' => '/proc/self/fd/2']];
        yield 'dev tty' => [['log_file' => '/dev/tty']];
    }

    /**
     * @param array<string, string> $override
     */
    #[DataProvider('provideStreamLogFileOverrides')]
    public function testConfiguredTreeRejectsStreamLogFile(array $override): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();

        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);
        $this->expectExceptionMessage('cannot be a stream path');

        $processor->process($root->getNode(true), [$override]);
    }

    public function testConfiguredTreeAcceptsRegularLogFile(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $config = $processor->process($root->getNode(true), [[
            'log_file' => sys_get_temp_dir() . '/workerman.log',
        ]]);

        self::assertSame(sys_get_temp_dir() . '/workerman.log', $config['log_file']);
    }

    public function testConfiguredTreeAcceptsPathContainingPhpScheme(): void
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);

        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $processor = new Processor();
        $config = $processor->process($root->getNode(true), [[
            'log_file' => '/var/log/php://weird.log',
        ]]);

        self::assertSame('/var/log/php://weird.log', $config['log_file']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nullableServerIntegers(): iterable
    {
        yield 'processes' => ['processes'];
        yield 'body_size_cap' => ['body_size_cap'];
        yield 'max_connections' => ['max_connections'];
    }

    #[DataProvider('nullableServerIntegers')]
    public function testExplicitNullOfAServerIntegerIsTheSameAsAMissingKey(string $key): void
    {
        self::assertSame($this->processServer([]), $this->processServer([$key => null]));
    }

    #[DataProvider('nullableServerIntegers')]
    public function testServerIntegerStillRejectsInvalidValues(string $key): void
    {
        foreach ([0, -1, '2'] as $value) {
            try {
                $this->processServer([$key => $value]);
                self::fail(sprintf('%s accepted %s', $key, var_export($value, true)));
            } catch (InvalidConfigurationException $e) {
                self::assertStringContainsString($key, $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?int}>
     */
    public static function validMaxConnections(): iterable
    {
        yield 'not set' => [[], null];
        yield 'explicit null' => [['max_connections' => null], null];
        yield 'positive' => [['max_connections' => 1000], 1000];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('validMaxConnections')]
    public function testMaxConnectionsAcceptsNullAndAPositiveInteger(array $options, ?int $expected): void
    {
        self::assertSame($expected, $this->processServer($options)['max_connections']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidMaxConnections(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'string' => ['10'];
    }

    #[DataProvider('invalidMaxConnections')]
    public function testMaxConnectionsRejectsOtherValues(mixed $value): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('max_connections');

        $this->processServer(['max_connections' => $value]);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function processServer(array $options): array
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);
        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        $config = (new Processor())->process($root->getNode(true), [['servers' => [['name' => 'web', ...$options]]]]);

        return $config['servers'][0];
    }

    private function createDefinitionConfigurator(): DefinitionConfigurator
    {
        $treeBuilder = new TreeBuilder('workerman');
        $fileLocator = new FileLocator();
        $loader = new DefinitionFileLoader($treeBuilder, $fileLocator);

        return new DefinitionConfigurator($treeBuilder, $loader, __FILE__, __FILE__);
    }

    public function testConfiguredTreeKeepsOnlyTheSetSslOptions(): void
    {
        $options = [
            'passphrase' => 'secret',
            'cafile' => '/ca.pem',
            'verify_peer' => true,
            'crypto_method' => 'TLSv1.2',
            'ciphers' => 'HIGH',
            'disable_compression' => true,
        ];

        self::assertSame($options, $this->processServer(['ssl_options' => $options])['ssl_options']);
        self::assertSame(['verify_peer' => false], $this->processServer(['ssl_options' => ['verify_peer' => false]])['ssl_options']);
        self::assertArrayNotHasKey('ssl_options', $this->processServer([]));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidSslOptions(): iterable
    {
        yield 'unknown key' => [['pass_phrase_typo' => 'x'], 'Unrecognized option "pass_phrase_typo"'];
        yield 'local_cert' => [['local_cert' => '/c.pem'], 'Unrecognized option "local_cert"'];
        yield 'local_pk' => [['local_pk' => '/k.pem'], 'Unrecognized option "local_pk"'];
        yield 'not a map' => ['secret-value', 'Expected "array"'];
        yield 'passphrase' => [['passphrase' => 12345], 'The "passphrase" option must be a string.'];
        yield 'cafile' => [['cafile' => true], 'The "cafile" option must be a string.'];
        yield 'ciphers' => [['ciphers' => 1], 'The "ciphers" option must be a string.'];
        yield 'verify_peer' => [['verify_peer' => 'yes'], 'Expected "bool"'];
        yield 'disable_compression' => [['disable_compression' => 1], 'Expected "bool"'];
        yield 'old version' => [['crypto_method' => 'TLSv1.0'], 'must be "TLSv1.2" or "TLSv1.3"'];
        yield 'PHP constant value' => [['crypto_method' => 64], 'must be "TLSv1.2" or "TLSv1.3"'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSslOptions')]
    public function testConfiguredTreeRejectsInvalidSslOptions(mixed $options, string $message): void
    {
        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->processServer(['ssl_options' => $options]);
    }

    public function testNullSslOptionIsNotSet(): void
    {
        self::assertSame([], $this->processServer(['ssl_options' => ['verify_peer' => null, 'disable_compression' => null]])['ssl_options']);
    }

    public function testSocketOptionsReachTheServerConfig(): void
    {
        self::assertSame(
            ['backlog' => 1024, 'ipv6_v6only' => false],
            $this->processServer(['socket' => ['backlog' => 1024, 'ipv6_v6only' => false]])['socket'],
        );
    }

    public function testSocketOptionsAreNotSetByDefault(): void
    {
        self::assertArrayNotHasKey('socket', $this->processServer([]));
        self::assertSame([], $this->processServer(['socket' => null])['socket']);
        self::assertSame([], $this->processServer(['socket' => ['backlog' => null, 'ipv6_v6only' => null]])['socket']);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidSocketOptions(): iterable
    {
        yield 'zero backlog' => [['backlog' => 0], 'too small'];
        yield 'negative backlog' => [['backlog' => -1], 'too small'];
        yield 'backlog above an int of C' => [['backlog' => 2_147_483_648], 'too big'];
        yield 'string backlog' => [['backlog' => '10'], 'Expected "int"'];
        yield 'int ipv6_v6only' => [['ipv6_v6only' => 1], 'Expected "bool"'];
        yield 'other option' => [['bindto' => '0:0'], 'Unrecognized option "bindto"'];
        yield 'not a map' => ['1024', 'Expected "array"'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSocketOptions')]
    public function testConfiguredTreeRejectsInvalidSocketOptions(mixed $options, string $message): void
    {
        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->processServer(['socket' => $options]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int|null}>
     */
    public static function validSendBufferSizes(): iterable
    {
        yield 'not set' => [[], null];
        yield 'explicit null' => [['max_send_buffer_size' => null], null];
        yield 'minimum' => [['max_send_buffer_size' => 1_048_576], 1_048_576];
        yield 'very big' => [['max_send_buffer_size' => PHP_INT_MAX], PHP_INT_MAX];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('validSendBufferSizes')]
    public function testMaxSendBufferSizeAcceptsNullAndAnIntegerFromOneMegabyte(array $config, ?int $expected): void
    {
        self::assertSame($expected, $this->processRoot($config)['max_send_buffer_size'] ?? null);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidSendBufferSizes(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'below the default of Workerman' => [1_048_575];
        yield 'string' => ['4194304'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSendBufferSizes')]
    public function testMaxSendBufferSizeRejectsOtherValues(mixed $value): void
    {
        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);
        $this->expectExceptionMessage('max_send_buffer_size');

        $this->processRoot(['max_send_buffer_size' => $value]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int|null}>
     */
    public static function validLogFileSizes(): iterable
    {
        yield 'not set' => [[], null];
        yield 'explicit null' => [['log_file_max_size' => null], null];
        yield 'never cut' => [['log_file_max_size' => 0], 0];
        yield 'a size' => [['log_file_max_size' => 52_428_800], 52_428_800];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('validLogFileSizes')]
    public function testLogFileMaxSizeAcceptsNullAndAnIntegerFromZero(array $config, ?int $expected): void
    {
        self::assertSame($expected, $this->processRoot($config)['log_file_max_size'] ?? null);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidLogFileSizes(): iterable
    {
        yield 'negative' => [-1];
        yield 'string' => ['1024'];
        yield 'float' => [1.5];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidLogFileSizes')]
    public function testLogFileMaxSizeRejectsOtherValues(mixed $value): void
    {
        $this->expectException(\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException::class);
        $this->expectExceptionMessage('log_file_max_size');

        $this->processRoot(['log_file_max_size' => $value]);
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function processRoot(array $config): array
    {
        $configurator = $this->createDefinitionConfigurator();
        (new ConfigurationTreeBuilder())->configure($configurator);
        $root = $configurator->rootNode();
        self::assertInstanceOf(ArrayNodeDefinition::class, $root);

        return (new Processor())->process($root->getNode(true), [$config]);
    }
}

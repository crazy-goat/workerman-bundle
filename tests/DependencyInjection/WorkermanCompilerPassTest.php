<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\DependencyInjection;

use CrazyGoat\WorkermanBundle\DependencyInjection\WorkermanCompilerPass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelInterface;

final class WorkermanCompilerPassTest extends TestCase
{
    private ContainerBuilder $container;
    private WorkermanCompilerPass $compilerPass;

    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
        $this->compilerPass = new WorkermanCompilerPass();
    }

    public function testImplementsCompilerPassInterface(): void
    {
        $this->assertInstanceOf(\Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface::class, $this->compilerPass);
    }

    public function testRegistersServiceLocatorsWhenTaggedServicesExist(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);

        $this->container->register('test.task', \stdClass::class)
            ->addTag('workerman.task');
        $this->container->register('test.process', \stdClass::class)
            ->addTag('workerman.process');

        $this->compilerPass->process($this->container);

        $this->assertTrue($this->container->has('workerman.task_locator'));
        $this->assertTrue($this->container->has('workerman.process_locator'));
        $this->assertTrue($this->container->has('workerman.reboot_strategy'));
        $this->assertTrue($this->container->has('workerman.response_converter'));
        $this->assertTrue($this->container->has('workerman.http_request_handler'));
        $this->assertTrue($this->container->has('workerman.task_handler'));
        $this->assertTrue($this->container->has('workerman.process_handler'));
    }

    public function testServiceLocatorsContainCorrectReferences(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);

        $this->container->register('task.service', \stdClass::class)
            ->addTag('workerman.task');
        $this->container->register('process.service', \stdClass::class)
            ->addTag('workerman.process');

        $this->compilerPass->process($this->container);

        $taskLocator = $this->container->getDefinition('workerman.task_locator');
        $taskLocatorArgs = $taskLocator->getArguments();
        $this->assertArrayHasKey('task.service', $taskLocatorArgs[0]);

        $processLocator = $this->container->getDefinition('workerman.process_locator');
        $processLocatorArgs = $processLocator->getArguments();
        $this->assertArrayHasKey('process.service', $processLocatorArgs[0]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidTaskOptions(): iterable
    {
        yield 'immediate string' => [['schedule' => 60, 'immediate' => 'true'], 'must be a boolean'];
        yield 'immediate with cron' => [['schedule' => '*/5 * * * *', 'immediate' => true], 'only an interval schedule'];
        yield 'immediate with a date' => [['schedule' => '2030-01-01T00:00:00+00:00', 'immediate' => true], 'only an interval schedule'];
        yield 'unknown lock' => [['schedule' => 60, 'lock' => 'global'], 'must be "shared" or not set'];
        yield 'local lock' => [['schedule' => 60, 'lock' => 'local'], 'must be "shared" or not set'];
        yield 'shared lock without factory' => [['schedule' => 60, 'lock' => 'shared'], '"workerman.scheduler.lock_factory" must be set'];
    }

    /**
     * @param array<string, mixed> $tag
     */
    #[DataProvider('invalidTaskOptions')]
    public function testInvalidTaskOptionStopsTheBuild(array $tag, string $message): void
    {
        $this->registerConfigLoaderWithConfig([]);
        $this->container->register('test.task', \stdClass::class)->addTag('workerman.task', $tag);

        $this->expectExceptionMessage($message);

        $this->compilerPass->process($this->container);
    }

    public function testImmediateWithAnIntervalAndSharedLockWithFactoryBuild(): void
    {
        $this->registerConfigLoaderWithConfig(['scheduler' => ['lock_factory' => 'app.lock_factory']]);
        $this->container->register('app.lock_factory', \stdClass::class);
        $this->container->register('test.task', \stdClass::class)
            ->addTag('workerman.task', ['schedule' => '1 hour', 'immediate' => true, 'lock' => 'shared']);

        $this->compilerPass->process($this->container);

        $this->assertTrue($this->container->getAlias('workerman.scheduler_lock_factory')->isPublic());
    }

    public function testMissingLockFactoryServiceStopsTheBuild(): void
    {
        $this->registerConfigLoaderWithConfig(['scheduler' => ['lock_factory' => 'app.missing']]);

        $this->expectExceptionMessage('"app.missing" from "workerman.scheduler.lock_factory" does not exist');

        $this->compilerPass->process($this->container);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerConfigLoaderWithConfig(array $config): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class)
            ->addMethodCall('setWorkermanConfig', [$config]);
    }

    public function testMiddlewareServicesFromServerConfigBecomePublic(): void
    {
        $this->registerConfigLoaderWithConfig(['servers' => [
            ['name' => 'a', 'middlewares' => ['first_middleware', 'aliased_middleware']],
            ['name' => 'b', 'middlewares' => ['second_middleware']],
            ['name' => 'c'],
        ]]);
        $this->container->register('first_middleware', \stdClass::class)->setPublic(false);
        $this->container->register('second_middleware', \stdClass::class)->setPublic(false);
        $this->container->register('real_middleware', \stdClass::class)->setPublic(false);
        $this->container->setAlias('aliased_middleware', 'real_middleware')->setPublic(false);
        $this->container->register('other_service', \stdClass::class)->setPublic(false);

        $this->compilerPass->process($this->container);

        $this->assertTrue($this->container->getDefinition('first_middleware')->isPublic());
        $this->assertTrue($this->container->getDefinition('second_middleware')->isPublic());
        $this->assertTrue($this->container->getAlias('aliased_middleware')->isPublic());
        $this->assertFalse($this->container->getDefinition('other_service')->isPublic(), 'Only configured middlewares become public');
    }

    public function testUnknownMiddlewareServiceFailsAtContainerBuild(): void
    {
        $this->registerConfigLoaderWithConfig(['servers' => [['name' => 'a', 'middlewares' => ['missing_middleware']]]]);

        $this->expectException(\Symfony\Component\DependencyInjection\Exception\InvalidArgumentException::class);
        $this->expectExceptionMessage('"missing_middleware"');

        $this->compilerPass->process($this->container);
    }

    public function testWarmRegistersTheWarmerOnlyWhenSet(): void
    {
        $this->registerConfigLoaderWithConfig(['warm' => []]);

        $this->compilerPass->process($this->container);

        $this->assertFalse($this->container->has('workerman.service_warmer'));
    }

    public function testUnknownWarmServiceFailsAtContainerBuild(): void
    {
        $this->registerConfigLoaderWithConfig(['warm' => ['missing_service']]);

        $this->expectException(\Symfony\Component\DependencyInjection\Exception\InvalidArgumentException::class);
        $this->expectExceptionMessage('The service "missing_service" from "workerman.warm" does not exist.');

        $this->compilerPass->process($this->container);
    }

    /**
     * @return list<string>
     */
    private function recordedEnvVarNames(): array
    {
        foreach ($this->container->getDefinition('workerman.config_loader')->getMethodCalls() as [$method, $arguments]) {
            if ($method === 'setWorkermanEnvVarNames') {
                return $arguments[0];
            }
        }

        $this->fail('setWorkermanEnvVarNames call not found');
    }

    public function testEnvVarsUsedInWorkermanConfigAreRecordedForStartTimeRewarm(): void
    {
        $this->registerConfigLoaderWithConfig(['servers' => [[
            'name' => 'a',
            'listen' => '%env(PORT)%',
            'processes' => '%env(int:WORKERS)%',
        ]]]);

        $this->compilerPass->process($this->container);

        $this->assertSame(['PORT', 'int:WORKERS'], $this->recordedEnvVarNames());
    }

    public function testNoEnvVarNamesRecordedWhenConfigHasNoEnvPlaceholders(): void
    {
        $this->registerConfigLoaderWithConfig(['servers' => [[
            'name' => 'a',
            'listen' => 'http://127.0.0.1:8080',
            'processes' => 4,
        ]]]);

        $this->compilerPass->process($this->container);

        $this->assertSame([], $this->recordedEnvVarNames());
    }

    public function testEnvVarsInTaskAndProcessTagAttributesAreRecorded(): void
    {
        $this->registerConfigLoaderWithConfig(['servers' => [[
            'name' => 'a',
            'listen' => 'http://127.0.0.1:8080',
        ]]]);
        $this->container->register('task.env', \stdClass::class)
            ->addTag('workerman.task', ['schedule' => '%env(TASK_SCHEDULE)%']);
        $this->container->register('process.env', \stdClass::class)
            ->addTag('workerman.process', ['count' => '%env(int:PROCESS_COUNT)%']);

        $this->compilerPass->process($this->container);

        $this->assertSame(['int:PROCESS_COUNT', 'TASK_SCHEDULE'], $this->recordedEnvVarNames());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidJitterProvider(): iterable
    {
        yield 'text' => ['abc'];
        yield 'decimal string' => ['1.5'];
        yield 'negative string' => ['-3'];
        yield 'negative int' => [-3];
        yield 'too big int' => [31_536_001];
        yield 'too big string' => ['31536001'];
        yield 'overflowing string' => ['999999999999999999999'];
        yield 'float' => [1.5];
        yield 'bool' => [true];
    }

    public function testNumericStringJitterIsCastToIntAtContainerBuild(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);
        $this->container->register('task.a', \stdClass::class)
            ->addTag('workerman.task', ['schedule' => '1 second', 'jitter' => '30']);
        $this->container->register('task.b', \stdClass::class)
            ->addTag('workerman.task', ['schedule' => '1 second', 'jitter' => 5]);
        $this->container->register('task.c', \stdClass::class)
            ->addTag('workerman.task', ['schedule' => '1 second']);

        $this->compilerPass->process($this->container);

        $config = [];
        foreach ($this->container->getDefinition('workerman.config_loader')->getMethodCalls() as [$method, $arguments]) {
            if ($method === 'setSchedulerConfig') {
                $config = $arguments[0];
            }
        }
        $this->assertSame(30, $config['task.a']['jitter']);
        $this->assertSame(5, $config['task.b']['jitter']);
        $this->assertArrayNotHasKey('jitter', $config['task.c']);
    }

    #[DataProvider('invalidJitterProvider')]
    public function testInvalidJitterFailsAtContainerBuild(mixed $jitter): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);
        $this->container->register('task.bad', \stdClass::class)
            ->addTag('workerman.task', ['schedule' => '1 second', 'jitter' => $jitter]);

        $this->expectException(\Symfony\Component\DependencyInjection\Exception\InvalidArgumentException::class);
        $this->expectExceptionMessage('"jitter" of the task "task.bad"');

        $this->compilerPass->process($this->container);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidScheduleProvider(): iterable
    {
        yield 'zero int' => [0];
        yield 'negative int' => [-5];
        yield 'zero string' => ['0'];
        yield 'negative string' => ['-5'];
        yield 'too big int' => [31_536_001];
        yield 'too big string' => ['31536001'];
        yield 'php int max' => [PHP_INT_MAX];
        yield 'overflowing string' => ['999999999999999999999999'];
        yield 'float' => [60.0];
        yield 'bool' => [true];
        yield 'plus string' => ['+5'];
        yield 'leading space' => [' 60'];
        yield 'trailing space' => ['60 '];
        yield 'decimal string' => ['60.0'];
    }

    #[DataProvider('invalidScheduleProvider')]
    public function testInvalidIntegerScheduleFailsAtContainerBuild(mixed $schedule): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);
        $this->container->register('task.bad', \stdClass::class)
            ->addTag('workerman.task', ['schedule' => $schedule]);

        $this->expectException(\Symfony\Component\DependencyInjection\Exception\InvalidArgumentException::class);
        $this->expectExceptionMessage('"schedule" of the task "task.bad"');

        $this->compilerPass->process($this->container);
    }

    public function testIntegerScheduleIsCastAndBoundsAreAccepted(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);
        $this->container->register('task.min', \stdClass::class)
            ->addTag('workerman.task', ['schedule' => '1']);
        $this->container->register('task.minInt', \stdClass::class)
            ->addTag('workerman.task', ['schedule' => 1]);
        $this->container->register('task.max', \stdClass::class)
            ->addTag('workerman.task', ['schedule' => 31_536_000]);
        $this->container->register('task.maxString', \stdClass::class)
            ->addTag('workerman.task', ['schedule' => '31536000']);
        $this->container->register('task.iso', \stdClass::class)
            ->addTag('workerman.task', ['schedule' => 'PT1M']);

        $this->compilerPass->process($this->container);

        $config = [];
        foreach ($this->container->getDefinition('workerman.config_loader')->getMethodCalls() as [$method, $arguments]) {
            if ($method === 'setSchedulerConfig') {
                $config = $arguments[0];
            }
        }

        self::assertSame(1, $config['task.min']['schedule']);
        self::assertSame(1, $config['task.minInt']['schedule']);
        self::assertSame(31_536_000, $config['task.max']['schedule']);
        self::assertSame(31_536_000, $config['task.maxString']['schedule']);
        self::assertSame('PT1M', $config['task.iso']['schedule']);
    }

    public function testHandlesNoTaggedServices(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);

        $this->compilerPass->process($this->container);

        $this->assertTrue($this->container->has('workerman.task_locator'));
        $this->assertTrue($this->container->has('workerman.process_locator'));
        $this->assertTrue($this->container->has('workerman.reboot_strategy'));
        $this->assertTrue($this->container->has('workerman.response_converter'));
    }

    public function testResponseConverterStrategiesAreSortedByPriority(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);

        $this->container->register('strategy.low', \stdClass::class)
            ->addTag('workerman.response_converter.strategy', ['priority' => 0]);
        $this->container->register('strategy.high', \stdClass::class)
            ->addTag('workerman.response_converter.strategy', ['priority' => 100]);
        $this->container->register('strategy.medium', \stdClass::class)
            ->addTag('workerman.response_converter.strategy', ['priority' => 50]);

        $this->compilerPass->process($this->container);

        $responseConverter = $this->container->getDefinition('workerman.response_converter');
        $args = $responseConverter->getArguments();
        $references = $args[0];

        $this->assertCount(3, $references);
        $this->assertArrayHasKey('strategy.high', $references);
        $this->assertArrayHasKey('strategy.medium', $references);
        $this->assertArrayHasKey('strategy.low', $references);
        $this->assertInstanceOf(Reference::class, $references['strategy.high']);
        $this->assertInstanceOf(Reference::class, $references['strategy.medium']);
        $this->assertInstanceOf(Reference::class, $references['strategy.low']);
        $this->assertSame('strategy.high', (string) $references['strategy.high']);
        $this->assertSame('strategy.medium', (string) $references['strategy.medium']);
        $this->assertSame('strategy.low', (string) $references['strategy.low']);
    }

    public function testHttpRequestHandlerIsPublic(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);

        $this->compilerPass->process($this->container);

        $httpRequestHandler = $this->container->getDefinition('workerman.http_request_handler');
        $this->assertTrue($httpRequestHandler->isPublic());
    }

    public function testRegistersSymfonyControllerService(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);

        $this->compilerPass->process($this->container);

        $this->assertTrue($this->container->has('workerman.symfony_controller'));
    }

    public function testSymfonyControllerReceivesCorrectDependencies(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);

        $this->compilerPass->process($this->container);

        $definition = $this->container->getDefinition('workerman.symfony_controller');
        $args = $definition->getArguments();

        $this->assertCount(5, $args);
        $this->assertInstanceOf(Reference::class, $args[0]);
        $this->assertSame(KernelInterface::class, (string) $args[0]);
        $this->assertInstanceOf(Reference::class, $args[1]);
        $this->assertSame('workerman.response_converter', (string) $args[1]);
        $this->assertNull($args[2]);
        $this->assertSame('%workerman.trusted_hosts%', $args[3]);
        $this->assertInstanceOf(Reference::class, $args[4]);
        $this->assertSame('workerman.x_sendfile', (string) $args[4]);
    }

    public function testTaskAndProcessHandlersArePublic(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);

        $this->container->register('task.service', \stdClass::class)
            ->addTag('workerman.task');
        $this->container->register('process.service', \stdClass::class)
            ->addTag('workerman.process');

        $this->compilerPass->process($this->container);

        $taskHandler = $this->container->getDefinition('workerman.task_handler');
        $processHandler = $this->container->getDefinition('workerman.process_handler');

        $this->assertTrue($taskHandler->isPublic());
        $this->assertTrue($processHandler->isPublic());
    }

    public function testReferenceMapReturnsCorrectStructure(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);

        $this->container->register('service.a', \stdClass::class)
            ->addTag('workerman.task');
        $this->container->register('service.b', \stdClass::class)
            ->addTag('workerman.task');

        $this->compilerPass->process($this->container);

        $taskLocator = $this->container->getDefinition('workerman.task_locator');
        $args = $taskLocator->getArguments();
        $references = $args[0];

        $this->assertInstanceOf(Reference::class, $references['service.a']);
        $this->assertInstanceOf(Reference::class, $references['service.b']);
        $this->assertSame('service.a', (string) $references['service.a']);
        $this->assertSame('service.b', (string) $references['service.b']);
    }

    public function testReferenceMapUsesOnlyServiceIdsNotTagAttributes(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);

        $this->container->register('service.one', \stdClass::class)
            ->addTag('workerman.task', ['priority' => 10, 'env' => 'prod']);
        $this->container->register('service.two', \stdClass::class)
            ->addTag('workerman.task', ['priority' => 20, 'env' => 'dev']);

        $this->compilerPass->process($this->container);

        $taskLocator = $this->container->getDefinition('workerman.task_locator');
        $args = $taskLocator->getArguments();
        $references = $args[0];

        $this->assertCount(2, $references);
        $this->assertArrayHasKey('service.one', $references);
        $this->assertArrayHasKey('service.two', $references);
        $this->assertSame('service.one', (string) $references['service.one']);
        $this->assertSame('service.two', (string) $references['service.two']);
    }

    public function testRebootStrategyReferenceMapUsesOnlyServiceIds(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);

        $this->container->register('strategy.a', \stdClass::class)
            ->addTag('workerman.reboot_strategy');
        $this->container->register('strategy.b', \stdClass::class)
            ->addTag('workerman.reboot_strategy');

        $this->compilerPass->process($this->container);

        $rebootStrategy = $this->container->getDefinition('workerman.reboot_strategy');
        $args = $rebootStrategy->getArguments();
        $references = $args[0];

        $this->assertCount(2, $references);
        $this->assertArrayHasKey('strategy.a', $references);
        $this->assertArrayHasKey('strategy.b', $references);
    }

    public function testTasksAndProcessesAreSortedDeterministically(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);

        $this->container->register('z.last', \stdClass::class)->addTag('workerman.task');
        $this->container->register('a.first', \stdClass::class)->addTag('workerman.task');
        $this->container->register('m.middle', \stdClass::class)->addTag('workerman.task');

        $this->container->register('p.process.z', \stdClass::class)->addTag('workerman.process');
        $this->container->register('p.process.a', \stdClass::class)->addTag('workerman.process');

        $this->compilerPass->process($this->container);

        $taskLocator = $this->container->getDefinition('workerman.task_locator');
        $taskReferences = array_keys($taskLocator->getArguments()[0]);
        $this->assertSame(['a.first', 'm.middle', 'z.last'], $taskReferences, 'Tasks must be sorted by service ID');

        $processLocator = $this->container->getDefinition('workerman.process_locator');
        $processReferences = array_keys($processLocator->getArguments()[0]);
        $this->assertSame(['p.process.a', 'p.process.z'], $processReferences, 'Processes must be sorted by service ID');
    }

    public function testRebootStrategiesAreSortedDeterministically(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);

        $this->container->register('strategy.z', \stdClass::class)->addTag('workerman.reboot_strategy');
        $this->container->register('strategy.a', \stdClass::class)->addTag('workerman.reboot_strategy');

        $this->compilerPass->process($this->container);

        $rebootStrategy = $this->container->getDefinition('workerman.reboot_strategy');
        $references = array_keys($rebootStrategy->getArguments()[0]);
        $this->assertSame(['strategy.a', 'strategy.z'], $references, 'Reboot strategies must be sorted by service ID');
    }

    public function testResponseConverterStrategiesRetainPriorityOrder(): void
    {
        $this->container->register('workerman.config_loader', \stdClass::class);

        $this->container->register('strategy.low', \stdClass::class)
            ->addTag('workerman.response_converter.strategy', ['priority' => 0]);
        $this->container->register('strategy.high', \stdClass::class)
            ->addTag('workerman.response_converter.strategy', ['priority' => 100]);
        $this->container->register('strategy.medium', \stdClass::class)
            ->addTag('workerman.response_converter.strategy', ['priority' => 50]);
        $this->container->register('strategy.low.another', \stdClass::class)
            ->addTag('workerman.response_converter.strategy', ['priority' => 0]);

        $this->compilerPass->process($this->container);

        $responseConverter = $this->container->getDefinition('workerman.response_converter');
        $references = array_keys($responseConverter->getArguments()[0]);

        $expected = ['strategy.high', 'strategy.medium', 'strategy.low', 'strategy.low.another'];
        $this->assertSame($expected, $references, 'Response converter strategies must be sorted by priority descending');
    }
}

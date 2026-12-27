<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Command\WorkermanCommand;
use CrazyGoat\WorkermanBundle\ConfigLoader;
use CrazyGoat\WorkermanBundle\Exception\InvalidRunOverrideException;
use CrazyGoat\WorkermanBundle\Exception\UnsupportedListenSchemeException;
use CrazyGoat\WorkermanBundle\Http\HttpRequestHandler;
use CrazyGoat\WorkermanBundle\ProcessInspector;
use CrazyGoat\WorkermanBundle\Reboot\Strategy\RebootStrategyInterface;
use CrazyGoat\WorkermanBundle\Reboot\Strategy\StackRebootStrategy;
use CrazyGoat\WorkermanBundle\RunOverrides;
use CrazyGoat\WorkermanBundle\ServerManager;
use CrazyGoat\WorkermanBundle\StatusFileReader;
use CrazyGoat\WorkermanBundle\WorkermanBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1010
 */
final class RunOverridesTest extends TestCase
{
    private const CONFIG = [
        'pid_file' => '/nonexistent/workerman.pid',
        'servers' => [
            ['name' => 'web', 'listen' => 'http://127.0.0.1:8000', 'processes' => 1],
            ['name' => 'admin', 'listen' => 'http://127.0.0.1:8001', 'processes' => 1],
        ],
        'reload_strategy' => ['max_requests' => ['active' => false, 'requests' => 1000, 'dispersion' => 7]],
    ];

    public function testChangesOnlyTheNamedServer(): void
    {
        $config = (new RunOverrides('http://0.0.0.0:9000', '4', server: 'admin'))->applyTo(self::CONFIG);

        self::assertSame([
            self::CONFIG['servers'][0],
            ['name' => 'admin', 'listen' => 'http://0.0.0.0:9000', 'processes' => 4],
        ], $config['servers']);
        self::assertSame(self::CONFIG['reload_strategy'], $config['reload_strategy']);
    }

    public function testOneServerNeedsNoName(): void
    {
        $config = (new RunOverrides(processes: '3'))->applyTo(['servers' => [self::CONFIG['servers'][0]]]);

        self::assertSame([['name' => 'web', 'listen' => 'http://127.0.0.1:8000', 'processes' => 3]], $config['servers']);
    }

    public function testMaxRequestsKeepsTheOtherKeys(): void
    {
        $config = (new RunOverrides(maxRequests: '500'))->applyTo(self::CONFIG);

        self::assertSame(['active' => true, 'requests' => 500, 'dispersion' => 7], $config['reload_strategy']['max_requests']);
        self::assertSame(self::CONFIG['servers'], $config['servers']);
    }

    /**
     * @return iterable<string, array{RunOverrides, list<array<string, mixed>>, string}>
     */
    public static function invalidSelections(): iterable
    {
        $two = self::CONFIG['servers'];

        yield 'two servers, no name' => [new RunOverrides(processes: '2'), $two, '2 servers are configured ("web", "admin"). Add "--server=<name>"'];
        yield 'unknown name' => [new RunOverrides(processes: '2', server: 'api'), $two, 'There is no server "api". Configured servers: "web", "admin".'];
        yield 'name without a value to change' => [new RunOverrides(server: 'web'), $two, '"--server" option needs'];
        yield 'name with max requests only' => [new RunOverrides(maxRequests: '5', server: 'web'), $two, '"--server" option needs'];
        yield 'duplicate name' => [new RunOverrides(processes: '2', server: 'web'), [$two[0], $two[0]], 'More than one server has the name "web"'];
        yield 'no servers' => [new RunOverrides('http://0.0.0.0:9000'), [], 'no server is configured'];
    }

    /**
     * @param list<array<string, mixed>> $servers
     */
    #[DataProvider('invalidSelections')]
    public function testInvalidServerSelection(RunOverrides $overrides, array $servers, string $message): void
    {
        $this->expectException(InvalidRunOverrideException::class);
        $this->expectExceptionMessage($message);

        $overrides->applyTo(['servers' => $servers]);
    }

    /**
     * @return iterable<string, array{string, string, int|string}>
     */
    public static function invalidNumbers(): iterable
    {
        yield 'zero processes' => ['processes', '0', 0];
        yield 'negative processes' => ['processes', '-1', -1];
        yield 'text processes' => ['processes', 'four', 'four'];
        yield 'fraction processes' => ['processes', '1.5', '1.5'];
        yield 'zero max requests' => ['requests', '0', 0];
        yield 'empty max requests' => ['requests', '', ''];
        yield 'plus sign' => ['processes', '+2', '+2'];
        yield 'leading space' => ['processes', ' 2', ' 2'];
        yield 'leading zero' => ['requests', '02', '02'];
    }

    #[DataProvider('invalidNumbers')]
    public function testBadNumberFailsAsInYaml(string $key, string $option, int|string $yamlValue): void
    {
        $yaml = $key === 'processes'
            ? ['servers' => [['name' => 'web', 'processes' => $yamlValue]]]
            : ['reload_strategy' => ['max_requests' => ['active' => true, 'requests' => $yamlValue]]];
        $overrides = $key === 'processes' ? new RunOverrides(processes: $option, server: 'web') : new RunOverrides(maxRequests: $option);

        $expected = $this->errorOf(static fn(): array => (new Processor())->processConfiguration(new Configuration(new WorkermanBundle(), null, 'workerman'), [$yaml]));

        self::assertStringContainsString($key, $expected);
        self::assertSame($expected, $this->errorOf(static fn(): array => $overrides->applyTo(self::CONFIG)));
    }

    public function testUnsupportedSchemeFailsAsInYaml(): void
    {
        $this->expectException(UnsupportedListenSchemeException::class);
        $this->expectExceptionMessage('Unsupported listen scheme in "tcp://127.0.0.1:9000"');

        (new RunOverrides('tcp://127.0.0.1:9000', server: 'web'))->applyTo(self::CONFIG);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidAddresses(): iterable
    {
        foreach (['http://127.0.0.1', 'http://127.0.0.1:0', 'http://127.0.0.1:65536', 'http://127.0.0.1:abc', 'https://:443', 'http://127.0.0.1:80/', 'http://a b:80', 'http://::1:9000', 'https://fe80::1:443'] as $listen) {
            yield $listen => [$listen];
        }
    }

    #[DataProvider('invalidAddresses')]
    public function testListenNeedsAHostAndAPort(string $listen): void
    {
        $this->expectException(InvalidRunOverrideException::class);
        $this->expectExceptionMessage('Invalid listen address "' . $listen . '"');

        (new RunOverrides($listen, server: 'web'))->applyTo(self::CONFIG);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validAddresses(): iterable
    {
        foreach (['http://0.0.0.0:1', 'http://localhost:65535', 'http://my_host.example-1.com:80', 'http://[::1]:9000', 'http+unix:///run/app.sock'] as $listen) {
            yield $listen => [$listen];
        }
    }

    #[DataProvider('validAddresses')]
    public function testAcceptsAListenAddress(string $listen): void
    {
        $config = (new RunOverrides($listen, server: 'web'))->applyTo(self::CONFIG);

        self::assertSame($listen, $config['servers'][0]['listen']);
    }

    public function testHttpsNeedsACertificate(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires "local_cert"');

        (new RunOverrides('https://127.0.0.1:443', server: 'web'))->applyTo(self::CONFIG);
    }

    public function testMaxRequestsIsRefusedForAnotherRequestHandler(): void
    {
        $container = new Container();
        $container->set('workerman.http_request_handler', new \stdClass());
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        $configLoader = new ConfigLoader('/nonexistent', '/nonexistent', false);
        $configLoader->setWorkermanConfig(self::CONFIG);
        $serverManager = new ServerManager($kernel, $configLoader, new ProcessInspector(), new StatusFileReader($configLoader));

        $this->expectException(InvalidRunOverrideException::class);
        $this->expectExceptionMessage('"--max-requests" has no effect');

        $serverManager->assertValidOverrides(new RunOverrides(maxRequests: '5'));
    }

    public function testTheRequestHandlerCheckDoesNotChangeTheKernelOfTheWorkers(): void
    {
        $kernel = new class ('test', false) extends Kernel {
            public function registerBundles(): iterable
            {
                return [];
            }

            public function registerContainerConfiguration(LoaderInterface $loader): void
            {
            }

            public function boot(): void
            {
                $this->booted = true;
                $this->container = new Container();
                $this->container->set(
                    'workerman.http_request_handler',
                    (new \ReflectionClass(HttpRequestHandler::class))->newInstanceWithoutConstructor(),
                );
            }

            public function isBooted(): bool
            {
                return $this->booted;
            }
        };
        $configLoader = new ConfigLoader('/nonexistent', '/nonexistent', false);
        $configLoader->setWorkermanConfig(self::CONFIG);
        $serverManager = new ServerManager($kernel, $configLoader, new ProcessInspector(), new StatusFileReader($configLoader));

        $serverManager->assertValidOverrides(new RunOverrides(maxRequests: '5'));

        self::assertFalse($kernel->isBooted());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function rejectedCommands(): iterable
    {
        yield 'two servers without a name' => [['action' => 'start', '--processes' => '2'], 'Add "--server=<name>"'];
        yield 'bad number' => [['action' => 'start', '--processes' => '0', '--server' => 'web'], 'too small'];
        yield 'bad scheme' => [['action' => 'restart', '--listen' => 'ws://127.0.0.1:1', '--server' => 'web'], 'WebSocket listeners'];
        yield 'name with max requests' => [['action' => 'start', '--max-requests' => '5', '--server' => 'web'], 'applies to all HTTP servers'];
        yield 'restart with an unknown name' => [['action' => 'restart', '--processes' => '2', '--server' => 'api'], 'There is no server "api"'];
        foreach (['stop', 'reload', 'status', 'connections'] as $action) {
            yield $action => [['action' => $action, '--max-requests' => '5'], 'work only with start and restart'];
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('rejectedCommands')]
    public function testCommandFailsWithAClearMessage(array $input, string $message): void
    {
        $configLoader = new ConfigLoader('/nonexistent', '/nonexistent', false);
        $configLoader->setWorkermanConfig(self::CONFIG);
        $tester = new CommandTester(new WorkermanCommand(new ServerManager(
            $this->createStub(KernelInterface::class),
            $configLoader,
            new ProcessInspector(),
            new StatusFileReader($configLoader),
        )));

        $tester->execute($input);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString($message, (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertStringNotContainsString('stopping', $tester->getDisplay());
    }

    public function testStackReplacesTheStrategyWithTheSameId(): void
    {
        $never = $this->createStub(RebootStrategyInterface::class);
        $always = $this->createStub(RebootStrategyInterface::class);
        $always->method('shouldReboot')->willReturn(true);
        $stack = new StackRebootStrategy(['max_requests' => $always]);

        self::assertFalse($stack->with('max_requests', $never)->shouldReboot());
        self::assertTrue($stack->with('other', $never)->shouldReboot());
    }

    private function errorOf(\Closure $call): string
    {
        try {
            $call();
        } catch (InvalidConfigurationException $e) {
            return $e->getMessage();
        }

        self::fail('The value was accepted');
    }
}

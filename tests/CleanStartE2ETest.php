<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Test\App\TestPorts;
use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1263
 */
#[Group('e2e')]
final class CleanStartE2ETest extends TestCase
{
    use CleansUpOnSignal;

    private string $dir = '';

    private int $changes = 0;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/wmb1263-' . \bin2hex(\random_bytes(4));
        foreach (['src', 'config', 'var'] as $sub) {
            \mkdir($this->dir . '/' . $sub, 0700, true);
        }
        \file_put_contents($this->dir . '/.env', "APP_ENV=dev\nWMB_VALUE=one\nWMB_REAL=file\n");
        $this->writeController('one');
        $this->writeServices('one');
        $this->cleanUpOnSignal();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->restoreSignalHandlers();
    }

    public function testReloadLoadsNewCodeConfigurationAndEnvValues(): void
    {
        [, $output] = $this->console(['list']);
        $this->makeOlder($this->dir . '/var/cache');
        \touch($this->dir . '/src/Controller.php');

        [$exit, $output] = $this->console(['workerman:server', 'start', '-d'], ['-d', 'memory_limit=321M']);
        self::assertSame(0, $exit, $output);
        $first = $this->assertResponse(['code' => 'one'], $output);
        self::assertSame(['one', 'one'], [$first['config'], $first['env']]);
        self::assertSame('321M', $first['memory_limit'], 'The "-d" option of PHP must survive');
        self::assertFalse($first['real_env'], 'A value of a .env file must not become a real variable');
        self::assertSame(\realpath($this->dir), $first['cwd']);
        self::assertFalse($first['state']);
        self::assertStringEndsWith('clean_start_console.php', (string) $first['start_file']);
        self::assertStringNotContainsString('[WARN] The master keeps', $this->log());
        $this->waitForLog('[FileMonitor] started', 1);
        $this->waitForLog('"dotenv-process" started', 1);

        $this->writeController('two');
        $this->assertResponse(['code' => 'two'], $output);
        $this->waitForLog('"dotenv-process" started', 2);

        $this->writeServices('two');
        $this->assertResponse(['config' => 'two'], $output);
        $this->waitForLog('"dotenv-process" started', 3);

        $this->change('.env.local', "WMB_VALUE=two\n");
        $this->assertResponse(['env' => 'two'], $output);
        $this->assertProcessValue('two');
        $this->waitForLog('"dotenv-process" started', 4);

        [$exit, $status] = $this->console(['workerman:server', 'status']);
        self::assertSame(0, $exit, $status);
        self::assertStringContainsString('DAEMON mode', $status);

        [$exit, $output] = $this->console(['workerman:server', 'restart', '-d']);
        self::assertSame(0, $exit, $output);
        $this->assertResponse(['code' => 'two', 'memory_limit' => \ini_get('memory_limit')], $output);
        $this->waitForLog('[FileMonitor] started', 2);
        $this->waitForLog('"dotenv-process" started', 4 + 1);

        $this->writeController('three');
        $this->assertResponse(['code' => 'three'], $output);

        [$exit, $output] = $this->console(['workerman:server', 'stop']);
        self::assertSame(0, $exit, $output);
        self::assertFileDoesNotExist($this->dir . '/var/workerman.pid');
    }

    public function testARealVariableStaysAndADotenvValueIsReadAgainWithUsePutenv(): void
    {
        $variables = ['WMB_CLEAN_PUTENV' => '1', 'WMB_REAL' => 'real', 'SHELL_VERBOSITY' => '1'];
        [$exit, $output] = $this->console(['workerman:server', 'start', '-d'], [], $variables);

        self::assertSame(0, $exit, $output);
        $this->assertResponse(['env' => 'one', 'real' => 'real', 'verbosity' => '1'], $output);
        $this->waitForLog('[FileMonitor] started', 1);

        $this->change('.env.local', "WMB_VALUE=two\nWMB_REAL=local\n");
        $this->assertResponse(['env' => 'two', 'real' => 'real', 'real_env' => 'two'], $output);
    }

    public function testTheEnvOptionOfTheCommandAppliesInTheCleanProcess(): void
    {
        \file_put_contents($this->dir . '/.env.test', "WMB_VALUE=from-test\n");

        [$exit, $output] = $this->console(['workerman:server', 'start', '-d', '--env=test'], [], ['WMB_REAL' => 'real']);

        self::assertSame(0, $exit, $output);
        $this->assertResponse(['app_env' => 'test', 'env' => 'from-test', 'real' => 'real', 'real_env' => false, 'verbosity' => '0'], $output);
        self::assertStringNotContainsString('[WARN] The master keeps', $this->log());
    }

    public function testADisabledPcntlExecStartsAsBeforeAndWritesAWarning(): void
    {
        [$exit, $output] = $this->console(['workerman:server', 'start', '-d'], ['-d', 'disable_functions=pcntl_exec']);

        self::assertSame(0, $exit, $output);
        $this->assertResponse(['code' => 'one'], $output);
        self::assertStringContainsString('old code, configuration and env values: pcntl_exec() is disabled.', $this->log());
    }

    public function testTheSecondRunOfTheScriptTakesItsExclusiveLockAgain(): void
    {
        $file = $this->dir . '/var/console.lock';
        [$exit, $output] = $this->console(['workerman:server', 'start', '-d'], [], ['WMB_CLEAN_LOCK' => $file]);

        self::assertSame(0, $exit, $output);
        $this->assertResponse(['code' => 'one'], $output);
        $lock = \fopen($file, 'c');
        self::assertIsResource($lock);
        self::assertFalse(\flock($lock, \LOCK_EX | \LOCK_NB), 'The server holds the lock while it runs');
        \fclose($lock);
    }

    public function testAForegroundStartKeepsTheProcessAndItsOptions(): void
    {
        $socket = $this->dir . '/var/other.sock';
        $process = $this->open(['workerman:server', 'start', '--listen=http+unix://' . $socket]);
        $pid = \proc_get_status($process)['pid'];

        self::assertTrue(Wait::until(fn(): bool => ($this->request($socket)['code'] ?? null) === 'one', 20), $this->commandOutput() . $this->log());
        self::assertSame((string) $pid, @\file_get_contents($this->dir . '/var/workerman.pid'));

        [$exit, $output] = $this->console(['workerman:server', 'stop']);
        self::assertSame(0, $exit, $output);
        self::assertTrue(Wait::until(static fn(): bool => !\proc_get_status($process)['running'], 15));
        \proc_close($process);
    }

    public function testAFailureInTheCleanProcessGivesAnErrorAndAnExitCode(): void
    {
        [$exit, $output] = $this->console(['workerman:server', 'start', '-d'], [], ['WMB_CLEAN_ROOT' => $this->dir . '/missing']);

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('ofthestaticfilesmiddlewaredoesnotexist', (string) \preg_replace('/\\s+/', '', $output));
        self::assertFileDoesNotExist($this->dir . '/var/workerman.pid');
    }

    public function testAPortInUseIsReportedByTheCleanProcess(): void
    {
        $server = \stream_socket_server(TestPorts::freeAddress());
        self::assertIsResource($server);
        $listen = 'http://' . \stream_socket_get_name($server, false);

        [$exit, $output] = $this->console(['workerman:server', 'start', '-d', '--listen=' . $listen]);
        \fclose($server);

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('Workerman did not start', $output);
    }

    public function testAStartFromAnotherCommandKeepsTheConsoleProcess(): void
    {
        [$exit, $output] = $this->console(['wmb:outer']);

        self::assertSame(0, $exit, $output);
        $this->assertResponse(['code' => 'one'], $output);
        self::assertStringContainsString('workerman:server is not the command of this process', $this->log());
    }

    public function testAnAbbreviatedCommandNameAlsoStartsAcleanProcess(): void
    {
        [$exit, $output] = $this->console(['--env', 'dev', 'work:serv', 'start', '-d']);

        self::assertSame(0, $exit, $output);
        $this->assertResponse(['code' => 'one'], $output);
        self::assertStringNotContainsString('[WARN] The master keeps', $this->log());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function secondRunProvider(): iterable
    {
        yield 'an exception' => ['throw'];
        yield 'exit code 0' => ['exit'];
    }

    #[DataProvider('secondRunProvider')]
    public function testAFailureOfTheSecondRunAfterARestartStoppedTheServerIsReported(string $failure): void
    {
        [$exit, $output] = $this->console(['workerman:server', 'start', '-d']);
        self::assertSame(0, $exit, $output);
        $this->assertResponse(['code' => 'one'], $output);

        [$exit, $output] = $this->console(['workerman:server', 'restart', '-d'], [], ['WMB_CLEAN_SECOND_RUN' => $failure]);

        self::assertSame(1, $exit, $output);
        $errors = (string) \file_get_contents($this->dir . '/var/command.err');
        self::assertStringContainsString('Workerman did not start', $errors, $output);
        if ($failure === 'throw') {
            self::assertStringContainsString('The console script fails in its second run.', $errors);
        }
    }

    /**
     * @see https://github.com/crazy-goat/workerman-bundle/issues/1362
     */
    public function testReloadWithoutDebugLoadsNewCodeAndANewContainer(): void
    {
        $prod = ['--env=prod', '--no-debug'];
        [$exit, $output] = $this->console(['workerman:server', 'start', '-d', ...$prod]);
        self::assertSame(0, $exit, $output);
        $this->assertResponse(['code' => 'one', 'config' => 'one'], $output);
        self::assertStringNotContainsString('[WARN] The master keeps', $this->log());

        $this->writeController('two');
        $this->writeServices('two');
        \exec('rm -rf ' . \escapeshellarg($this->dir . '/var/cache/prod'));
        [$exit, $output] = $this->console(['cache:warmup', ...$prod]);
        self::assertSame(0, $exit, $output);
        [$exit, $output] = $this->console(['workerman:server', 'reload', ...$prod]);
        self::assertSame(0, $exit, $output);

        $this->assertResponse(['code' => 'two', 'config' => 'two'], $output);
    }

    public function testAConsoleWithoutTheRuntimeStartsAsBeforeAndWritesAWarning(): void
    {
        [$exit, $output] = $this->console(['workerman:server', 'start', '-d'], [], ['WMB_VALUE' => 'one'], 'clean_start_plain_console.php');

        self::assertSame(0, $exit, $output);
        $this->assertResponse(['code' => 'one'], $output);
        self::assertStringContainsString(
            '[WARN] The master keeps the code of the console command, so a reload can keep old code, configuration and env values: the console script does not use "vendor/autoload_runtime.php" of symfony/runtime.',
            $this->log(),
        );
    }

    public function testAConsoleWithoutTheRuntimeKeepsOldCodeWithoutDebugAndSaysSo(): void
    {
        $prod = ['WMB_CLEAN_ENV' => 'prod', 'WMB_VALUE' => 'one'];
        $script = 'clean_start_plain_console.php';
        [$exit, $output] = $this->console(['workerman:server', 'start', '-d'], [], $prod, $script);
        self::assertSame(0, $exit, $output);
        $this->assertResponse(['code' => 'one'], $output);
        self::assertStringContainsString('[WARN] The master keeps the code of the console command', $this->log());

        $this->writeController('two');
        $this->writeServices('two');
        \exec('rm -rf ' . \escapeshellarg($this->dir . '/var/cache/prod'));
        [$exit, $output] = $this->console(['cache:warmup'], [], $prod, $script);
        self::assertSame(0, $exit, $output);
        [$exit, $output] = $this->console(['workerman:server', 'reload'], [], $prod, $script);
        self::assertSame(0, $exit, $output);

        $this->assertResponse(['code' => 'one', 'config' => 'two'], $output);
    }

    private function log(): string
    {
        return (string) @\file_get_contents($this->dir . '/var/workerman.log');
    }

    private function commandOutput(): string
    {
        return @\file_get_contents($this->dir . '/var/command.log') . @\file_get_contents($this->dir . '/var/command.err');
    }

    private function assertProcessValue(string $expected): void
    {
        $file = $this->dir . '/var/process.value';
        Wait::until(static fn(): bool => @\file_get_contents($file) === $expected, 15);

        self::assertSame($expected, @\file_get_contents($file), 'A process must see the value that the main process resolved');
    }

    private function change(string $file, string $content): void
    {
        \file_put_contents($this->dir . '/' . $file, $content);
        \touch($this->dir . '/' . $file, \time() + 2 * $this->changes++);
    }

    private function makeOlder(string $directory): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            \touch($file->getPathname(), \time() - 10);
        }
    }

    private function writeController(string $value): void
    {
        $this->change('src/Controller.php', <<<PHP
            <?php

            namespace WmbCleanStart;

            use Symfony\\Component\\DependencyInjection\\Attribute\\Autowire;
            use Symfony\\Component\\HttpFoundation\\JsonResponse;

            final class Controller
            {
                public function __construct(
                    #[Autowire('%wmb.configured%')] private string \$config,
                    #[Autowire('%wmb.value%')] private string \$env,
                ) {
                }

                public function __invoke(): JsonResponse
                {
                    return new JsonResponse([
                        'code' => '$value',
                        'config' => \$this->config,
                        'env' => \$this->env,
                        'memory_limit' => ini_get('memory_limit'),
                        'real_env' => getenv('WMB_VALUE'),
                        'real' => getenv('WMB_REAL'),
                        'app_env' => \$_SERVER['APP_ENV'],
                        'verbosity' => getenv('SHELL_VERBOSITY'),
                        'cwd' => getcwd(),
                        'state' => getenv('WORKERMAN_CLEAN_START'),
                        'start_file' => \$_SERVER['SCRIPT_FILENAME'],
                    ]);
                }
            }
            PHP);
    }

    private function writeServices(string $value): void
    {
        $this->change('config/services.php', <<<PHP
            <?php

            use Symfony\\Component\\DependencyInjection\\Loader\\Configurator\\ContainerConfigurator;

            return static function (ContainerConfigurator \$container): void {
                \$container->parameters()->set('wmb.configured', '$value');
                \$container->services()->set(WmbCleanStart\\Controller::class)->autowire()->autoconfigure()
                    ->tag('controller.service_arguments');
            };
            PHP);
    }

    private function waitForLog(string $line, int $count): void
    {
        self::assertTrue(
            Wait::until(fn(): bool => \substr_count($this->log(), $line) >= $count, 15),
            $this->log(),
        );
    }

    /**
     * @param array<string, string|false> $expected
     * @return array<string, mixed>
     */
    private function assertResponse(array $expected, string $output): array
    {
        $response = [];
        Wait::until(function () use (&$response, $expected): bool {
            $response = $this->request();

            return \array_intersect_key($response, $expected) === $expected;
        }, 15);

        self::assertEquals($expected, \array_intersect_key($response, $expected), $output . @\file_get_contents($this->dir . '/var/workerman.log'));

        return $response;
    }

    /**
     * @param list<string>          $arguments
     * @param list<string>          $options
     * @param array<string, string> $variables
     * @return array{int, string}
     */
    private function console(array $arguments, array $options = [], array $variables = [], string $script = 'clean_start_console.php'): array
    {
        $process = $this->open($arguments, $options, $variables, $script);
        $status = [];
        self::assertTrue(Wait::until(static function () use ($process, &$status): bool {
            $status = \proc_get_status($process);

            return !$status['running'];
        }, 30), 'The command did not finish: ' . $this->commandOutput());
        \proc_close($process);

        return [(int) $status['exitcode'], $this->commandOutput()];
    }

    /**
     * @param list<string>          $arguments
     * @param list<string>          $options
     * @param array<string, string> $variables
     * @return resource
     */
    private function open(array $arguments, array $options = [], array $variables = [], string $script = 'clean_start_console.php')
    {
        $env = \getenv();
        unset($env['APP_ENV'], $env['APP_DEBUG'], $env['APP_CACHE_DIR'], $env['SYMFONY_DOTENV_VARS'], $env['SYMFONY_DOTENV_PATH'], $env['WMB_VALUE'], $env['APP_RUNTIME']);

        $output = $this->dir . '/var/command.log';
        $errors = $this->dir . '/var/command.err';
        \file_put_contents($output, '');
        \file_put_contents($errors, '');
        $process = \proc_open(
            [\PHP_BINARY, ...$options, __DIR__ . '/Fixtures/' . $script, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'a'], 2 => ['file', $errors, 'a']],
            $pipes,
            $this->dir,
            [...$env, 'WMB_CLEAN_APP_DIR' => $this->dir, ...$variables],
        );
        self::assertIsResource($process);

        return $process;
    }

    /**
     * @return array<string, mixed>
     */
    private function request(?string $socket = null): array
    {
        $client = @\stream_socket_client('unix://' . ($socket ?? $this->dir . '/var/app.sock'), $errorCode, $errorMessage, 2);
        if ($client === false) {
            return [];
        }

        \stream_set_timeout($client, 5);
        \fwrite($client, "GET /value HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        $head = '';
        while (($line = \fgets($client)) !== false && $line !== "\r\n") {
            $head .= $line;
        }
        $length = \preg_match('/^Content-Length: (\d+)/mi', $head, $matches) === 1 ? (int) $matches[1] : 0;
        $body = $length > 0 ? (string) \stream_get_contents($client, $length) : '';
        \fclose($client);

        return (array) \json_decode($body, true);
    }

    private function cleanUp(): void
    {
        if (!\is_dir($this->dir)) {
            return;
        }

        if (\is_file($this->dir . '/var/workerman.pid')) {
            $this->console(['workerman:server', 'stop']);
        }

        \exec('rm -rf ' . \escapeshellarg($this->dir));
    }
}

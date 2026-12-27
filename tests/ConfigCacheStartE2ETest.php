<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use CrazyGoat\WorkermanBundle\Util\Wait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1264
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1257
 * @see https://github.com/crazy-goat/workerman-bundle/issues/1295
 */
#[Group('e2e')]
final class ConfigCacheStartE2ETest extends TestCase
{
    use CleansUpOnSignal;

    private string $dir = '';

    /** @var list<string> */
    private array $stop = [];

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/wmb1264-' . \bin2hex(\random_bytes(4));
        foreach (['src', 'config/packages', 'var'] as $sub) {
            \mkdir($this->dir . '/' . $sub, 0700, true);
        }
        $this->cleanUpOnSignal();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->restoreSignalHandlers();
    }

    public function testServerStartsWhenTheKernelHasItsOwnCacheDir(): void
    {
        $this->writeApp(10, 11, 12, 60);
        $script = __DIR__ . '/Fixtures/custom_cache_dir_app.php';
        $this->stop = [$script, 'stop'];

        [$code, $output] = $this->execute([$script, 'start', '-d'], false);

        self::assertSame(0, $code, $output);
        self::assertTrue(Wait::until(fn(): bool => \is_file($this->dir . '/var/run/workerman.pid'), 10), $output);
        self::assertFileExists($this->dir . '/var/custom_cache/prod/workerman/config.cache.php');
        self::assertDirectoryDoesNotExist($this->dir . '/var/cache');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testNextStartAfterAChangeOfTheSources(bool $debug): void
    {
        $this->writeApp(10, 11, 12, 60);
        $first = ['yaml' => 10, 'php' => 11, 'imported' => 12, 'tasks' => ['first' => 60]];
        self::assertSame($first, $this->loadedConfig($debug));

        $this->writeApp(10, 21, 22, 90);
        $this->writeTask('SecondTask', 'second', 30);
        $changed = ['yaml' => 10, 'php' => 21, 'imported' => 22, 'tasks' => ['first' => 90, 'second' => 30]];

        self::assertSame($debug ? $changed : $first, $this->loadedConfig($debug));
    }

    private function writeApp(int $yaml, int $php, int $imported, int $schedule): void
    {
        $this->write('config/packages/framework.yaml', "framework:\n    secret: test\n");
        $this->write('config/packages/workerman.yaml', <<<YAML
            imports:
                - { resource: ../imported.yaml }
            workerman:
                status_timeout: {$yaml}
                servers:
                    - { name: web, listen: 'http+unix://%kernel.project_dir%/var/app.sock', processes: 1 }
            YAML);
        $this->write('config/packages/workerman.php', <<<PHP
            <?php

            return static function (Symfony\\Component\\DependencyInjection\\Loader\\Configurator\\ContainerConfigurator \$container): void {
                \$container->extension('workerman', ['graceful_stop_timeout' => {$php}]);
            };
            PHP);
        $this->write('config/imported.yaml', "workerman:\n    stop_timeout: {$imported}\n");
        $this->write('config/services.yaml', "services:\n    _defaults: { autowire: true, autoconfigure: true }\n    WmbCacheApp\\:\n        resource: '../src/'\n");
        $this->writeTask('FirstTask', 'first', $schedule);
    }

    private function writeTask(string $class, string $name, int $schedule): void
    {
        $this->write('src/' . $class . '.php', <<<PHP
            <?php

            namespace WmbCacheApp;

            #[\\CrazyGoat\\WorkermanBundle\\Attribute\\AsTask(name: '{$name}', schedule: '{$schedule}')]
            final class {$class}
            {
                public function __invoke(): void
                {
                }
            }
            PHP);
    }

    private function write(string $path, string $content): void
    {
        $file = $this->dir . '/' . $path;
        $changed = \is_file($file) && \file_get_contents($file) !== $content;
        \file_put_contents($file, $content);
        if ($changed) {
            \touch($file, \time() + 5);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function loadedConfig(bool $debug): array
    {
        [$code, $output] = $this->execute([__DIR__ . '/Fixtures/custom_cache_dir_config.php', 'start'], $debug);
        self::assertSame(0, $code, $output);

        $config = \json_decode($output, true);
        self::assertIsArray($config, $output);
        \ksort($config['tasks']);

        return $config;
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function execute(array $arguments, bool $debug): array
    {
        $env = \getenv();
        unset($env['APP_CACHE_DIR'], $env['APP_RUNTIME'], $env['SYMFONY_DOTENV_VARS'], $env['SYMFONY_DOTENV_PATH']);

        $output = $this->dir . '/var/command.log';
        $process = \proc_open(
            [\PHP_BINARY, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']],
            $pipes,
            null,
            [
                ...$env,
                'WMB_CACHE_APP_DIR' => $this->dir,
                'APP_ENV' => $debug ? 'dev' : 'prod',
                'APP_DEBUG' => $debug ? '1' : '0',
            ],
        );
        self::assertIsResource($process);
        $code = -1;
        self::assertTrue(Wait::until(static function () use ($process, &$code): bool {
            $status = \proc_get_status($process);
            $code = $status['exitcode'];

            return !$status['running'];
        }, 60), 'The command did not finish');
        \proc_close($process);

        return [$code, (string) \file_get_contents($output)];
    }

    private function cleanUp(): void
    {
        if ($this->dir === '' || !\is_dir($this->dir)) {
            return;
        }

        if ($this->stop !== []) {
            $this->execute($this->stop, false);
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? \rmdir($item->getPathname()) : \unlink($item->getPathname());
        }
        \rmdir($this->dir);
    }
}

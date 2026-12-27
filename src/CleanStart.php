<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Command\ServerAction;
use CrazyGoat\WorkermanBundle\Exception\InvalidEventLoopException;
use CrazyGoat\WorkermanBundle\Exception\InvalidMiddlewareException;
use CrazyGoat\WorkermanBundle\Exception\WorkermanExceptionInterface;
use CrazyGoat\WorkermanBundle\Util\PhpOptions;
use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Runtime\RunnerInterface;
use Symfony\Component\Runtime\RuntimeInterface;

/**
 * @internal
 */
final class CleanStart
{
    public const STATE = 'WORKERMAN_CLEAN_START';

    /**
     * @param array{action: string, daemon: bool, graceful: bool, overrides: mixed[]|null, checksMiddlewares: bool, cacheWarmupTimeout: int} $start
     */
    public static function replaceProcess(?Application $console, KernelInterface $kernel, array $start): string
    {
        if (!$console instanceof Application || $console->getKernel() !== $kernel) {
            return 'workerman:server is not the command of this process in the console application of the kernel';
        }

        if (!\function_exists('pcntl_exec')) {
            return 'pcntl_exec() is disabled';
        }

        $argv = \is_array($_SERVER['argv'] ?? null) ? array_values(array_filter($_SERVER['argv'], \is_string(...))) : [];
        if (\PHP_SAPI !== 'cli' || $argv === []) {
            return 'there is no PHP command line to run again';
        }

        $script = self::runtimeScript();
        if ($script === null) {
            return 'the console script does not use "vendor/autoload_runtime.php" of symfony/runtime';
        }

        $options = PhpOptions::ofThisProcess($argv);
        if ($options === null) {
            return 'the PHP options of the command line cannot be read';
        }

        $state = json_encode($start + $script + ['argv' => $argv]);
        if ($state === false) {
            return 'the arguments of the command cannot be passed to a new process';
        }

        return self::execute($options, $state);
    }

    /**
     * @param mixed[] $state
     * @return \Closure(): RunnerInterface
     */
    public static function app(mixed $console, array $state): \Closure
    {
        return static fn(): RunnerInterface => new class ($console, $state) implements RunnerInterface {
            /**
             * @param mixed[] $state
             */
            public function __construct(private readonly mixed $console, private readonly array $state)
            {
            }

            public function run(): int
            {
                return CleanStart::run($GLOBALS['runtime'] ?? null, $this->console, $this->state);
            }
        };
    }

    /**
     * @param mixed[] $state
     */
    public static function run(mixed $runtime, mixed $console, array $state): int
    {
        $application = null;
        if ($runtime instanceof RuntimeInterface && \is_callable($console)) {
            [$factory, $arguments] = $runtime->getResolver($console(...))->resolve();
            $application = $factory(...$arguments);
        }
        if ($application instanceof KernelFactory) {
            $application = $application->otherApplication();
        }

        if (!$application instanceof Application) {
            fwrite(\STDERR, "Workerman did not start: the console script returned no console application.\n");

            return 1;
        }

        $GLOBALS['workermanStarted'] = true;
        set_time_limit(0);

        try {
            return self::startServer($application, $state);
        } catch (\Throwable $e) {
            self::render($application, $e);

            return 1;
        }
    }

    /**
     * @param mixed[] $state
     */
    private static function startServer(Application $application, array $state): int
    {
        MasterWorker::useStartFile((string) $state['script']);
        ServerManager::prepareWorkerStart(ServerAction::from((string) $state['action']), (bool) $state['daemon'], (bool) $state['graceful']);

        $overrides = \is_array($state['overrides']) ? new RunOverrides(...$state['overrides']) : null;

        return (new Runner(
            new KernelFactory(static fn(): KernelInterface => $application->getKernel(), []),
            (int) $state['cacheWarmupTimeout'],
            null,
            $overrides,
            (bool) $state['checksMiddlewares'],
        ))->run();
    }

    private static function render(Application $application, \Throwable $e): void
    {
        $output = new ConsoleOutput();
        $expected = $e instanceof InvalidEventLoopException
            || $e instanceof InvalidMiddlewareException
            || $e instanceof InvalidConfigurationException
            || $e instanceof WorkermanExceptionInterface
            || $e instanceof \InvalidArgumentException;

        if ($expected) {
            (new SymfonyStyle(new ArgvInput(), $output))->getErrorStyle()->error($e->getMessage());

            return;
        }

        $application->renderThrowable($e, $output->getErrorOutput());
    }

    /**
     * @return array{script: string, autoload: string}|null
     */
    private static function runtimeScript(): ?array
    {
        $loaders = preg_grep('#[/\\\\]autoload_runtime\.php$#', get_included_files()) ?: [];
        $autoload = reset($loaders);
        $script = $_SERVER['SCRIPT_FILENAME'] ?? null;
        if (!($GLOBALS['runtime'] ?? null) instanceof RuntimeInterface || !\is_string($autoload) || !\is_string($script) || !is_file($script)) {
            return null;
        }

        return ['script' => $script, 'autoload' => $autoload];
    }

    /**
     * @param list<string> $options
     */
    private static function execute(array $options, string $state, string $binary = \PHP_BINARY): string
    {
        if (!is_executable($binary)) {
            return sprintf('the PHP binary "%s" cannot be executed', $binary);
        }

        self::releaseFileLocks();
        while (ob_get_level() > 0 && @ob_end_flush()) {
        }

        @pcntl_exec($binary, [...$options, __DIR__ . '/clean_start.php'], [...self::environment(), self::STATE => $state]);

        return sprintf('pcntl_exec() failed: %s', pcntl_strerror(pcntl_get_last_error()));
    }

    private static function releaseFileLocks(): void
    {
        foreach (get_resources('stream') as $stream) {
            if (!\in_array($stream, [\STDIN, \STDOUT, \STDERR], true)) {
                @flock($stream, \LOCK_UN);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private static function environment(): array
    {
        $environment = getenv();
        if (!isset($environment['SYMFONY_DOTENV_VARS'])) {
            return $environment;
        }

        $fromFiles = [...explode(',', $environment['SYMFONY_DOTENV_VARS']), 'SYMFONY_DOTENV_VARS', 'SYMFONY_DOTENV_PATH'];

        return array_diff_key($environment, array_flip($fromFiles));
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Util;

use CrazyGoat\WorkermanBundle\PharHelper;
use CrazyGoat\WorkermanBundle\Worker\MasterWorker;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Dotenv\Exception\FormatException;
use Symfony\Component\Dotenv\Exception\PathException;

/**
 * @internal
 */
final class DotenvReloader
{
    /** @var array<string, mixed> */
    private static array $options = [];

    /**
     * @param array<string, mixed> $runtimeOptions
     */
    public static function configure(array $runtimeOptions): void
    {
        self::$options = $runtimeOptions;
    }

    public static function reload(string $projectDir): void
    {
        if (PharHelper::isPhar() || !isset($_SERVER['SYMFONY_DOTENV_VARS']) || !class_exists(Dotenv::class)) {
            return;
        }

        $envKey = (string) (self::$options['env_var_name'] ?? 'APP_ENV');
        $debugKey = (string) (self::$options['debug_var_name'] ?? 'APP_DEBUG');
        $fixed = array_intersect_key($_SERVER, [$envKey => true, $debugKey => true]);
        $usePutenv = getenv('SYMFONY_DOTENV_VARS') !== false;
        $dotenv = (new Dotenv($envKey, $debugKey))->usePutenv($usePutenv);
        $before = [$_SERVER, $_ENV, getenv()];

        try {
            $dotenv->bootEnv(self::path($projectDir), 'dev', (array) (self::$options['test_envs'] ?? ['test']));
            $extraPaths = (array) (self::$options['dotenv_extra_paths'] ?? []);
            if ($extraPaths !== []) {
                $dotenv->load(...array_values($extraPaths));
            }
        } catch (\Throwable $e) {
            self::restore(...$before);
            MasterWorker::log('Cannot read the dotenv files again, so the worker keeps the old env values: ' . self::describe($e));
        }

        foreach ($fixed as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
            if ($usePutenv) {
                putenv($name . '=' . $value);
            }
        }
    }

    /**
     * @param array<mixed>          $server
     * @param array<mixed>          $env
     * @param array<string, string> $processEnv
     */
    private static function restore(array $server, array $env, array $processEnv): void
    {
        $_SERVER = $server;
        $_ENV = $env;

        foreach (array_keys(array_diff_key(getenv(), $processEnv)) as $name) {
            putenv((string) $name);
        }
        foreach (array_diff_assoc($processEnv, getenv()) as $name => $value) {
            putenv($name . '=' . $value);
        }
    }

    private static function describe(\Throwable $e): string
    {
        if ($e instanceof FormatException) {
            return sprintf('syntax error in "%s" on line %d.', $e->getContext()->getPath(), $e->getContext()->getLineno());
        }

        if ($e instanceof PathException) {
            return $e->getMessage();
        }

        return sprintf('%s in "%s" on line %d.', $e::class, $e->getFile(), $e->getLine());
    }

    private static function path(string $projectDir): string
    {
        if (isset(self::$options['project_dir'])) {
            return self::$options['project_dir'] . '/' . (self::$options['dotenv_path'] ?? '.env');
        }

        return $_SERVER['SYMFONY_DOTENV_PATH'] ?? $projectDir . '/.env';
    }
}

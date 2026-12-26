<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Util;

use Symfony\Component\Dotenv\Dotenv;
use Workerman\Worker;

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
        if (!isset($_SERVER['SYMFONY_DOTENV_VARS']) || !class_exists(Dotenv::class)) {
            return;
        }

        $envKey = (string) (self::$options['env_var_name'] ?? 'APP_ENV');
        $debugKey = (string) (self::$options['debug_var_name'] ?? 'APP_DEBUG');
        $fixed = array_intersect_key($_SERVER, [$envKey => true, $debugKey => true]);
        $usePutenv = getenv('SYMFONY_DOTENV_VARS') !== false;
        $dotenv = (new Dotenv($envKey, $debugKey))->usePutenv($usePutenv);

        try {
            $dotenv->bootEnv(self::path($projectDir), 'dev', (array) (self::$options['test_envs'] ?? ['test']));
            $extraPaths = (array) (self::$options['dotenv_extra_paths'] ?? []);
            if ($extraPaths !== []) {
                $dotenv->load(...array_values($extraPaths));
            }
        } catch (\Throwable $e) {
            Worker::log('Cannot read the dotenv files again, so the worker keeps old env values: ' . $e->getMessage());
        }

        foreach ($fixed as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
            if ($usePutenv) {
                putenv($name . '=' . $value);
            }
        }
    }

    private static function path(string $projectDir): string
    {
        if (isset(self::$options['project_dir'])) {
            return self::$options['project_dir'] . '/' . (self::$options['dotenv_path'] ?? '.env');
        }

        return $_SERVER['SYMFONY_DOTENV_PATH'] ?? $projectDir . '/.env';
    }
}

#!/usr/bin/env php
<?php

define('IN_PHAR', true);
Phar::mapPhar('__PHAR_ALIAS__');

$runtimeDir = isset($_SERVER['WORKERMAN_RUNTIME_DIR']) && $_SERVER['WORKERMAN_RUNTIME_DIR'] !== ''
    ? rtrim((string) $_SERVER['WORKERMAN_RUNTIME_DIR'], '/')
    // Phar::running() is empty inside a stub; __FILE__ is the PHAR path there.
    : dirname(Phar::running(false) ?: __FILE__);

$_SERVER['APP_RUNTIME'] = '__RUNTIME_CLASS__';

require 'phar://__PHAR_ALIAS__/vendor/autoload.php';

if (is_file($runtimeDir . '/.env')) {
    if (class_exists(Symfony\Component\Dotenv\Dotenv::class)) {
        $pharDotenvRefusal = (new CrazyGoat\WorkermanBundle\Phar\DotenvGuard(posix_geteuid()))->refusal($runtimeDir);
        if ($pharDotenvRefusal !== null) {
            fwrite(STDERR, $pharDotenvRefusal . PHP_EOL);
            exit(1);
        }

        $pharDotenvWarnings = CrazyGoat\WorkermanBundle\Phar\DotenvGuard::loadKeepingRealEnvironment($runtimeDir, static function () use ($runtimeDir): void {
            (new Symfony\Component\Dotenv\Dotenv())->loadEnv($runtimeDir . '/.env', 'APP_ENV', '__APP_ENV__');
        });
        foreach ($pharDotenvWarnings as $pharDotenvWarning) {
            fwrite(STDERR, $pharDotenvWarning . PHP_EOL);
        }

        if (preg_match('/^[a-zA-Z0-9_\x80-\xff]*$/', (string) ($_SERVER['APP_ENV'] ?? '')) !== 1) {
            fwrite(STDERR, sprintf('APP_ENV has invalid characters. Use letters, digits and "_". Look at the environment and at the .env files in "%s".' . PHP_EOL, $runtimeDir));
            exit(1);
        }
    } else {
        fwrite(STDERR, sprintf('The file "%s/.env" is ignored: the application has no symfony/dotenv.' . PHP_EOL, $runtimeDir));
    }
}

$pharBuildCachePrefix = $runtimeDir . '/var/cache/build-';

// Symfony (MicroKernelTrait) and Runner read $_SERVER, while Dotenv and other
// consumers may read $_ENV or getenv(). Mirror a user-provided value to all
// three, and fall back to the runtime directory when none is set.
$pharRuntimeDefaults = [
    'APP_CACHE_DIR' => $pharBuildCachePrefix . '__BUILD_ID__-' . hash('xxh64', __FILE__),
    'APP_LOG_DIR' => $runtimeDir . '/var/log',
];

foreach ($pharRuntimeDefaults as $pharEnvName => $pharEnvDefault) {
    $pharEnvValue = current(array_filter(
        [$_SERVER[$pharEnvName] ?? null, $_ENV[$pharEnvName] ?? null, getenv($pharEnvName)],
        static fn(mixed $value): bool => is_string($value) && $value !== '',
    ));
    if ($pharEnvValue === false || str_starts_with($pharEnvValue, $pharBuildCachePrefix)) {
        $pharEnvValue = $pharEnvDefault;
    }

    $_SERVER[$pharEnvName] = $pharEnvValue;
    $_ENV[$pharEnvName] = $pharEnvValue;
    putenv($pharEnvName . '=' . $pharEnvValue);
}

$env = $_SERVER['APP_ENV'] ?? '__APP_ENV__';
$debug = filter_var($_SERVER['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOL);

$pharCacheRefusal = CrazyGoat\WorkermanBundle\RootCacheGuard::refusal(
    $debug,
    static function (string $message): void {
        fwrite(STDERR, $message . PHP_EOL);
    },
    $_SERVER['APP_CACHE_DIR'],
    $_SERVER['APP_CACHE_DIR'] . '/' . $env,
    ...(($_SERVER['APP_BUILD_DIR'] ?? '') === '' ? [] : [$_SERVER['APP_BUILD_DIR'], $_SERVER['APP_BUILD_DIR'] . '/' . $env]),
);
if ($pharCacheRefusal !== null) {
    fwrite(STDERR, $pharCacheRefusal . PHP_EOL);
    exit(1);
}

foreach (['/var/cache', '/var/log', '/var/run'] as $sub) {
    $dir = $runtimeDir . $sub;
    if (!CrazyGoat\WorkermanBundle\Worker\RootFile::createDirectory($dir)) {
        fwrite(STDERR, sprintf('Unable to create runtime directory "%s". Set WORKERMAN_RUNTIME_DIR to a writable path.' . PHP_EOL, $dir));
        exit(1);
    }
}

$kernel = new __KERNEL_CLASS__($env, $debug);
$application = new Symfony\Bundle\FrameworkBundle\Console\Application($kernel);
$application->run(new Symfony\Component\Console\Input\ArgvInput());

__HALT_COMPILER();

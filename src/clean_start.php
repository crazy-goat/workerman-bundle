<?php

declare(strict_types=1);

if (\PHP_SAPI !== 'cli') {
    exit(1);
}

$workermanStart = json_decode((string) getenv('WORKERMAN_CLEAN_START'), true);
putenv('WORKERMAN_CLEAN_START');
unset($_SERVER['WORKERMAN_CLEAN_START'], $_ENV['WORKERMAN_CLEAN_START']);

$workermanAutoload = \is_array($workermanStart) ? ($workermanStart['autoload'] ?? null) : null;
if (!\is_array($workermanStart) || !\is_string($workermanAutoload) || basename($workermanAutoload) !== 'autoload_runtime.php' || !is_file($workermanAutoload)) {
    fwrite(\STDERR, "This script is a part of \"workerman:server start\". Do not run it.\n");
    exit(1);
}

$argv = (array) $workermanStart['argv'];
$_SERVER['argv'] = $argv;
$_SERVER['argc'] = \count($argv);
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/clean_app.php';

register_shutdown_function(static function () use ($workermanStart): void {
    if (($GLOBALS['workermanStarted'] ?? false) !== true) {
        fwrite(\STDERR, sprintf("Workerman did not start: the new process ended before the server started.%s\n", $workermanStart['action'] === 'restart' ? ' The old server is stopped.' : ''));
        exit(1);
    }
});

try {
    require $workermanAutoload;
} catch (\Throwable $workermanFailure) {
    fwrite(\STDERR, \CrazyGoat\WorkermanBundle\Worker\StartReport::describe($workermanFailure) . "\n");
    exit(1);
}

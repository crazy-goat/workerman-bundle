<?php

declare(strict_types=1);

$workermanStart = json_decode((string) getenv('WORKERMAN_CLEAN_START'), true);
putenv('WORKERMAN_CLEAN_START');
unset($_SERVER['WORKERMAN_CLEAN_START'], $_ENV['WORKERMAN_CLEAN_START']);

if (\PHP_SAPI !== 'cli' || !\is_array($workermanStart)) {
    fwrite(\STDERR, "This script is a part of \"workerman:server start\". Do not run it.\n");
    exit(1);
}

$argv = (array) $workermanStart['argv'];
$_SERVER['argv'] = $argv;
$_SERVER['argc'] = \count($argv);
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/clean_app.php';

require (string) $workermanStart['autoload'];

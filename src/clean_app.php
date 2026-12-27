<?php

declare(strict_types=1);

if (\PHP_SAPI !== 'cli') {
    exit(1);
}

$workermanStart = $GLOBALS['workermanStart'] ?? null;
if (!\is_array($workermanStart)) {
    fwrite(\STDERR, "This script is a part of \"workerman:server start\". Do not run it.\n");
    exit(1);
}

foreach (['SCRIPT_FILENAME', 'SCRIPT_NAME', 'PHP_SELF', 'PATH_TRANSLATED'] as $workermanName) {
    $_SERVER[$workermanName] = (string) $workermanStart['script'];
}

return \CrazyGoat\WorkermanBundle\CleanStart::app(require $_SERVER['SCRIPT_FILENAME'], $workermanStart);

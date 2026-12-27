<?php

declare(strict_types=1);

$workermanStart = $GLOBALS['workermanStart'] ?? null;
if (!\is_array($workermanStart)) {
    fwrite(\STDERR, "This script is a part of \"workerman:server start\". Do not run it.\n");
    exit(1);
}

$_SERVER['SCRIPT_FILENAME'] = $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $_SERVER['PATH_TRANSLATED'] = (string) $workermanStart['script'];

return \CrazyGoat\WorkermanBundle\CleanStart::app(require $_SERVER['SCRIPT_FILENAME'], $workermanStart);

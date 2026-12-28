#!/usr/bin/env php
<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Test\Parallel\ParallelRun;

require __DIR__ . '/../vendor/autoload.php';

$options = getopt('', ['workers:', 'without-e2e', 'coverage']);
$options = is_array($options) ? $options : [];
$workers = $options['workers'] ?? getenv('WMB_TEST_WORKERS');

exit((new ParallelRun(
    dirname(__DIR__),
    is_numeric($workers) ? max(1, (int) $workers) : ParallelRun::DEFAULT_WORKERS,
    isset($options['without-e2e']),
    isset($options['coverage']),
))->run());

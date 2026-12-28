#!/usr/bin/env php
<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Test\Parallel\CoverageMerge;
use CrazyGoat\WorkermanBundle\Test\Parallel\ParallelRun;

require __DIR__ . '/../vendor/autoload.php';

$options = getopt('', ['workers:', 'shard:', 'without-e2e', 'coverage', 'merge-coverage:']);
$options = is_array($options) ? $options : [];

if (is_string($options['merge-coverage'] ?? null)) {
    (new CoverageMerge(dirname(__DIR__)))->mergeParts($options['merge-coverage']);
    exit(0);
}

$shard = is_string($options['shard'] ?? null) ? $options['shard'] : '1/1';
if (preg_match('/^([1-9]\d*)\/([1-9]\d*)$/', $shard, $match) !== 1 || (int) $match[1] > (int) $match[2]) {
    fwrite(STDERR, "--shard needs a value such as 1/2\n");
    exit(2);
}
$workers = $options['workers'] ?? getenv('WMB_TEST_WORKERS');

exit((new ParallelRun(
    dirname(__DIR__),
    is_numeric($workers) ? max(1, (int) $workers) : ParallelRun::DEFAULT_WORKERS,
    isset($options['without-e2e']),
    isset($options['coverage']),
    (int) $match[1],
    (int) $match[2],
))->run());

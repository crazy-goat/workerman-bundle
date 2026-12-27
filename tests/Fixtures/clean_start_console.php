<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\CleanStartKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

$_SERVER['APP_RUNTIME_OPTIONS'] = [
    'project_dir' => (string) getenv('WMB_CLEAN_APP_DIR'),
    'disable_dotenv' => false,
    'use_putenv' => getenv('WMB_CLEAN_PUTENV') !== false,
];

require_once dirname(__DIR__, 2) . '/vendor/autoload_runtime.php';

SubprocessCoverage::start();

ob_start(static function (string $buffer): string {
    SubprocessCoverage::write();

    return $buffer;
});

$secondRun = getenv('WMB_CLEAN_SECOND_RUN');
if ($secondRun !== false) {
    $marker = getenv('WMB_CLEAN_APP_DIR') . '/var/first-run';
    if (is_file($marker)) {
        if ($secondRun === 'exit') {
            exit(0);
        }

        throw new RuntimeException('The console script fails in its second run.');
    }
    touch($marker);
}

if (getenv('WMB_CLEAN_LOCK') !== false) {
    $lock = fopen((string) getenv('WMB_CLEAN_LOCK'), 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "The console script cannot take its lock.\n");
        exit(3);
    }
}

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'WmbCleanStart\\')) {
        require getenv('WMB_CLEAN_APP_DIR') . '/src/' . substr($class, strlen('WmbCleanStart\\')) . '.php';
    }
});

return static fn(array $context): Application => new Application(new CleanStartKernel(
    $context['APP_ENV'],
    (bool) $context['APP_DEBUG'],
    (string) getenv('WMB_CLEAN_APP_DIR'),
));

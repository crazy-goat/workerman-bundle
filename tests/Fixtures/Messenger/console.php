<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\Test\App\SubprocessCoverage;
use CrazyGoat\WorkermanBundle\Test\Fixtures\Messenger\MessengerKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

$loader = require dirname(__DIR__, 3) . '/vendor/autoload.php';

if (getenv('WMB_MSG_WITHOUT_MESSENGER') === '1') {
    $loader->setPsr4('Symfony\\Component\\Messenger\\', __DIR__ . '/missing');
}

SubprocessCoverage::start();

$directory = (string) getenv('WMB_MSG_DIR');
$workerman = json_decode((string) getenv('WMB_MSG_CONFIG'), true, flags: \JSON_THROW_ON_ERROR);
assert(is_array($workerman));

(new Application(new MessengerKernel($directory, $workerman)))->run();

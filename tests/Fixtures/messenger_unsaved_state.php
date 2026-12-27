<?php

declare(strict_types=1);

use CrazyGoat\WorkermanBundle\KernelFactory;
use CrazyGoat\WorkermanBundle\Messenger\ConsumerConfig;
use CrazyGoat\WorkermanBundle\Worker\MessengerWorker;
use Symfony\Component\HttpKernel\KernelInterface;
use Workerman\Worker;

require __DIR__ . '/../../vendor/autoload.php';

new MessengerWorker(
    new KernelFactory(static fn(): KernelInterface => throw new RuntimeException('boot failed for redis://app:topsecret@cache:6379'), []),
    null,
    null,
    ConsumerConfig::listFromConfig([['transports' => ['async']]], ['async'])[0],
);

$worker = array_values(Worker::getAllWorkers())[0];
(new ReflectionProperty(Worker::class, 'outputStream'))->setValue(null, STDOUT);
Worker::$logFile = '/dev/null';
assert($worker->onWorkerStart !== null);
($worker->onWorkerStart)($worker);

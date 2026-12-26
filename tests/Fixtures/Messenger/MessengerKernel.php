<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\Messenger;

use CrazyGoat\WorkermanBundle\WorkermanBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Schedule;

final class MessengerKernel extends Kernel
{
    /**
     * @param mixed[] $workerman
     */
    public function __construct(private readonly string $directory, private readonly array $workerman)
    {
        parent::__construct('messenger', false);
    }

    public function getProjectDir(): string
    {
        return $this->directory;
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new WorkermanBundle()];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            $framework = ['secret' => 'test', 'http_method_override' => false];
            $messenger = interface_exists(MessageBusInterface::class);
            if ($messenger) {
                $queue = 'file://' . $this->directory . '/queue/';
                $retry = ['max_retries' => 1, 'delay' => 0];
                $framework['messenger'] = [
                    'failure_transport' => 'failed',
                    'transports' => [
                        'async' => ['dsn' => $queue . 'async', 'retry_strategy' => $retry],
                        'other' => ['dsn' => $queue . 'other'],
                        'broken' => ['dsn' => $queue . 'missing'],
                        'failed' => ['dsn' => $queue . 'failed'],
                    ],
                ];
            } elseif (class_exists(Schedule::class)) {
                $framework['scheduler'] = false;
            }
            $container->loadFromExtension('framework', $framework);
            $container->loadFromExtension('workerman', $this->workerman + [
                'pid_file' => $this->directory . '/var/run/workerman.pid',
                'log_file' => $this->directory . '/var/log/workerman.log',
                'stdout_file' => $this->directory . '/var/log/stdout.log',
            ]);

            $container->register('logger', FileLogger::class)->setArguments([$this->directory . '/app.log']);
            if (!$messenger) {
                return;
            }

            $container->register(Journal::class)->setArguments([$this->directory . '/journal']);
            $container->register(FileTransportFactory::class)->addTag('messenger.transport_factory');
            $container->register(TestHandler::class)
                ->setAutoconfigured(true)
                ->setArguments([new Reference(Journal::class), '%kernel.runtime_mode.web%']);
            foreach ([TickHandler::class, HandledListener::class] as $class) {
                $container->register($class)->setAutoconfigured(true)->setArguments([new Reference(Journal::class)]);
            }
            if (class_exists(Schedule::class)) {
                $container->register(TickSchedule::class)->setAutoconfigured(true);
            }
        });
    }
}

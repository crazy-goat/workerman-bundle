<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Messenger;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Worker as MessengerCoreWorker;
use Workerman\Worker;

/**
 * @internal
 */
final class Consumer
{
    private const STOP_SIGNALS = [\SIGINT, \SIGTERM, \SIGQUIT, \SIGHUP, \SIGTSTP, \SIGUSR1, \SIGUSR2];

    private bool $stopRequested = false;

    private int $received = 0;

    private ?MessengerCoreWorker $worker = null;

    public function handleSignals(): void
    {
        pcntl_async_signals(true);
        foreach (self::STOP_SIGNALS as $signal) {
            pcntl_signal($signal, $this->requestStop(...));
        }
        foreach ([\SIGIOT, \SIGIO] as $signal) {
            pcntl_signal($signal, static fn(int $signal) => Worker::signalHandler($signal));
        }
        pcntl_signal_dispatch();
    }

    public function isStopRequested(): bool
    {
        return $this->stopRequested;
    }

    /**
     * @throws \Throwable
     */
    public function consume(KernelInterface $kernel, ConsumerConfig $config): bool
    {
        if ($this->stopRequested) {
            return true;
        }

        $this->watch($kernel);

        $application = new Application($kernel);
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $this->dispatchOnlyStopSignalsOfTheCommand($application);

        $input = ['command' => 'messenger:consume', 'receivers' => $config->transports, '--no-interaction' => true];
        foreach ($config->options as $name => $value) {
            $input['--' . $name] = $value;
        }

        $output = fopen('php://output', 'w');
        \assert($output !== false);

        $startedAt = microtime(true);
        $exitCode = $application->run(new ArrayInput($input), new StreamOutput($output));

        return $this->stopRequested
            || ($exitCode === 0 && ($this->received > 0 || microtime(true) - $startedAt >= 1.0));
    }

    private function requestStop(): void
    {
        $this->stopRequested = true;
        $this->worker?->stop();
    }

    private function watch(KernelInterface $kernel): void
    {
        $dispatcher = $kernel->getContainer()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);

        $dispatcher->addListener(WorkerStartedEvent::class, function (WorkerStartedEvent $event): void {
            $this->worker = $event->getWorker();
            if ($this->stopRequested) {
                $this->worker->stop();
            }
        }, 1024);
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, function (): void {
            ++$this->received;
        }, 1024);
    }

    private function dispatchOnlyStopSignalsOfTheCommand(Application $application): void
    {
        $command = $application->find('messenger:consume');
        if ($command instanceof LazyCommand) {
            $command = $command->getCommand();
        }

        $application->setSignalsToDispatchEvent(...array_values(array_intersect([\SIGINT, \SIGTERM, \SIGQUIT], $this->subscribedSignals($command))));
    }

    /**
     * @return int[]
     */
    private function subscribedSignals(object $command): array
    {
        return $command instanceof SignalableCommandInterface ? $command->getSubscribedSignals() : [];
    }
}

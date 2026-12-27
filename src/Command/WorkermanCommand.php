<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Command;

use CrazyGoat\WorkermanBundle\Exception\ConfigurationNotLoadedException;
use CrazyGoat\WorkermanBundle\Exception\InvalidEventLoopException;
use CrazyGoat\WorkermanBundle\Exception\InvalidMiddlewareException;
use CrazyGoat\WorkermanBundle\Exception\ServerAlreadyRunningException;
use CrazyGoat\WorkermanBundle\Exception\ServerNotRunningException;
use CrazyGoat\WorkermanBundle\Exception\ServerPermissionException;
use CrazyGoat\WorkermanBundle\Exception\ServerStopFailedException;
use CrazyGoat\WorkermanBundle\Exception\WorkermanExceptionInterface;
use CrazyGoat\WorkermanBundle\Exception\ZeroDowntimeRestartException;
use CrazyGoat\WorkermanBundle\RunOverrides;
use CrazyGoat\WorkermanBundle\ServerManager;
use Symfony\Bundle\FrameworkBundle\Console\Application as FrameworkConsole;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'workerman:server', description: 'Manage the Workerman server')]
final class WorkermanCommand extends Command
{
    public function __construct(
        private readonly ServerManager $serverManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(
            'action',
            InputArgument::REQUIRED,
            'Action: ' . implode('|', ServerAction::values()),
            null,
            ServerAction::values(),
        )
            ->addOption('daemon', 'd', InputOption::VALUE_NONE, 'Run in daemon mode')
            ->addOption('grace', 'g', InputOption::VALUE_NONE, 'Gracefully operate')
            ->addOption('listen', null, InputOption::VALUE_REQUIRED, 'Listen address of one server for this run (start, restart)')
            ->addOption('processes', null, InputOption::VALUE_REQUIRED, 'Number of worker processes of one server for this run (start, restart)')
            ->addOption('max-requests', null, InputOption::VALUE_REQUIRED, 'Reload a worker after this many requests, for this run (start, restart)')
            ->addOption('server', null, InputOption::VALUE_REQUIRED, 'Name of the server that --listen and --processes change')
            ->addOption('zero-downtime', null, InputOption::VALUE_NONE, 'Restart a daemon with "reuse_port" and keep answering (restart -d, Linux)')
            ->addOption('ready-timeout', null, InputOption::VALUE_REQUIRED, 'Seconds --zero-downtime waits for the new workers', '30')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format of status: text or json', 'text', ['text', 'json'])
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $action = $input->getArgument('action');
        $invalidActionMessage = 'Invalid action. Allowed: ' . implode(', ', ServerAction::values());

        if (!\is_string($action)) {
            $io->error($invalidActionMessage);

            return Command::FAILURE;
        }

        $serverAction = ServerAction::tryFrom($action);

        if ($serverAction === null) {
            $io->error($invalidActionMessage);

            return Command::FAILURE;
        }

        $format = $input->getOption('format');
        if ($format !== 'text' && ($format !== 'json' || $serverAction !== ServerAction::STATUS)) {
            $io->error('The option --format takes "text" or "json", and "json" works only with status.');

            return Command::FAILURE;
        }

        if ($format === 'json') {
            return $this->handleJsonStatus($output);
        }

        $daemon = (bool) $input->getOption('daemon');
        $graceful = (bool) $input->getOption('grace');
        $overrides = $this->createRunOverrides($input);

        if ($overrides instanceof RunOverrides && !\in_array($serverAction, [ServerAction::START, ServerAction::RESTART], true)) {
            $io->error(\sprintf('The options --listen, --processes, --max-requests and --server work only with start and restart, not with %s.', $serverAction->value));

            return Command::FAILURE;
        }

        $zeroDowntime = (bool) $input->getOption('zero-downtime');
        if ($zeroDowntime && $serverAction !== ServerAction::RESTART) {
            $io->error(\sprintf('The option --zero-downtime works only with restart, not with %s.', $serverAction->value));

            return Command::FAILURE;
        }

        $startsWorkers = $serverAction === ServerAction::START || $serverAction === ServerAction::RESTART;
        $error = $startsWorkers ? $this->commandWordError($serverAction) : null;
        if ($error !== null) {
            $io->error($error);

            return Command::FAILURE;
        }

        try {
            if ($zeroDowntime) {
                return $this->handleZeroDowntimeRestart($io, $daemon, $overrides, $input->getOption('ready-timeout'));
            }

            return match ($serverAction) {
                ServerAction::START => $this->handleStart($io, $daemon, $graceful, $overrides),
                ServerAction::STOP => $this->handleStop($io, $graceful),
                ServerAction::RESTART => $this->handleRestart($io, $daemon, $graceful, $overrides),
                ServerAction::RELOAD => $this->handleReload($io, $graceful),
                ServerAction::STATUS => $this->handleOutput($io, $this->serverManager->getStatus(), 'No status data available.'),
                ServerAction::CONNECTIONS => $this->handleOutput($io, $this->serverManager->getConnections(), 'No connection data available.'),
            };
        } catch (ServerNotRunningException | ServerAlreadyRunningException | ServerStopFailedException | InvalidEventLoopException | InvalidMiddlewareException | ZeroDowntimeRestartException | ServerPermissionException | ConfigurationNotLoadedException $e) {
            ($startsWorkers ? $io->getErrorStyle() : $io)->error($e->getMessage());

            return Command::FAILURE;
        } catch (InvalidConfigurationException | WorkermanExceptionInterface | \InvalidArgumentException $e) {
            if (!$overrides instanceof RunOverrides && !$startsWorkers) {
                throw $e;
            }

            ($startsWorkers ? $io->getErrorStyle() : $io)->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    private function createRunOverrides(InputInterface $input): ?RunOverrides
    {
        [$listen, $processes, $maxRequests, $server] = array_map(
            static function (string $name) use ($input): ?string {
                $value = $input->getOption($name);

                return \is_string($value) ? $value : null;
            },
            ['listen', 'processes', 'max-requests', 'server'],
        );

        if ($listen === null && $processes === null && $maxRequests === null && $server === null) {
            return null;
        }

        return new RunOverrides($listen, $processes, $maxRequests, $server);
    }

    private function commandWordError(ServerAction $action): ?string
    {
        foreach (\is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [] as $argument) {
            if (!\is_string($argument) || ServerAction::tryFrom($argument) === null) {
                continue;
            }

            return $argument === $action->value ? null : \sprintf(
                'Workerman would run "%1$s" instead of "%2$s", because it takes the first command word of the command line. Write an option value with "=", for example --server=%1$s.',
                $argument,
                $action->value,
            );
        }

        return null;
    }

    private function handleStart(SymfonyStyle $io, bool $daemon, bool $graceful, ?RunOverrides $overrides): int
    {
        $io->text('Workerman is starting...');

        return $this->serverManager->start($daemon, $graceful, $overrides, $this->getFrameworkConsole());
    }

    private function handleStop(SymfonyStyle $io, bool $graceful): int
    {
        $io->text(\sprintf('Workerman is %s...', $graceful ? 'gracefully stopping' : 'stopping'));

        if (!$this->serverManager->stop($graceful)) {
            throw new ServerStopFailedException();
        }

        $io->success('Workerman stopped successfully.');

        return Command::SUCCESS;
    }

    private function handleRestart(SymfonyStyle $io, bool $daemon, bool $graceful, ?RunOverrides $overrides): int
    {
        if (!$overrides instanceof RunOverrides && $this->serverManager->isRunning()) {
            $io->text(\sprintf('Workerman is %s...', $graceful ? 'gracefully restarting' : 'restarting'));
        }

        $result = $this->serverManager->restart($daemon, $graceful, $overrides, $this->getFrameworkConsole());

        if ($result === Command::SUCCESS) {
            $io->text('Workerman restarted.');
        }

        return $result;
    }

    private function getFrameworkConsole(): ?FrameworkConsole
    {
        $application = $this->getApplication();
        if (!$application instanceof FrameworkConsole) {
            return null;
        }

        $input = new ArgvInput();

        try {
            $input->bind($application->getDefinition());
        } catch (ConsoleException) {
        }

        try {
            $command = $application->find((string) $input->getFirstArgument());
        } catch (ConsoleException) {
            return null;
        }

        return $command->getName() === $this->getName() ? $application : null;
    }

    /**
     * @throws ZeroDowntimeRestartException
     */
    private function handleZeroDowntimeRestart(SymfonyStyle $io, bool $daemon, ?RunOverrides $overrides, mixed $readyTimeout): int
    {
        $seconds = \filter_var($readyTimeout, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($seconds === false) {
            $io->error('The option --ready-timeout must be a positive integer.');

            return Command::FAILURE;
        }

        $io->text('Workerman is restarting without downtime...');
        $this->serverManager->restartWithoutDowntime($daemon, $overrides, $seconds, $io->warning(...));
        $io->success('Workerman restarted.');

        return Command::SUCCESS;
    }

    private function handleReload(SymfonyStyle $io, bool $graceful): int
    {
        $this->serverManager->reload($graceful);
        $missing = $this->serverManager->missingStaticRoot();
        if ($missing !== null) {
            $io->warning(\sprintf('The static files root "%s" does not exist, so the server can cancel this reload. See the log file.', $missing));
        }

        $io->success(\sprintf('Workerman %s signal sent.', $graceful ? 'graceful reload' : 'reload'));

        return Command::SUCCESS;
    }

    private function handleJsonStatus(OutputInterface $output): int
    {
        $report = $this->serverManager->getStatusReport();
        $output->writeln($report->toJson(), OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);

        return $report->state->exitCode();
    }

    private function handleOutput(SymfonyStyle $io, ?string $content, string $emptyMessage): int
    {
        if ($content !== null) {
            $io->text($content);
        } else {
            $io->warning($emptyMessage);
        }

        return Command::SUCCESS;
    }
}

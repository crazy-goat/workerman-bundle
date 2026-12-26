<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures\phar_app\src;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpKernel\KernelInterface;

#[AsCommand(name: 'app:probe')]
final class ProbeCommand extends Command
{
    public function __construct(private readonly KernelInterface $kernel)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln((string) json_encode([
            'PROBE_A' => $_SERVER['PROBE_A'] ?? null,
            'PROBE_B' => $_SERVER['PROBE_B'] ?? null,
            'PROBE_C' => $_SERVER['PROBE_C'] ?? null,
            'runtimeDir' => $_SERVER['WORKERMAN_RUNTIME_DIR'] ?? null,
            'trust' => $_SERVER['WORKERMAN_TRUST_UNSAFE_CONFIG_CACHE'] ?? null,
            'buildDir' => $_SERVER['APP_BUILD_DIR'] ?? null,
            'shareDir' => $_SERVER['APP_SHARE_DIR'] ?? null,
            'logDir' => $_SERVER['APP_LOG_DIR'] ?? null,
            'environment' => $this->kernel->getEnvironment(),
            'debug' => $this->kernel->isDebug(),
            'cacheDir' => $this->kernel->getCacheDir(),
        ], JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }
}

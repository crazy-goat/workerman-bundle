<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Command;

use CrazyGoat\WorkermanBundle\Util\MutablePropertyFinder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Service\ResetInterface;

#[AsCommand(name: 'workerman:debug:state', description: 'List the services that can keep state between requests')]
final class DebugStateCommand extends Command
{
    private readonly MutablePropertyFinder $finder;

    /**
     * @param list<array{string, string, list<string>}> $services
     */
    public function __construct(
        private readonly array $services,
        string $projectDir,
    ) {
        parent::__construct();
        $this->finder = new MutablePropertyFinder($projectDir);
    }

    protected function configure(): void
    {
        $this
            ->addOption('namespace', null, InputOption::VALUE_REQUIRED, 'Show only the classes of this namespace, for example "App"')
            ->addOption('vendor', null, InputOption::VALUE_NONE, 'Also read the classes in vendor/');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $namespace = $input->getOption('namespace');
        $prefix = \is_string($namespace) && $namespace !== '' ? \rtrim($namespace, '\\') . '\\' : '';
        $includeVendor = (bool) $input->getOption('vendor');

        $rows = [];
        $unreadable = [];
        foreach ($this->services as [$id, $class, $setupMethods]) {
            $properties = \str_starts_with($class, $prefix) ? $this->mutableProperties($class, $setupMethods, $includeVendor) : [];
            if ($properties === null) {
                $unreadable[$class] = true;
            } elseif ($properties !== []) {
                $rows[] = [$id, $class, '$' . \implode(', $', $properties)];
            }
        }

        if ($rows === []) {
            $io->success('No service with a mutable property found.');
        } else {
            $io->table(['Service', 'Class', 'Mutable properties'], $rows);
        }

        if ($unreadable !== []) {
            $io->warning(\sprintf('%d classes could not be read, so they are not in the list.', \count($unreadable)));
        }

        $io->note([
            'These are hints, not errors. A cache that does not depend on the request is safe.',
            'The command reads source code. It reports a property only if a method of the class writes it directly after the construction.',
            'It cannot see: changes inside an object ($this->items->add()), static properties and variables, global state, writes from another class or through a reference, "??=", services that are not shared, and objects that are not services.',
            'It also misses writes in property hooks, "$this->$name", "foreach (... as &$item)" and writes through "$that = $this".',
            $includeVendor ? 'Classes in vendor/ are included.' : 'Classes in vendor/ are skipped. Use --vendor to read them.',
        ]);

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $setupMethods
     * @return list<string>|null
     */
    private function mutableProperties(string $class, array $setupMethods, bool $includeVendor): ?array
    {
        try {
            if (!\class_exists($class)) {
                return \str_contains($class, '\\') && !\interface_exists($class) && !\trait_exists($class) ? null : [];
            }

            $reflection = new \ReflectionClass($class);
            if ($reflection->implementsInterface(ResetInterface::class) || (!$includeVendor && $this->finder->isVendor($reflection))) {
                return [];
            }

            return $this->finder->find($reflection, $setupMethods, $includeVendor);
        } catch (\Error | \ReflectionException) {
            return null;
        }
    }
}

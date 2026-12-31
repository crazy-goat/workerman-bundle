<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Util\DotenvReloader;
use Symfony\Component\Runtime\ResolverInterface;
use Symfony\Component\Runtime\RunnerInterface;
use Symfony\Component\Runtime\SymfonyRuntime;

class Runtime extends SymfonyRuntime
{
    /**
     * @param mixed[] $options
     */
    public function __construct(array $options = [])
    {
        parent::__construct($options);

        DotenvReloader::configure($this->options);
    }

    public function getRunner(object|null $application): RunnerInterface
    {
        if ($application instanceof KernelFactory) {
            return new FrontControllerRunner(
                $application,
                CacheWarmupTimeoutConfig::resolve(),
                fn(object $other): RunnerInterface => parent::getRunner($other),
            );
        }

        return parent::getRunner($application);
    }

    public function getResolver(callable $callable, \ReflectionFunction|null $reflector = null): ResolverInterface
    {
        $resolver = parent::getResolver($callable, $reflector);

        return new Resolver($resolver, $this->options);
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Exception\KernelCreationException;
use CrazyGoat\WorkermanBundle\Util\DotenvReloader;
use Symfony\Component\HttpKernel\KernelInterface;

final class KernelFactory
{
    private ?object $application = null;

    /**
     * @param mixed[] $args
     */
    public function __construct(private readonly \Closure $app, private readonly array $args)
    {
    }

    public function createKernel(): KernelInterface
    {
        $application = $this->application();

        if (!$application instanceof KernelInterface) {
            throw new KernelCreationException($application === null ? null : get_debug_type($application));
        }

        return $application;
    }

    /**
     * @internal
     */
    public function otherApplication(): ?object
    {
        $application = $this->application();

        return $application instanceof KernelInterface ? null : $application;
    }

    private function application(): ?object
    {
        return $this->application ??= ($this->app)(...$this->args);
    }

    public function bootKernel(?string $defaultRuntimeMode = null): KernelInterface
    {
        $kernel = $this->createKernel();
        if ($kernel->isDebug()) {
            DotenvReloader::reload($kernel->getProjectDir());
        }
        if ($defaultRuntimeMode !== null) {
            $kernel = $this->useRuntimeMode($kernel, $defaultRuntimeMode);
        }
        $kernel->boot();

        return $kernel;
    }

    private function useRuntimeMode(KernelInterface $kernel, string $mode): KernelInterface
    {
        if (isset($_SERVER['APP_RUNTIME_MODE']) || isset($_ENV['APP_RUNTIME_MODE']) || getenv('APP_RUNTIME_MODE') !== false) {
            return $kernel;
        }

        $_SERVER['APP_RUNTIME_MODE'] = $mode;

        try {
            $kernel->getContainer();
        } catch (\LogicException) {
            return $kernel;
        }

        return $this->application = clone $kernel;
    }

    public function getEnvironment(): string
    {
        return $this->createKernel()->getEnvironment();
    }

    public function isDebug(): bool
    {
        return $this->createKernel()->isDebug();
    }

    public function getProjectDir(): string
    {
        return $this->createKernel()->getProjectDir();
    }

    public function getCacheDir(): string
    {
        return $this->createKernel()->getCacheDir();
    }

    public function getLogDir(): string
    {
        $runtimeDir = PharHelper::getRuntimeDir($this->getProjectDir());

        return $runtimeDir . '/var/log';
    }

    public function getRuntimeDir(): string
    {
        return PharHelper::getRuntimeDir($this->getProjectDir());
    }

    public function isPhar(): bool
    {
        return PharHelper::isPhar();
    }
}

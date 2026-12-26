<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle;

use CrazyGoat\WorkermanBundle\Exception\KernelCreationException;
use CrazyGoat\WorkermanBundle\Util\DotenvReloader;
use Symfony\Component\HttpKernel\KernelInterface;

final class KernelFactory
{
    private ?KernelInterface $kernel = null;

    /**
     * @param mixed[] $args
     */
    public function __construct(private readonly \Closure $app, private readonly array $args)
    {
    }

    public function createKernel(): KernelInterface
    {
        if (!$this->kernel instanceof KernelInterface) {
            $this->kernel = ($this->app)(...$this->args);
        }

        if (!$this->kernel instanceof KernelInterface) {
            throw new KernelCreationException();
        }

        return $this->kernel;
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

        return $this->kernel = clone $kernel;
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
        $runtimeDir = PharHelper::getRuntimeDir($this->getProjectDir());
        $publishedBase = $_SERVER['APP_CACHE_DIR'] ?? null;

        if ($this->isPhar() && \is_string($publishedBase) && $publishedBase !== '') {
            $kernelCacheDir = $this->createKernel()->getCacheDir();
            if (str_starts_with($kernelCacheDir, rtrim($publishedBase, '/') . '/')) {
                return $kernelCacheDir;
            }
        }

        return $runtimeDir . '/var/cache/' . $this->getEnvironment();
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

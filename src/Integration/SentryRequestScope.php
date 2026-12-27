<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Integration;

use Sentry\SentrySdk;

/**
 * @internal
 */
final readonly class SentryRequestScope
{
    public function __construct(public ?object $sentry = null)
    {
    }

    public function begin(): void
    {
        $this->changeScope('pushIsolationScope', 'pushScope');
    }

    public function end(): void
    {
        if (\function_exists('Sentry\endContext')) {
            \Sentry\endContext();
        }

        $this->changeScope('popIsolationScope', 'popScope');
    }

    public function flush(): void
    {
        if (\function_exists('Sentry\flush')) {
            \Sentry\flush();
        }
    }

    public function discardBuffered(): void
    {
        if ($this->sdkHas('getGlobalScope')) {
            $scope = $this->invoke(SentrySdk::getIsolationScope(...));
            $globalScope = $this->invoke(SentrySdk::getGlobalScope(...));
            \assert(\is_object($globalScope));
            $this->invoke(SentrySdk::init(...), $this->invoke([$globalScope, 'getClient']));
            $this->invoke(SentrySdk::startContext(...), $scope);

            return;
        }

        $hub = $this->invoke([SentrySdk::class, 'getCurrentHub']);
        $this->invoke(SentrySdk::init(...));
        $this->invoke([SentrySdk::class, 'setCurrentHub'], $hub);
    }

    private function sdkHas(string $method): bool
    {
        return method_exists(SentrySdk::class, $method);
    }

    private function changeScope(string $isolationScopeMethod, string $hubMethod): void
    {
        if (method_exists(SentrySdk::class, $isolationScopeMethod)) {
            $this->invoke([SentrySdk::class, $isolationScopeMethod]);

            return;
        }

        $this->invoke([$this->invoke([SentrySdk::class, 'getCurrentHub']), $hubMethod]);
    }

    private function invoke(mixed $callable, mixed ...$arguments): mixed
    {
        \assert(\is_callable($callable));

        return $callable(...$arguments);
    }
}

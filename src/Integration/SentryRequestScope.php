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

    private function changeScope(string $isolationScopeMethod, string $hubMethod): void
    {
        if (method_exists(SentrySdk::class, $isolationScopeMethod)) {
            $this->invoke([SentrySdk::class, $isolationScopeMethod]);

            return;
        }

        $this->invoke([$this->invoke([SentrySdk::class, 'getCurrentHub']), $hubMethod]);
    }

    private function invoke(mixed $callable): mixed
    {
        \assert(\is_callable($callable));

        return $callable();
    }
}

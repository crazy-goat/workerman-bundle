<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
use Workerman\Protocols\Http\Response;

final class ZeroDowntimeBootGate implements MiddlewareInterface
{
    public function __construct()
    {
        match (\getenv('WMB_ZDT_BOOT')) {
            'fail' => throw new \RuntimeException('this release cannot boot'),
            'hang' => \sleep(60),
            'slow' => \sleep(4),
            default => null,
        };
    }

    public function __invoke(Request $request, callable $next): Response
    {
        return $next($request);
    }
}

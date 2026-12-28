<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
use Workerman\Protocols\Http\Response;

final readonly class StartFailureMiddleware implements MiddlewareInterface
{
    public function __construct(string $runtimeDir)
    {
        clearstatcache();
        if (is_file($runtimeDir . '/slow')) {
            sleep(30);
        }
        file_put_contents($runtimeDir . '/created', '.', FILE_APPEND);
        if (is_file($runtimeDir . '/broken')) {
            throw new \RuntimeException('Cannot connect to redis://app:topsecret@cache:6379');
        }
    }

    public function __invoke(Request $request, callable $next): Response
    {
        if (str_ends_with($request->path(), '.txt')) {
            return $next($request);
        }

        return new Response(200, [], (string) getmypid());
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Response;

final class ConnectionLimitMiddleware implements MiddlewareInterface
{
    public function __invoke(Request $request, callable $next): Response
    {
        if ($request->get('lose') !== null && $request->connection instanceof TcpConnection) {
            $request->connection->onClose = null;
        }
        if ($request->get('boom') !== null) {
            throw new \RuntimeException('boom');
        }

        return $next($request);
    }
}

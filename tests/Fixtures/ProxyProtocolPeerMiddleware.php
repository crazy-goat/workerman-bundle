<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Fixtures;

use CrazyGoat\WorkermanBundle\Http\Request;
use CrazyGoat\WorkermanBundle\Middleware\MiddlewareInterface;
use Workerman\Protocols\Http\Response;

final class ProxyProtocolPeerMiddleware implements MiddlewareInterface
{
    public function __invoke(Request $request, callable $next): Response
    {
        $context = $request->connection?->context;
        $request->setHeader('x-proxy-peer', $context instanceof \stdClass ? (string) ($context->proxyPeerAddress ?? '') : '');
        $request->setHeader('x-connection-ip', (string) $request->connection?->getRemoteIp());

        return $next($request);
    }
}

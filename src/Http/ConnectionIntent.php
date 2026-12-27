<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http;

use CrazyGoat\WorkermanBundle\Handover\Handover;

final class ConnectionIntent
{
    public static function shouldClose(Request $request): bool
    {
        return Handover::isDraining()
            || $request->protocolVersion() === '1.0'
            || strcasecmp((string) $request->header('Connection', ''), 'close') === 0;
    }
}

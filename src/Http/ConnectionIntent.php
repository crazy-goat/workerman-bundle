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

    /**
     * @internal
     * @param array<int|string, mixed> $headers
     */
    public static function responseAsksToClose(array $headers): bool
    {
        foreach ($headers as $name => $values) {
            if (strcasecmp((string) $name, 'Connection') !== 0) {
                continue;
            }
            foreach ((array) $values as $value) {
                if (is_string($value) && preg_match('/(?:^|,)[ \t]*close[ \t]*(?:,|$)/i', $value) === 1) {
                    return true;
                }
            }
        }

        return false;
    }
}

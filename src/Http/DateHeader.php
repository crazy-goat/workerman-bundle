<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http;

use Workerman\Protocols\Http\Response;

/**
 * @internal
 */
final class DateHeader
{
    private static int $second = 0;

    private static string $value = '';

    public static function addTo(Response $response): void
    {
        foreach (array_keys($response->getHeaders()) as $name) {
            if (strcasecmp((string) $name, 'Date') === 0) {
                return;
            }
        }

        $now = time();
        if ($now !== self::$second) {
            self::$second = $now;
            self::$value = gmdate('D, d M Y H:i:s', $now) . ' GMT';
        }

        $response->header('Date', self::$value);
    }
}

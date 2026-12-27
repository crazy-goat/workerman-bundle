<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Http;

/**
 * @internal
 */
final class AcceptEncoding
{
    /**
     * @return array<string, float>
     */
    public static function qualities(string $header): array
    {
        $qualities = [];
        foreach (explode(',', $header) as $part) {
            $segments = explode(';', $part);
            $token = strtolower(trim($segments[0]));
            if ($token === '') {
                continue;
            }
            $quality = 1.0;
            foreach (array_slice($segments, 1) as $parameter) {
                $parameter = strtolower(trim($parameter));
                if (str_starts_with($parameter, 'q=')) {
                    $quality = (float) substr($parameter, 2);
                }
            }
            $qualities[$token] = max($quality, $qualities[$token] ?? 0.0);
        }

        return $qualities;
    }
}

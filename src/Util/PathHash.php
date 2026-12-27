<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Util;

/**
 * @internal
 */
final class PathHash
{
    private static string $key = '';

    public static function useSecret(mixed $secret): void
    {
        self::$key = \is_string($secret) ? $secret : '';
    }

    public static function of(string $path): string
    {
        return substr(hash_hmac('sha256', "workerman-bundle:path\0" . $path, self::$key), 0, 16);
    }
}

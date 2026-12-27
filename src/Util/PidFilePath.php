<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Util;

/**
 * @internal
 */
final readonly class PidFilePath
{
    private const STATUS_SUFFIXES = ['.status', '.server-status'];

    /**
     * @throws \InvalidArgumentException
     */
    public static function assertUsable(string $pidFile): void
    {
        foreach (self::STATUS_SUFFIXES as $suffix) {
            if (\str_ends_with($pidFile, $suffix)) {
                throw new \InvalidArgumentException(\sprintf(
                    'The "pid_file" option cannot end with "%s", got "%s". A status file has this suffix, so two servers can write to one file. Use a name that ends with ".pid".',
                    $suffix,
                    $pidFile,
                ));
            }
        }
    }
}

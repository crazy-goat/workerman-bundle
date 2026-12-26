<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Util;

/**
 * @see docs/configuration.md#log-file-size
 */
final class LogFileMaxSize
{
    /**
     * @throws \InvalidArgumentException
     */
    public static function fromConfig(mixed $value): ?int
    {
        if ($value === null || (\is_int($value) && $value >= 0)) {
            return $value;
        }

        throw new \InvalidArgumentException(\sprintf(
            'The "log_file_max_size" option must be an integer of at least 0 bytes or null, got %s.',
            \var_export($value, true),
        ));
    }
}

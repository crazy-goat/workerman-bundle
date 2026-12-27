<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Scheduler;

/**
 * @internal
 */
final class ForeignTaskFile
{
    public static function remove(string $path): ?string
    {
        clearstatcache(true, $path);
        $entry = @lstat($path);
        if ($entry === false || ($entry['mode'] & 0170000) !== 0100000 || $entry['uid'] === posix_getuid()) {
            return null;
        }

        $handle = @fopen($path, 'rn');
        if ($handle === false) {
            return 'the file of another user cannot be read. Remove it: ' . $path;
        }

        try {
            if (!flock($handle, LOCK_SH | LOCK_NB)) {
                return 'a process of another user holds the lock of ' . $path;
            }

            return @unlink($path) ? null : 'the file of another user cannot be removed. Remove it: ' . $path;
        } finally {
            fclose($handle);
        }
    }
}

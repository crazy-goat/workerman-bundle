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
        $entry = self::entry($path);
        if ($entry === null || $entry['uid'] === posix_getuid()) {
            return null;
        }

        $handle = @fopen($path, 'rn');
        if ($handle === false) {
            return 'the file of another user cannot be read. Remove it: ' . $path;
        }

        try {
            $held = fstat($handle);
            $entry = self::entry($path);
            if ($held === false || $entry === null || $held['ino'] !== $entry['ino'] || $held['dev'] !== $entry['dev']) {
                return 'the file changed while the scheduler checked it: ' . $path;
            }

            if (!flock($handle, LOCK_SH | LOCK_NB)) {
                return 'a process of another user holds the lock of ' . $path;
            }

            return @unlink($path) ? null : 'the file of another user cannot be removed. Remove it: ' . $path;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return array<int|string, int>|null
     */
    private static function entry(string $path): ?array
    {
        clearstatcache(true, $path);
        $entry = @lstat($path);

        return $entry === false || ($entry['mode'] & 0170000) !== 0100000 ? null : $entry;
    }
}

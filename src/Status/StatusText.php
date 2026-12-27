<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Status;

use CrazyGoat\WorkermanBundle\Util\Wait;
use CrazyGoat\WorkermanBundle\Worker\RootFile;

/**
 * @internal
 */
final class StatusText
{
    public static function awaitAnswers(string $file, int $masterPid, int $timeout): void
    {
        $parser = new StatusParser();
        Wait::until(static function () use ($parser, $file, $masterPid): bool {
            $content = RootFile::access($file, static fn(string $path): string => (string) @file_get_contents($path));
            if (!\is_string($content) || !str_starts_with($content, 'a:')) {
                return true;
            }

            $snapshot = $parser->parse($content, $masterPid);

            return $snapshot !== null && $snapshot['summary']['not_answered'] === 0;
        }, $timeout);
    }

    public static function format(string $content, int $masterPid): string
    {
        $lines = explode("\n", $content);
        unset($lines[0]);
        $text = implode("\n", $lines);

        $snapshot = (new StatusParser())->parse($content, $masterPid);
        if ($snapshot === null || preg_match('/^pid\tmemory  (listening *) (name *) connections/m', $text, $columns) !== 1) {
            return $text;
        }

        foreach ($snapshot['workers'] as $worker) {
            if ($worker['answered']) {
                continue;
            }

            $text .= \sprintf(
                "%d\t%-7s %s %s %-11s %-9s %-7s %-13s N/A    [busy]\n",
                $worker['pid'],
                'N/A',
                str_pad($worker['listen'] ?? 'none', \strlen($columns[1])),
                str_pad($worker['name'], \strlen($columns[2])),
                'N/A',
                'N/A',
                'N/A',
                'N/A',
            );
        }

        return $text;
    }
}

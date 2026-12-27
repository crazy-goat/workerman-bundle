<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Util;

/**
 * @internal
 */
final class PhpOptions
{
    private const WITH_VALUE = ['-d', '-c', '--define', '--php-ini'];

    /**
     * @param list<string> $argv
     * @return list<string>|null
     */
    public static function ofThisProcess(array $argv): ?array
    {
        $commandLine = @file_get_contents('/proc/self/cmdline');
        if (\is_string($commandLine) && $commandLine !== '') {
            return self::fromWords(explode("\0", substr($commandLine, 0, -1)), $argv);
        }

        if (!\function_exists('exec')) {
            return null;
        }

        $lines = [];
        exec('ps -ww -o command= -p ' . (int) getmypid() . ' 2>/dev/null', $lines, $code);

        return $code === 0 && isset($lines[0]) ? self::fromLine($lines[0], $argv) : null;
    }

    /**
     * @param list<string> $words
     * @param list<string> $argv
     * @return list<string>|null
     */
    public static function fromWords(array $words, array $argv): ?array
    {
        $count = \count($argv);
        if ($count === 0 || \count($words) <= $count || \array_slice($words, -$count) !== $argv) {
            return null;
        }

        return self::parse(\array_slice($words, 1, -$count));
    }

    /**
     * @param list<string> $argv
     * @return list<string>|null
     */
    public static function fromLine(string $line, array $argv): ?array
    {
        $tail = ' ' . implode(' ', $argv);
        if (!str_ends_with($line, $tail)) {
            return null;
        }

        $head = substr($line, 0, -\strlen($tail));
        $start = strpos($head, ' -');

        return $start === false ? [] : self::parse(explode(' ', substr($head, $start + 1)));
    }

    /**
     * @param list<string> $words
     * @return list<string>|null
     */
    private static function parse(array $words): ?array
    {
        if (\in_array(end($words), ['-f', '--'], true)) {
            array_pop($words);
        }

        $options = [];
        while ($words !== []) {
            $word = array_shift($words);
            if (\in_array($word, self::WITH_VALUE, true) && $words !== []) {
                $options[] = $word;
                $options[] = array_shift($words);
            } elseif ($word === '-n' || $word === '--no-php-ini' || preg_match('/^-[dc]./', $word) === 1) {
                $options[] = $word;
            } else {
                return null;
            }
        }

        return $options;
    }
}

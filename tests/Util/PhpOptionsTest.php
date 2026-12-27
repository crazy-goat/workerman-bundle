<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Util;

use CrazyGoat\WorkermanBundle\Util\PhpOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhpOptionsTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, list<string>|null}>
     */
    public static function wordsProvider(): iterable
    {
        yield 'no option' => [['php', 'bin/console', 'start'], []];
        yield 'separate values' => [['php', '-n', '-d', 'a=1 2', '-c', '/etc/x.ini', 'bin/console', 'start'], ['-n', '-d', 'a=1 2', '-c', '/etc/x.ini']];
        yield 'joined values' => [['php', '-da=1', '-c/etc', '--no-php-ini', '-f', 'bin/console', 'start'], ['-da=1', '-c/etc', '--no-php-ini']];
        yield 'long names' => [['php', '--define', 'a=1', '--php-ini', 'x', '--', 'bin/console', 'start'], ['--define', 'a=1', '--php-ini', 'x']];
        yield 'unknown option' => [['php', '-z', 'x.so', 'bin/console', 'start'], null];
        yield 'other arguments' => [['php', 'bin/console', 'stop'], null];
        yield 'too short' => [['bin/console', 'start'], null];
    }

    /**
     * @param list<string>      $words
     * @param list<string>|null $expected
     */
    #[DataProvider('wordsProvider')]
    public function testFromWords(array $words, ?array $expected): void
    {
        self::assertSame($expected, PhpOptions::fromWords($words, ['bin/console', 'start']));
    }

    /**
     * @return iterable<string, array{string, list<string>|null}>
     */
    public static function lineProvider(): iterable
    {
        yield 'no option' => ['/opt/my php/bin/php bin/console start', []];
        yield 'options' => ['php -d a=1 -n bin/console start', ['-d', 'a=1', '-n']];
        yield 'a value with a space cannot be split' => ['php -d a=1 2 bin/console start', null];
        yield 'other arguments' => ['php bin/console stop', null];
    }

    /**
     * @param list<string>|null $expected
     */
    #[DataProvider('lineProvider')]
    public function testFromLine(string $line, ?array $expected): void
    {
        self::assertSame($expected, PhpOptions::fromLine($line, ['bin/console', 'start']));
    }

    public function testReadsTheCommandLineOfThisProcess(): void
    {
        $argv = $_SERVER['argv'];
        self::assertIsArray($argv);

        self::assertNull(PhpOptions::ofThisProcess(['not', 'the', 'arguments', 'of', 'this', 'run']));
        self::assertNotNull(PhpOptions::ofThisProcess(array_values(array_filter($argv, \is_string(...)))));
    }
}

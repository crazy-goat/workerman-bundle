<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Docs;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class ExceptionsDocTest extends TestCase
{
    private const PAGE = 'docs/exceptions.md';

    private const NAMESPACE = 'CrazyGoat\\WorkermanBundle\\Exception\\';

    /**
     * @return iterable<string, array{string}>
     */
    public static function typeProvider(): iterable
    {
        foreach (glob(DocsHelper::rootDir() . '/src/Exception/*.php') ?: [] as $file) {
            $name = basename($file, '.php');

            yield $name => [$name];
        }
    }

    #[DataProvider('typeProvider')]
    public function testTypeHasATableRow(string $name): void
    {
        self::assertSame(
            1,
            preg_match_all('/^\| `' . $name . '` \|/m', DocsHelper::read(self::PAGE)),
            sprintf('%s needs exactly one table row for %s.', self::PAGE, $name),
        );
    }

    #[DataProvider('typeProvider')]
    public function testOnlyInternalTypesAreMarkedInternal(string $name): void
    {
        $type = self::NAMESPACE . $name;
        self::assertTrue(class_exists($type) || interface_exists($type));
        $class = new \ReflectionClass($type);
        preg_match('/^\| `' . $name . '` \|.*$/m', DocsHelper::read(self::PAGE), $row);

        self::assertSame(
            str_contains((string) $class->getDocComment(), '@internal'),
            str_contains($row[0] ?? '', '**Internal.**'),
        );
    }

    public function testThePageNamesOnlyExistingTypes(): void
    {
        preg_match_all('/\\\\?\b[A-Za-z_][A-Za-z0-9_\\\\]*(?:Exception|ExceptionInterface)\b/', DocsHelper::read(self::PAGE), $matches);
        self::assertNotEmpty($matches[0]);

        foreach (array_diff(array_unique($matches[0]), [rtrim(self::NAMESPACE, '\\')]) as $name) {
            $class = str_contains($name, '\\') ? ltrim($name, '\\') : self::NAMESPACE . $name;

            self::assertTrue(
                class_exists($class) || interface_exists($class),
                sprintf('%s names %s, which does not exist.', self::PAGE, $name),
            );
        }
    }

    public function testTypesStandUnderTheirBaseType(): void
    {
        $sections = preg_split('/^## /m', DocsHelper::read(self::PAGE)) ?: [];
        $checked = 0;

        foreach ($sections as $section) {
            if (preg_match('/^[^\n]*\(`(\w+)`\)\n/', $section, $heading) !== 1) {
                continue;
            }

            preg_match_all('/^\| `(\w+)` \|/m', $section, $rows);
            self::assertNotEmpty($rows[1]);

            foreach ($rows[1] as $name) {
                self::assertTrue(
                    is_subclass_of(self::NAMESPACE . $name, self::NAMESPACE . $heading[1]),
                    sprintf('%s lists %s under %s.', self::PAGE, $name, $heading[1]),
                );
                ++$checked;
            }
        }

        self::assertGreaterThan(0, $checked);
    }
}

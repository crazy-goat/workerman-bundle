<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Docs;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class DocsIndexTest extends TestCase
{
    private const INDEX = 'docs/README.md';

    private const GITHUB_DOCS = 'https://github.com/crazy-goat/workerman-bundle/blob/master/docs/';

    /**
     * @return iterable<string, array{string}>
     */
    public static function pageProvider(): iterable
    {
        foreach (glob(DocsHelper::rootDir() . '/docs/*.md') ?: [] as $file) {
            $name = basename($file);

            yield $name => [$name];
        }
    }

    #[DataProvider('pageProvider')]
    public function testPageIsInTheIndex(string $name): void
    {
        self::assertMatchesRegularExpression(
            '~^- \[[^\]]+\]\((?:' . preg_quote(self::GITHUB_DOCS, '~') . ')?' . preg_quote($name, '~') . '\)~m',
            DocsHelper::read(self::INDEX),
            sprintf('%s needs a list entry for %s.', self::INDEX, $name),
        );
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test\Phar;

use CrazyGoat\WorkermanBundle\Phar\ExcludePattern;
use CrazyGoat\WorkermanBundle\Phar\PharFileFilter;
use PHPUnit\Framework\TestCase;

final class PharFileFilterTest extends TestCase
{
    private const PROJECT_DIR = '/project';

    /**
     * @param ExcludePattern[] $excludePatterns
     * @param string[]         $excludeFiles
     */
    private function filter(
        bool $includeTests = false,
        array $excludePatterns = [],
        array $excludeFiles = [],
    ): PharFileFilter {
        return new PharFileFilter(self::PROJECT_DIR, $includeTests, $excludePatterns, $excludeFiles);
    }

    private function file(string $relativePath): \SplFileInfo
    {
        return new \SplFileInfo(self::PROJECT_DIR . '/' . $relativePath);
    }

    public function testIncludesTestsWhenIncludeTestsIsTrue(): void
    {
        $filter = $this->filter(includeTests: true);

        self::assertTrue($filter->shouldInclude($this->file('tests/Unit/FooTest.php')));
    }

    public function testExcludesTestsWhenIncludeTestsIsFalse(): void
    {
        $filter = $this->filter(includeTests: false);

        self::assertFalse($filter->shouldInclude($this->file('tests/Unit/FooTest.php')));
        self::assertTrue($filter->shouldInclude($this->file('src/App.php')));
    }

    public function testFolderExcludeDropsNestedFilesButKeepsPrefixSibling(): void
    {
        $filter = $this->filter(excludeFiles: ['dir']);

        self::assertFalse($filter->shouldInclude($this->file('dir/x.php')));
        self::assertFalse($filter->shouldInclude($this->file('dir/nested/y.php')));
        self::assertTrue($filter->shouldInclude($this->file('dir2/x.php')));
        self::assertTrue($filter->shouldInclude($this->file('src/x.php')));
    }

    public function testBlankAndZeroExcludeFilesAreIgnored(): void
    {
        $filter = $this->filter(excludeFiles: ['', '0']);

        self::assertTrue($filter->shouldInclude($this->file('0')));
        self::assertTrue($filter->shouldInclude($this->file('0/nested.php')));
        self::assertTrue($filter->shouldInclude($this->file('src/App.php')));
    }

    public function testProjectDirectoryItselfIsExcluded(): void
    {
        $filter = $this->filter();

        self::assertFalse($filter->shouldInclude(new \SplFileInfo(self::PROJECT_DIR)));
    }

    public function testCustomExcludePatternIsApplied(): void
    {
        $filter = $this->filter(excludePatterns: [new ExcludePattern('#src/skip-#')]);

        self::assertFalse($filter->shouldInclude($this->file('src/skip-me.php')));
        self::assertTrue($filter->shouldInclude($this->file('src/keep.php')));
    }
}

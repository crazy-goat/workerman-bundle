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

    /**
     * @return iterable<string, array{string}>
     */
    public static function alwaysExcludedPaths(): iterable
    {
        yield 'env file' => ['.env'];
        yield 'local env file' => ['.env.local'];
        yield 'var' => ['var/log/app.log'];
        yield 'build' => ['build/app.phar'];
        yield 'docs' => ['docs/index.md'];
        yield 'git' => ['.git/config'];
        yield 'github' => ['.github/workflows/ci.yaml'];
        yield 'archive in the root' => ['app.phar'];
        yield 'nested env file' => ['config/.env'];
        yield 'nested local env file' => ['vendor/acme/lib/.env.local'];
        yield 'file in a nested env directory' => ['config/.env.d/secret'];
        yield 'nested git directory' => ['vendor/acme/lib/.git/config'];
        yield 'nested git file of a submodule' => ['vendor/acme/lib/.git'];
        yield 'git file of a linked worktree' => ['.git'];
        yield 'tool config' => ['rector.php'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('alwaysExcludedPaths')]
    public function testIncludeTestsKeepsTheOtherExclusions(string $path): void
    {
        self::assertFalse($this->filter(includeTests: true)->shouldInclude($this->file($path)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function similarNestedPaths(): iterable
    {
        yield 'docs of a package' => ['vendor/acme/lib/docs/index.php'];
        yield 'var of a package' => ['vendor/acme/lib/var/data'];
        yield 'github of a package' => ['vendor/acme/lib/.github/workflows/ci.yaml'];
        yield 'envrc' => ['vendor/acme/lib/.envrc'];
        yield 'env in a longer name' => ['config/app.env'];
        yield 'gitignore' => ['vendor/acme/lib/.gitignore'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('similarNestedPaths')]
    public function testKeepsNestedPathsThatOnlyLookLikeExcludedOnes(string $path): void
    {
        self::assertTrue($this->filter()->shouldInclude($this->file($path)));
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

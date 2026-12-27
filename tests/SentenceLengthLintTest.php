<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class SentenceLengthLintTest extends LintScriptTestCase
{
    protected function getScriptName(): string
    {
        return 'check-sentence-length.php';
    }

    protected function getSandboxPrefix(): string
    {
        return 'check-sentence-length-test-';
    }

    public function testTheRealTreeNeverFails(): void
    {
        $result = $this->runScript([], []);

        self::assertSame(0, $result['code'], $result['err']);
        self::assertSame('', $result['err']);
    }

    public function testALongSentenceIsAWarningWithItsPlace(): void
    {
        $this->writePage('docs/page.md', "# Title\n\nShort one. " . $this->words(20) . "\n" . $this->words(6) . ".\n");

        $result = $this->check();

        self::assertSame(0, $result['code'], $result['err']);
        self::assertStringContainsString('WARNING — 1 sentence(s) over 25 words', $result['out']);
        self::assertStringContainsString('docs/page.md:3 (26 words)', $result['out']);
    }

    public function testTheLimitItselfIsAllowed(): void
    {
        $this->writePage('README.md', $this->words(25) . ". Next.\n");

        self::assertStringContainsString('OK — no sentence over 25 words', $this->check()['out']);
    }

    public function testListItemsAreSeparateSentences(): void
    {
        $this->writePage('README.md', '- ' . $this->words(20) . "\n- " . $this->words(20) . "\n");

        self::assertStringContainsString('OK', $this->check()['out']);
    }

    public function testCodeTablesHeadingsCommentsAndLinkTargetsAreSkipped(): void
    {
        $long = $this->words(30);
        $this->writePage('README.md', implode("\n\n", [
            "```text\n{$long}\n```",
            "> ~~~\n> {$long}\n> ~~~",
            "| {$long} |",
            "## {$long}",
            "<!--\n{$long}\n-->",
            'See [the page](' . str_repeat('a-b/', 30) . ') and `' . $long . '`.',
        ]) . "\n");

        self::assertStringContainsString('OK', $this->check()['out']);
    }

    public function testContributorPagesAndChangelogAreNotChecked(): void
    {
        foreach (['CHANGELOG.md', 'UPGRADE.md', 'docs/workflow.md', 'docs/release-workflow.md', 'docs/helpers/faq.md'] as $page) {
            $this->writePage($page, $this->words(30) . ".\n");
        }

        self::assertStringContainsString('OK', $this->check()['out']);
    }

    public function testOnlyTheWorstPlacesArePrintedWithoutAll(): void
    {
        $this->writePage('README.md', str_repeat($this->words(30) . ".\n\n", 12));

        self::assertSame(10, substr_count($this->check()['out'], '(30 words)'));
        self::assertSame(12, substr_count($this->check(['--all'])['out'], '(30 words)'));
    }

    public function testUsageErrors(): void
    {
        self::assertSame(0, $this->runScript([], ['--help'])['code']);
        self::assertSame(2, $this->runScript([], ['--nope'])['code']);
        self::assertSame(2, $this->runScript([], ['--root=' . $this->sandbox . '/missing'])['code']);
    }

    /**
     * @param list<string> $args
     * @return array{code: int, out: string, err: string}
     */
    private function check(array $args = []): array
    {
        return $this->runScript([], ['--root=' . $this->sandbox . '/tree', ...$args]);
    }

    private function words(int $count): string
    {
        return implode(' ', array_fill(0, $count, 'word'));
    }

    private function writePage(string $path, string $content): void
    {
        $file = $this->sandbox . '/tree/' . $path;

        if (!is_dir(\dirname($file))) {
            self::assertTrue(mkdir(\dirname($file), 0o775, true));
        }

        file_put_contents($file, $content);
    }
}

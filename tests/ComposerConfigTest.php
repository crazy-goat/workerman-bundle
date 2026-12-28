<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class ComposerConfigTest extends TestCase
{
    private const COMPOSER_JSON = __DIR__ . '/../composer.json';

    /** @var array<string, mixed> */
    private array $composerConfig;

    protected function setUp(): void
    {
        $content = file_get_contents(self::COMPOSER_JSON);
        if ($content === false) {
            self::fail('Cannot read composer.json');
        }

        $config = json_decode($content, true);
        if ($config === null) {
            self::fail('composer.json is not valid JSON');
        }

        $this->composerConfig = $config;
    }

    public function testTheSerialTestScriptWaitsForAllTestPorts(): void
    {
        $commands = $this->composerConfig['scripts']['test:serial'] ?? null;

        self::assertIsArray($commands);
        self::assertContains('php bin/wait-for-test-ports.php', $commands);
        self::assertNotContains('php bin/wait-for-ports.php 8888 9999 9991', $commands);
    }

    public function testTheTestScriptsUseTheParallelRunner(): void
    {
        self::assertSame(['php bin/test-parallel.php'], $this->composerConfig['scripts']['test'] ?? null);
        self::assertSame(['php bin/test-parallel.php --without-e2e'], $this->composerConfig['scripts']['test:no-e2e'] ?? null);
        self::assertSame(['php bin/test-parallel.php --coverage'], $this->composerConfig['scripts']['test:coverage'] ?? null);
    }

    public function testAbandonedPackagesReportedNotIgnored(): void
    {
        self::assertArrayHasKey('config', $this->composerConfig);
        self::assertArrayHasKey('audit', $this->composerConfig['config']);
        self::assertArrayHasKey('abandoned', $this->composerConfig['config']['audit']);
        self::assertSame('report', $this->composerConfig['config']['audit']['abandoned']);
    }

    public function testAbandonedConfigIsValidValue(): void
    {
        $currentValue = $this->composerConfig['config']['audit']['abandoned'];

        self::assertContains(
            $currentValue,
            ['report', 'fail'],
            sprintf('abandoned config must be "report" or "fail", got: %s', $currentValue),
        );
    }

    public function testBlockInsecureEnabled(): void
    {
        self::assertArrayHasKey('config', $this->composerConfig);
        self::assertArrayHasKey('audit', $this->composerConfig['config']);
        self::assertArrayHasKey('block-insecure', $this->composerConfig['config']['audit']);
        self::assertTrue(
            $this->composerConfig['config']['audit']['block-insecure'],
            'block-insecure must be true to prevent installing packages with known vulnerabilities',
        );
    }

    public function testAuditIgnoreIsConfigured(): void
    {
        self::assertArrayHasKey('config', $this->composerConfig);
        self::assertArrayHasKey('audit', $this->composerConfig['config']);
        self::assertArrayHasKey('ignore', $this->composerConfig['config']['audit']);
        self::assertIsArray($this->composerConfig['config']['audit']['ignore']);
    }

    public function testAuditIgnoreListIsEmpty(): void
    {
        self::assertArrayHasKey('config', $this->composerConfig);
        self::assertArrayHasKey('audit', $this->composerConfig['config']);
        self::assertArrayHasKey('ignore', $this->composerConfig['config']['audit']);

        $ignore = $this->composerConfig['config']['audit']['ignore'];
        self::assertIsArray($ignore);
        self::assertSame(
            [],
            $ignore,
            'audit.ignore must be empty. Suppressed advisories shadow real risk '
            . 'and hide vulnerabilities in non-dev dependencies. See '
            . 'docs/security.md "Composer Audit Advisory Suppression Policy".',
        );
    }

    public function testComposerAuditNoDevIsClean(): void
    {
        $output = $this->runComposerAuditNoDev();

        $decoded = \json_decode($output, true);
        self::assertIsArray($decoded, 'composer audit --format=json --no-dev must produce valid JSON');
        self::assertArrayHasKey('advisories', $decoded);

        $advisories = $decoded['advisories'];
        self::assertIsArray($advisories, 'advisories must be an array');
        self::assertSame(
            [],
            $advisories,
            'composer audit --no-dev must report zero advisories. '
            . 'Vulnerabilities in production dependencies must be fixed, not suppressed.',
        );
    }

    private function runComposerAuditNoDev(): string
    {
        $projectDir = \realpath(__DIR__ . '/..');
        if ($projectDir === false) {
            self::fail('Cannot determine project root directory.');
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = \proc_open(
            'composer audit --format=json --no-dev',
            $descriptors,
            $pipes,
            $projectDir,
        );

        if (!\is_resource($proc)) {
            self::fail('Failed to start composer audit --no-dev');
        }

        \fclose($pipes[0]);
        $stdout = \stream_get_contents($pipes[1]);
        \fclose($pipes[1]);
        $stderr = \stream_get_contents($pipes[2]);
        \fclose($pipes[2]);

        $exitCode = \proc_close($proc);

        $stdout = \is_string($stdout) ? $stdout : '';
        $stderr = \is_string($stderr) ? $stderr : '';

        if ($exitCode !== 0 && $exitCode !== 1) {
            self::fail(\sprintf(
                "composer audit --no-dev failed unexpectedly (exit code %d):\nstdout: %s\nstderr: %s",
                $exitCode,
                $stdout,
                $stderr,
            ));
        }

        if ($stdout === '') {
            self::fail(\sprintf(
                "composer audit --no-dev produced no output (exit code %d):\nstderr: %s",
                $exitCode,
                $stderr,
            ));
        }

        return $stdout;
    }

    public function testBenchScriptDisablesXdebug(): void
    {
        self::assertArrayHasKey('scripts', $this->composerConfig);
        self::assertArrayHasKey('bench', $this->composerConfig['scripts']);
        self::assertIsArray($this->composerConfig['scripts']['bench']);

        $found = false;
        foreach ($this->composerConfig['scripts']['bench'] as $command) {
            self::assertIsString($command);
            if (str_contains($command, 'phpbench')) {
                $found = true;
                self::assertStringContainsString(
                    'XDEBUG_MODE=off',
                    $command,
                    'The bench command must run with XDEBUG_MODE=off so microbenchmark numbers are stable',
                );
            }
        }
        self::assertTrue($found, 'The bench script must invoke phpbench');
    }

    public function testDescriptionMentionsMajorCapabilities(): void
    {
        self::assertArrayHasKey('description', $this->composerConfig);

        $description = $this->composerConfig['description'];
        self::assertIsString($description);

        $requiredTerms = ['workerman', 'symfony', 'bundle', 'http', 'long-running'];
        foreach ($requiredTerms as $term) {
            self::assertStringContainsStringIgnoringCase(
                $term,
                $description,
                sprintf('Description must mention "%s"', $term),
            );
        }
    }

    public function testKeywordsContainRequiredTerms(): void
    {
        self::assertArrayHasKey('keywords', $this->composerConfig);
        self::assertIsArray($this->composerConfig['keywords']);

        $keywords = $this->composerConfig['keywords'];
        $requiredKeywords = ['workerman', 'symfony', 'bundle', 'http server', 'long-running', 'scheduler', 'supervisor', 'phar', 'event loop'];

        foreach ($requiredKeywords as $keyword) {
            self::assertContains(
                $keyword,
                $keywords,
                sprintf('keywords must contain "%s"', $keyword),
            );
        }
    }
}

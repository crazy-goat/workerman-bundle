<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\TestCase;

final class CoverageCiGateTest extends TestCase
{
    public function testCiWorkflowRunsCoverageAndThresholdCheck(): void
    {
        $workflow = self::readWorkflow();

        self::assertStringContainsString('coverage: pcov', $workflow);
        self::assertStringContainsString('composer test:coverage', $workflow);
        self::assertStringContainsString('composer coverage:check', $workflow);
    }

    public function testTestsJobRequiresLiveServer(): void
    {
        $workflow = self::readWorkflow();

        self::assertMatchesRegularExpression(
            '/- name: Run tests with coverage(?:(?!- name:).)*WORKERMAN_REQUIRE_LIVE_SERVER: \'1\'/s',
            $workflow,
            'The tests job must set WORKERMAN_REQUIRE_LIVE_SERVER=1 so live-server skips fail',
        );
    }

    public function testCoverageGateRunsOnceOnAllCoverageParts(): void
    {
        $workflow = self::readWorkflow();

        self::assertSame(
            1,
            substr_count($workflow, 'run: composer coverage:check'),
            'The coverage gate must be invoked exactly once (single designated matrix leg)',
        );
        self::assertStringContainsString('test "$(find var/coverage-parts -name coverage.cov | wc -l)" -eq 3', $workflow);
        self::assertStringContainsString('php bin/test-parallel.php --merge-coverage=var/coverage-parts', $workflow);
        self::assertMatchesRegularExpression('/^    needs: \[[^\]]*\btests, coverage\b/m', $workflow, 'ci-ok must require the coverage job');
    }

    public function testCoverageReportUploadRunsEvenWhenGateFails(): void
    {
        $workflow = self::readWorkflow();

        self::assertMatchesRegularExpression(
            '/- name: Upload coverage report(?:(?!- name:).)*if: always\(\)/s',
            $workflow,
            'The coverage report artifact must still upload when the gate fails (if: always())',
        );
    }

    public function testEachCoverageLegUploadsItsPart(): void
    {
        self::assertMatchesRegularExpression(
            '/- name: Upload coverage part(?:(?!- name:).)*path: var\/coverage\.cov\n\s+if-no-files-found: error/s',
            self::readWorkflow(),
        );
    }

    public function testThresholdIsDefinedOnlyInComposerScript(): void
    {
        $workflow = self::readWorkflow();

        self::assertStringNotContainsString(
            'bin/check-coverage.php',
            $workflow,
            'CI must not invoke check-coverage.php directly — the threshold is defined once in composer.json',
        );
    }

    public function testComposerCoverageCheckDefinesNonZeroThreshold(): void
    {
        $composerFile = __DIR__ . '/../composer.json';
        self::assertFileIsReadable($composerFile);

        $composer = json_decode((string) file_get_contents($composerFile), true);
        self::assertIsArray($composer);

        $scripts = $composer['scripts']['coverage:check'] ?? null;
        self::assertIsArray($scripts);
        self::assertCount(1, $scripts, 'coverage:check must be a single command so the threshold lives in one place');

        $matched = preg_match(
            '/check-coverage\.php\s+\S+\s+(?<threshold>\d+(?:\.\d+)?)/',
            (string) reset($scripts),
            $matches,
        );
        self::assertSame(1, $matched, 'coverage:check must pass an explicit threshold to check-coverage.php');
        self::assertGreaterThan(
            0.0,
            (float) $matches['threshold'],
            'The coverage gate threshold must be non-zero so the gate can actually fail',
        );
    }

    public function testCoverageScriptExistsAndIsExecutable(): void
    {
        $script = __DIR__ . '/../bin/check-coverage.php';
        self::assertFileIsReadable($script);
        $scriptContents = file_get_contents($script);
        self::assertIsString($scriptContents);
        self::assertStringContainsString('simplexml_load_file', $scriptContents);
    }

    private function readWorkflow(): string
    {
        $workflowFile = __DIR__ . '/../.github/workflows/tests.yaml';
        self::assertFileIsReadable($workflowFile);

        $workflow = file_get_contents($workflowFile);
        self::assertIsString($workflow);

        return $workflow;
    }
}

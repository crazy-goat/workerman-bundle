<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class GithubWorkflowsTest extends TestCase
{
    private const WORKFLOW_FILE = __DIR__ . '/../.github/workflows/tests.yaml';

    private string $workflowContent;

    protected function setUp(): void
    {
        self::assertFileExists(self::WORKFLOW_FILE);

        $content = file_get_contents(self::WORKFLOW_FILE);
        self::assertNotFalse($content);

        $this->workflowContent = $content;
    }

    public function testLintJobPinsPhpVersion(): void
    {
        $this->assertStringContainsString(
            "php-version: '8.2'",
            $this->workflowContent,
            'Lint job must pin PHP version to 8.2 for deterministic lint results',
        );
    }

    public function testLintJobSpecifiesComposerVersion(): void
    {
        $this->assertStringContainsString(
            'tools: composer:v2',
            $this->workflowContent,
            'Lint job must specify tools: composer:v2 for deterministic composer behavior',
        );
    }

    public function testLintAndBenchmarkInstallLockedDependencies(): void
    {
        foreach (['lint', 'benchmark'] as $job) {
            $content = $this->jobContent($job);
            $this->assertSame(1, substr_count($content, 'run: composer install --no-interaction --prefer-dist'));
            $this->assertStringNotContainsString('composer update', $content);
            $this->assertStringNotContainsString('sed -i', $content);
            $this->assertMatchesRegularExpression(
                '/run: composer install --no-interaction --prefer-dist.*run: (?:bin\/lint\.sh|composer bench)\b/s',
                $content,
                'Locked dependencies must be installed before running tools',
            );
        }
    }

    public function testTestsJobResolvesFreshDependenciesAfterMatrixRewrite(): void
    {
        foreach (['tests'] as $job) {
            $content = $this->jobContent($job);
            $this->assertSame(1, substr_count($content, "run: composer update --no-interaction --prefer-dist\n"));
            $this->assertStringNotContainsString('composer install', $content);
            $this->assertMatchesRegularExpression(
                '/export SYMFONY_VERSION=.*sed -i[^\n]+composer\.json.*run: composer update --no-interaction --prefer-dist\n.*run: composer test(?:\:coverage)? --/s',
                $content,
                'Each matrix job must rewrite constraints, fully update dependencies, then run tests',
            );
        }
    }

    private function jobContent(string $job): string
    {
        $matched = preg_match(
            '/^  ' . preg_quote($job, '/') . ':\n.*?(?=^  [\\w-]+:\n|\z)/ms',
            $this->workflowContent,
            $matches,
        );
        $this->assertSame(1, $matched, 'Workflow job must exist: ' . $job);

        return $matches[0];
    }

    public function testTestsJobUsesMatrixPhpVersion(): void
    {
        $this->assertStringContainsString(
            'php-version: ${{ matrix.php-version }}',
            $this->workflowContent,
            'Tests job must use the matrix php-version variable',
        );
    }

    public function testASupersededRunIsCancelledInsteadOfFinishing(): void
    {
        $this->assertMatchesRegularExpression(
            '/^concurrency:\n  group: .+\n  cancel-in-progress: \${{ github\.event_name == \'pull_request\' }}$/m',
            $this->workflowContent,
            'Overlapping runs on one pull request must cancel the older one',
        );

        $this->assertMatchesRegularExpression(
            '/^  group: \${{ github\.workflow }}-\${{ github\.event\.pull_request\.number \|\| github\.sha }}$/m',
            $this->workflowContent,
            'The group must be per pull request (or per commit), or one PR would cancel another PR run',
        );
    }

    public function testWorkflowRunsOnMasterPushScheduleAndDispatch(): void
    {
        $this->assertMatchesRegularExpression(
            '/^on:\n  pull_request:\n  push:\n    branches: \[master\]/m',
            $this->workflowContent,
            'The workflow must run on pull requests and on every push to master',
        );

        $this->assertMatchesRegularExpression(
            '/^  schedule:\n    - cron: \'((0?[1-9])|([1-5][0-9])) \d+ \* \* \d+/m',
            $this->workflowContent,
            'A weekly scheduled run must exist, at a quiet minute not on the top of the hour',
        );

        $this->assertStringContainsString(
            '  workflow_dispatch:',
            $this->workflowContent,
            'Maintainers must be able to start a run manually via workflow_dispatch',
        );
    }

    public function testCodeJobsAreGatedOnTheChangesJob(): void
    {
        foreach (['lint', 'tests', 'tests-root-permissions', 'benchmark'] as $job) {
            $this->assertStringContainsString(
                "if: needs.changes.outputs.code == 'true'",
                $this->jobContent($job),
                $job . ' must be skipped when only documentation changed',
            );
        }

        $this->assertMatchesRegularExpression(
            '/^  tests:\n    name: Tests [^\n]+\n    runs-on: ubuntu-latest\n    needs: \[changes, lint\]\n/m',
            $this->workflowContent,
            'The tests matrix must wait for the changes and lint jobs',
        );
    }

    public function testLintJobRunsOnlyTheLintScriptWithPinnedTools(): void
    {
        $content = $this->jobContent('lint');

        $this->assertSame(1, substr_count($content, 'run: bin/lint.sh'));
        $this->assertStringNotContainsString('composer lint', $content);
        $this->assertStringContainsString('shellcheck/releases/download/v0.11.0/', $content);
        $this->assertStringContainsString('hadolint/releases/download/v2.12.0/', $content);
        $this->assertMatchesRegularExpression(
            '/^env:\n  COMPOSER_AUTH: /m',
            $this->workflowContent,
            'COMPOSER_AUTH must be set at workflow level so every composer call is authenticated',
        );
    }

    public function testDocsOnlyChangeSkipsHeavyJobsButKeepsCiOk(): void
    {
        $this->assertMatchesRegularExpression(
            '/^  changes:\n    name: Changes\n    uses: crazy-goat\/\.github\/\.github\/workflows\/changes\.yml@main\n    with:\n.*?docs-regex: /ms',
            $this->workflowContent,
        );
        $this->assertMatchesRegularExpression(
            '/^  docs:\n    name: Docs\n    uses: crazy-goat\/\.github\/\.github\/workflows\/docs-check\.yml@main$/m',
            $this->workflowContent,
        );

        $ciOk = $this->jobContent('ci-ok');
        $this->assertStringContainsString('if: always()', $ciOk);
        $this->assertStringContainsString('needs: [changes, docs, lint, tests, coverage, tests-root-permissions, phar-e2e, docker]', $ciOk);
        $this->assertStringContainsString('if [ "$CODE" = "true" ]', $ciOk);
    }

    public function testRootOnlyTestsHaveANameThatTheCiFilterSelects(): void
    {
        $workflow = (string) file_get_contents(dirname(__DIR__) . '/.github/workflows/tests.yaml');
        $unselected = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if (!str_ends_with($file->getFilename(), 'Test.php')) {
                continue;
            }
            foreach ($this->rootOnlyTests((string) file_get_contents($file->getPathname())) as $name) {
                if (!str_starts_with($name, 'testRoot') && !str_contains($workflow, $name)) {
                    $unselected[] = $file->getFilename() . '::' . $name;
                }
            }
        }

        self::assertSame([], $unselected, 'CI runs these root-only tests only if their names start with "testRoot".');
    }

    /**
     * @return list<string>
     */
    private function rootOnlyTests(string $source): array
    {
        $parts = (array) preg_split('/^    (?:public|protected|private)(?: static)? function (\w+)/m', $source, -1, \PREG_SPLIT_DELIM_CAPTURE);
        $bodies = [];
        $counter = \count($parts);
        for ($index = 1; $index + 1 < $counter; $index += 2) {
            $bodies[(string) $parts[$index]] = (string) $parts[$index + 1];
        }
        $guards = array_keys(array_filter($bodies, static fn(string $body): bool => preg_match('/get(?:e)?uid\(\) !== 0/', $body) === 1 && str_contains($body, 'markTestSkipped')));
        $calls = $guards === [] ? null : '/(?:->|::)(?:' . implode('|', $guards) . ')\(/';

        return array_values(array_filter(array_keys($bodies), static fn(string $name): bool => str_starts_with($name, 'test')
            && (\in_array($name, $guards, true) || \in_array('setUp', $guards, true) || ($calls !== null && preg_match($calls, $bodies[$name]) === 1))));
    }

    public function testRootOnlyPermissionTestsRunAsRootAndGateCi(): void
    {
        $content = $this->jobContent('tests-root-permissions');

        $this->assertStringContainsString(
            'sudo "$php_bin" vendor/bin/phpunit',
            $content,
            'The root-only permission tests must execute through sudo',
        );
        $this->assertStringContainsString(
            "--filter='testRoot' tests/Worker/SslContextTest.php",
            $content,
            'The root-only job must run the TLS file permission tests',
        );
        $this->assertStringContainsString(
            'Skipped: [1-9]',
            $content,
            'The root-only job must fail when its tests skip instead of passing silently',
        );

        $this->assertStringContainsString(
            'needs: [changes, docs, lint, tests, coverage, tests-root-permissions, phar-e2e, docker]',
            $this->jobContent('ci-ok'),
            'The ci-ok aggregator must require the root-only permission job',
        );
    }

    public function testPharE2eJobBuildsABootsThePharAndGatesCiOk(): void
    {
        $content = $this->jobContent('phar-e2e');

        $this->assertStringContainsString('run: composer test:build:phar', $content);
        $this->assertStringContainsString('ini-values: phar.readonly=0', $content);
        $this->assertStringContainsString(
            'needs: [changes, docs, lint, tests, coverage, tests-root-permissions, phar-e2e, docker]',
            $this->jobContent('ci-ok'),
            'The ci-ok aggregator must require the PHAR E2E job',
        );
    }

    public function testDockerJobBuildsTheImageRunsALinkedWorktreeAndGatesCiOk(): void
    {
        $content = $this->jobContent('docker');

        $this->assertStringContainsString('--build-arg APP_GID=20', $content);
        $this->assertStringContainsString('git worktree add', $content);
        $this->assertStringContainsString('bin/docker-test-worktree "$worktree"', $content);
        $this->assertStringContainsString(', docker]', $this->jobContent('ci-ok'));
    }

    public function testOneTestLegInstallsTheLowestWorkerman(): void
    {
        $content = $this->jobContent('tests');

        $this->assertStringContainsString('workerman: lowest', $content);
        $this->assertStringContainsString('--prefer-lowest workerman/workerman', $content);
    }

    public function testSelectedLegsRunTheEndToEndTests(): void
    {
        $content = $this->jobContent('tests');
        preg_match_all(
            "/- php-version: '([^']+)'\n            symfony-version: '([^']+)'\n(?:            workerman: (lowest)\n)?            e2e: true\n(?:            shard: (\d+\/\d+)\n)?/",
            $content,
            $legs,
            \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL,
        );
        $shards = [];
        foreach ($legs as $leg) {
            $shards[trim($leg[1] . ' ' . $leg[2] . ' ' . $leg[3])][] = $leg[4] ?? '';
        }

        $this->assertSame([
            '8.2 6.4.*' => ['1/3', '2/3', '3/3'],
            '8.2 6.4.* lowest' => ['1/2', '2/2'],
            '8.4 7.4.*' => ['1/2', '2/2'],
            '8.5 8.1.*' => ['1/2', '2/2'],
        ], $shards);
        $all = "matrix.e2e || github.event_name == 'schedule' || github.event_name == 'workflow_dispatch'";
        $this->assertStringContainsString("- name: Run tests without the end-to-end tests\n        if: \${{ !({$all}) }}\n", $content);
        $this->assertStringContainsString("run: composer test:no-e2e\n", $content);
        $this->assertStringContainsString("- name: Run tests\n        if: ({$all}) && !matrix.coverage\n", $content);
        $this->assertStringContainsString("- name: Run tests with coverage\n        if: matrix.coverage\n", $content);
        $this->assertSame(3, substr_count($content, "/3\n            coverage: true\n"));
        $this->assertSame(3, substr_count($content, "            coverage: true\n"));
        $this->assertSame(3, substr_count($content, "WORKERMAN_REQUIRE_LIVE_SERVER: '1'"));
    }

    public function testEveryEndToEndTestIsInTheGroupThatSomeLegsSkip(): void
    {
        $missing = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if (str_ends_with($file->getFilename(), 'E2ETest.php')
                && preg_match("/^#\[Group\('e2e'\)\]$/m", (string) file_get_contents($file->getPathname())) !== 1) {
                $missing[] = $file->getFilename();
            }
        }

        self::assertSame([], $missing, "Add #[Group('e2e')] to these classes.");
    }

    public function testScheduledRunFailureOpensAnIssue(): void
    {
        $this->assertMatchesRegularExpression(
            '/^      - name: Open issue on scheduled failure\n        if: failure\(\) && github\.event_name == \'schedule\'/m',
            $this->workflowContent,
            'A failing scheduled run must produce a visible signal: an issue',
        );

        $this->assertMatchesRegularExpression(
            '/^    permissions:\n      contents: read\n      issues: write$/m',
            $this->workflowContent,
            'The ci-ok job must hold issues: write for the issue opener',
        );

        $this->assertStringContainsString(
            'marker="Scheduled CI run failed"',
            $this->workflowContent,
            'The issue opener must deduplicate open issues by a title marker',
        );
    }

    public function testMatrixRewriteExclusionsCoverOffSchemeSymfonyPackages(): void
    {
        $constraints = $this->symfonyConstraints();
        $frameworkConstraint = $this->dominantConstraint($constraints);
        [$onScheme, $offScheme] = $this->partitionByConstraint($constraints, $frameworkConstraint);

        $steps = $this->symfonyRewriteSteps();
        $exclusions = $this->sedExclusions($steps);

        $this->assertOffSchemePackagesAreExcluded($offScheme, $exclusions, $constraints, $frameworkConstraint);
        $this->assertExclusionsTargetOnlyOffSchemePackages($exclusions, $offScheme, $onScheme);
        $this->assertRewriteClassMatchesEveryPackage($steps, $constraints);
    }

    /**
     * @return non-empty-array<string, string>
     */
    private function symfonyConstraints(): array
    {
        $composerPath = __DIR__ . '/../composer.json';
        self::assertFileExists($composerPath);

        $composerRaw = file_get_contents($composerPath);
        self::assertNotFalse($composerRaw);

        $composer = json_decode($composerRaw, true);
        self::assertIsArray($composer, 'composer.json must decode to an array');

        $constraints = [];
        foreach (['require', 'require-dev'] as $section) {
            self::assertArrayHasKey($section, $composer, 'composer.json must define section: ' . $section);
            self::assertIsArray($composer[$section]);
            foreach ($composer[$section] as $package => $constraint) {
                if (str_starts_with((string) $package, 'symfony/')) {
                    $constraints[(string) $package] = (string) $constraint;
                }
            }
        }
        self::assertNotEmpty($constraints, 'composer.json must require at least one symfony/* package');

        return $constraints;
    }

    /**
     * @param non-empty-array<string, string> $constraints
     */
    private function dominantConstraint(array $constraints): string
    {
        $counts = array_count_values(array_values($constraints));
        arsort($counts);
        $orderedCounts = array_values($counts);
        if (count($orderedCounts) > 1) {
            self::assertGreaterThan(
                $orderedCounts[1],
                $orderedCounts[0],
                'The most-used symfony/* constraint must strictly exceed the runner-up so the framework scheme is unambiguous',
            );
        }
        $frameworkConstraint = array_key_first($counts);
        self::assertGreaterThan(
            1,
            $counts[$frameworkConstraint],
            'One symfony/* constraint must dominate so the framework scheme is unambiguous',
        );

        return (string) $frameworkConstraint;
    }

    /**
     * @param array<string, string> $constraints
     * @return array{0: list<string>, 1: list<string>}
     */
    private function partitionByConstraint(array $constraints, string $frameworkConstraint): array
    {
        $offScheme = [];
        $onScheme = [];
        foreach ($constraints as $package => $constraint) {
            if ($constraint === $frameworkConstraint) {
                $onScheme[] = $package;
            } else {
                $offScheme[] = $package;
            }
        }

        return [$onScheme, $offScheme];
    }

    /**
     * @return list<string>
     */
    private function symfonyRewriteSteps(): array
    {
        $matched = preg_match_all(
            '/^      - name: Update Symfony constraints in composer\.json\n(?:^        .*\n)+?^          sed -i.*$/m',
            $this->workflowContent,
            $steps,
        );
        self::assertNotFalse($matched);
        self::assertGreaterThan(
            0,
            $matched,
            'At least one "Update Symfony constraints in composer.json" step with a sed rewrite must exist',
        );

        return $steps[0];
    }

    /**
     * @param list<string> $steps
     * @return list<string>
     */
    private function sedExclusions(array $steps): array
    {
        $exclusions = [];
        foreach ($steps as $step) {
            preg_match_all('/\/([^\/\n]+)\/!s\//', $step, $found);
            foreach ($found[1] as $needle) {
                self::assertNotFalse(
                    @preg_match('/' . $needle . '/', ''),
                    sprintf('sed exclusion "/%s/!" is not a valid regular expression', $needle),
                );
                $exclusions[] = $needle;
            }
        }

        return $exclusions;
    }

    /**
     * @param list<string> $offScheme
     * @param list<string> $exclusions
     * @param array<string, string> $constraints
     */
    private function assertOffSchemePackagesAreExcluded(array $offScheme, array $exclusions, array $constraints, string $frameworkConstraint): void
    {
        foreach ($offScheme as $package) {
            $this->assertTrue(
                $this->anyPatternMatches($exclusions, [$package]),
                sprintf(
                    'symfony package "%s" (%s) is off the framework scheme (%s) but no sed /needle/! exclusion covers it',
                    $package,
                    $constraints[$package],
                    $frameworkConstraint,
                ),
            );
        }
    }

    /**
     * @param list<string> $exclusions
     * @param list<string> $offScheme
     * @param list<string> $onScheme
     */
    private function assertExclusionsTargetOnlyOffSchemePackages(array $exclusions, array $offScheme, array $onScheme): void
    {
        foreach ($exclusions as $needle) {
            $this->assertTrue(
                $this->anyPatternMatches([$needle], $offScheme),
                sprintf('sed exclusion "/%s/!" matches no off-scheme symfony/* package; remove or retarget it', $needle),
            );

            foreach ($onScheme as $package) {
                self::assertSame(
                    0,
                    preg_match('/' . $needle . '/', $package),
                    sprintf('sed exclusion "/%s/!" must not match on-scheme package "%s"', $needle, $package),
                );
            }
        }
    }

    /**
     * @param list<string> $patterns
     * @param list<string> $subjects
     */
    private function anyPatternMatches(array $patterns, array $subjects): bool
    {
        foreach ($patterns as $pattern) {
            foreach ($subjects as $subject) {
                if (preg_match('/' . $pattern . '/', $subject) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<string> $steps
     * @param array<string, string> $constraints
     */
    private function assertRewriteClassMatchesEveryPackage(array $steps, array $constraints): void
    {
        $rewriteClass = $this->rewriteCharacterClass($steps);
        self::assertNotNull(
            $rewriteClass,
            'The "Update Symfony constraints in composer.json" step must contain a symfony\/[...] rewrite character class',
        );

        foreach (array_keys($constraints) as $package) {
            $name = substr($package, strlen('symfony/'));
            self::assertMatchesRegularExpression(
                sprintf('/^%s+$/', $rewriteClass),
                $name,
                sprintf(
                    'symfony package "%s" is not matched by the sed rewrite character class %s and would be silently skipped',
                    $package,
                    $rewriteClass,
                ),
            );
        }
    }

    /**
     * @param list<string> $steps
     */
    private function rewriteCharacterClass(array $steps): ?string
    {
        foreach ($steps as $step) {
            preg_match_all('/(\[[a-z0-9\-^]+\])/', $step, $classes);
            foreach ($classes[1] as $class) {
                if (str_contains($class, 'a-z')) {
                    return $class;
                }
            }
        }

        return null;
    }
}

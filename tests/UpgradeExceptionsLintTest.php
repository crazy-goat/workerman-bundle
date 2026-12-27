<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Test;

use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class UpgradeExceptionsLintTest extends LintScriptTestCase
{
    protected function getScriptName(): string
    {
        return 'check-upgrade-exceptions.php';
    }

    protected function getSandboxPrefix(): string
    {
        return 'check-upgrade-exceptions-test-';
    }

    public function testTheRealTreePassesWithNoArguments(): void
    {
        $result = $this->runScript([], []);

        self::assertSame(0, $result['code'], $result['err']);
        self::assertStringContainsString('check-upgrade-exceptions: OK', $result['out']);
        self::assertSame('', $result['err']);
    }

    public function testATypeMissingFromTheDocTreeFails(): void
    {
        $this->writeFixture(
            [
                'BaseException' => "abstract class BaseException extends \\RuntimeException\n{\n}\n",
                'ChildException' => "final class ChildException extends BaseException\n{\n}\n",
            ],
            <<<'TREE'
                BaseException
                └── ChildException
                TREE,
        );

        $this->writeException('BaseException', "abstract class BaseException extends \\RuntimeException\n{\n}\n");
        $this->writeException('ForgottenException', "final class ForgottenException extends BaseException\n{\n}\n");

        $result = $this->runChecked();

        self::assertStringContainsString('ForgottenException is declared in src/Exception but missing from the UPGRADE.md exception-hierarchy tree', $result['err']);
    }

    public function testAnExtraDocEntryFails(): void
    {
        $this->writeFixture(
            ['BaseException' => "abstract class BaseException extends \\RuntimeException\n{\n}\n"],
            <<<'TREE'
                BaseException
                ├── GhostException
                TREE,
        );

        $result = $this->runChecked();

        self::assertStringContainsString('GhostException is listed in the UPGRADE.md exception-hierarchy tree but declares no type in src/Exception', $result['err']);
    }

    public function testAWrongNestingParentFails(): void
    {
        $this->writeFixture(
            [
                'BaseException' => "abstract class BaseException extends \\RuntimeException\n{\n}\n",
                'OtherException' => "abstract class OtherException extends \\RuntimeException\n{\n}\n",
                'ChildException' => "final class ChildException extends BaseException\n{\n}\n",
            ],
            <<<'TREE'
                BaseException
                OtherException
                └── ChildException
                TREE,
        );

        $result = $this->runChecked();

        self::assertStringContainsString('ChildException is nested under OtherException in UPGRADE.md but extends BaseException', $result['err']);
    }

    public function testAnInterfaceEdgeThroughImplementsPasses(): void
    {
        $this->writeFixture(
            [
                'MarkerInterface' => "interface MarkerInterface\n{\n}\n",
                'ClientException' => "final class ClientException extends \\InvalidArgumentException implements MarkerInterface\n{\n}\n",
            ],
            <<<'TREE'
                MarkerInterface
                └── ClientException (extends \InvalidArgumentException)
                TREE,
        );

        $result = $this->runScript([], ['--root=' . $this->sandbox]);

        self::assertSame(0, $result['code'], $result['err'] . $result['out']);
        self::assertStringContainsString('check-upgrade-exceptions: OK', $result['out']);
    }

    public function testAWrongExplicitExtendsAnnotationFails(): void
    {
        $this->writeFixture(
            [
                'BaseException' => "abstract class BaseException extends \\RuntimeException\n{\n}\n",
                'ChildException' => "final class ChildException extends BaseException\n{\n}\n",
            ],
            <<<'TREE'
                BaseException
                └── ChildException (extends \LogicException)
                TREE,
        );

        $result = $this->runChecked();

        self::assertStringContainsString('ChildException says "(extends LogicException)" in UPGRADE.md but the declaration extends BaseException', $result['err']);
    }

    public function testAMissingTreeBlockFails(): void
    {
        $this->writeException('BaseException', "abstract class BaseException extends \\RuntimeException\n{\n}\n");
        $this->writeUpgrade(<<<'MD'
            # Upgrade Guide

            ```text
            just some example output, not a hierarchy
            ```
            MD);

        $result = $this->runChecked();

        self::assertStringContainsString('no exception-hierarchy tree', $result['err']);
    }

    public function testATableNamingAnUndeclaredTypeFails(): void
    {
        $this->writeException('BaseException', "abstract class BaseException extends \\RuntimeException\n{\n}\n");
        $this->writeException('ChildException', "final class ChildException extends BaseException\n{\n}\n");
        $this->writeUpgrade(<<<'MD'
            # Upgrade Guide

            | Before | After |
            |--------|-------|
            | `\InvalidArgumentException` | `BaseException`, `GhostException` |

            **Exception hierarchy:**

            ```text
            BaseException
            └── ChildException
            ```
            MD);

        $result = $this->runChecked();

        self::assertStringContainsString('GhostException is named in UPGRADE.md but declares no type in src/Exception', $result['err']);
    }

    public function testProseAndExampleNamingAnUndeclaredTypeFails(): void
    {
        $this->writeException('BaseException', "abstract class BaseException extends \\RuntimeException\n{\n}\n");
        $this->writeException('ChildException', "final class ChildException extends BaseException\n{\n}\n");
        $this->writeUpgrade(<<<'MD'
            # Upgrade Guide

            Migrate by catching `GhostException` instead:

            ```php
            use Vendor\Package\GhostException;

            try {
                run();
            } catch (GhostException $e) {
            }
            ```

            **Exception hierarchy:**

            ```text
            BaseException
            └── ChildException
            ```
            MD);

        $result = $this->runChecked();

        self::assertStringContainsString('GhostException is named in UPGRADE.md but declares no type in src/Exception', $result['err']);
    }

    public function testTheHierarchyTreeIsNotScannedForTypeNames(): void
    {
        $this->writeException('BaseException', "abstract class BaseException extends \\RuntimeException\n{\n}\n");
        $this->writeException('ChildException', "final class ChildException extends BaseException\n{\n}\n");
        $this->writeUpgrade(<<<'MD'
            # Upgrade Guide

            Catch `BeforeException` no more.

            **Exception hierarchy:**

            ```text
            BaseException
            └── ChildException - replaces `GhostException`
            ```

            Catch `AfterException` no more.
            MD);

        $result = $this->runChecked();

        self::assertStringNotContainsString('GhostException', $result['err']);
        self::assertStringContainsString('BeforeException is named in UPGRADE.md', $result['err']);
        self::assertStringContainsString('AfterException is named in UPGRADE.md', $result['err']);
    }

    public function testExternalTypesInTableAndProseAreIgnored(): void
    {
        $this->writeException('BaseException', "abstract class BaseException extends \\RuntimeException\n{\n}\n");
        $this->writeException('ChildException', "final class ChildException extends BaseException\n{\n}\n");
        $this->writeUpgrade(<<<'MD'
            # Upgrade Guide

            ```php
            try {
                run();
            } catch (\LogicException $e) {
            }
            ```

            | Before | After |
            |--------|-------|
            | `\InvalidArgumentException` | `BaseException` (extends `\RuntimeException`) |

            Root-level classes moved into the `Exception` namespace.

            **Exception hierarchy:**

            ```text
            BaseException
            └── ChildException
            ```
            MD);

        $result = $this->runScript([], ['--root=' . $this->sandbox]);

        self::assertSame(0, $result['code'], $result['err'] . $result['out']);
        self::assertStringContainsString('check-upgrade-exceptions: OK', $result['out']);
    }

    public function testThirdPartyQualifiedNamesAndAliasesAreExternal(): void
    {
        $this->writeException('BaseException', "abstract class BaseException extends \\RuntimeException\n{\n}\n");
        $this->writeException('ChildException', "final class ChildException extends BaseException\n{\n}\n");
        $this->writeUpgrade(<<<'MD'
            # Upgrade Guide

            ```php
            use Symfony\Component\HttpKernel\Exception\NotFoundHttpException as NotFound;

            try {
                run();
            } catch (BaseException | Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e) {
            }
            ```

            Migrate by catching `Symfony\Component\HttpKernel\Exception\NotFoundHttpException` instead:

            **Exception hierarchy:**

            ```text
            BaseException
            └── ChildException
            ```
            MD);

        $result = $this->runScript([], ['--root=' . $this->sandbox]);

        self::assertSame(0, $result['code'], $result['err'] . $result['out']);
        self::assertStringContainsString('check-upgrade-exceptions: OK', $result['out']);
    }

    public function testAliasedUndeclaredBundleTypeFails(): void
    {
        $this->writeException('BaseException', "abstract class BaseException extends \\RuntimeException\n{\n}\n");
        $this->writeException('ChildException', "final class ChildException extends BaseException\n{\n}\n");
        $this->writeUpgrade(<<<'MD'
            # Upgrade Guide

            ```php
            use CrazyGoat\WorkermanBundle\Exception\GhostException as Ghost;
            ```

            **Exception hierarchy:**

            ```text
            BaseException
            └── ChildException
            ```
            MD);

        $result = $this->runChecked();

        self::assertStringContainsString('GhostException is named in UPGRADE.md but declares no type in src/Exception', $result['err']);
    }

    public function testMultiCatchSecondTypeIsChecked(): void
    {
        $this->writeException('BaseException', "abstract class BaseException extends \\RuntimeException\n{\n}\n");
        $this->writeException('ChildException', "final class ChildException extends BaseException\n{\n}\n");
        $this->writeUpgrade(<<<'MD'
            # Upgrade Guide

            ```php
            try {
                run();
            } catch (BaseException | GhostException $e) {
            }
            ```

            **Exception hierarchy:**

            ```text
            BaseException
            └── ChildException
            ```
            MD);

        $result = $this->runChecked();

        self::assertStringContainsString('GhostException is named in UPGRADE.md but declares no type in src/Exception', $result['err']);
    }

    public function testABlockBeforeTheHeadingIsIgnored(): void
    {
        $this->writeException('BaseException', "abstract class BaseException extends \\RuntimeException\n{\n}\n");
        $this->writeException('ChildException', "final class ChildException extends BaseException\n{\n}\n");
        $this->writeUpgrade(<<<'MD'
            # Upgrade Guide

            ```text
            decoy
            └── NotAType
            ```

            **Exception hierarchy:**

            ```text
            BaseException
            └── ChildException
            ```
            MD);

        $result = $this->runScript([], ['--root=' . $this->sandbox]);

        self::assertSame(0, $result['code'], $result['err'] . $result['out']);
        self::assertStringContainsString('check-upgrade-exceptions: OK', $result['out']);
    }

    public function testABlockBetweenTheHeadingAndTheTreeFails(): void
    {
        $this->writeException('BaseException', "abstract class BaseException extends \\RuntimeException\n{\n}\n");
        $this->writeException('ChildException', "final class ChildException extends BaseException\n{\n}\n");
        $this->writeUpgrade(<<<'MD'
            # Upgrade Guide

            **Exception hierarchy:**

            ```text
            just an example, not a hierarchy
            ```

            ```text
            BaseException
            └── ChildException
            ```
            MD);

        $result = $this->runScript([], ['--root=' . $this->sandbox]);

        self::assertSame(1, $result['code'], $result['out']);
        self::assertStringContainsString('no exception-hierarchy tree', $result['err']);
    }

    public function testAHeadingWithoutATextBlockFails(): void
    {
        $this->writeException('BaseException', "abstract class BaseException extends \\RuntimeException\n{\n}\n");
        $this->writeUpgrade(<<<'MD'
            # Upgrade Guide

            **Exception hierarchy:**

            BaseException
            MD);

        $result = $this->runChecked();

        self::assertStringContainsString('error: no ```text block found in UPGRADE.md', $result['err']);
    }

    public function testAnUnparsableTreeLineFails(): void
    {
        $this->writeFixture(
            ['BaseException' => "abstract class BaseException extends \\RuntimeException\n{\n}\n"],
            "BaseException\n└── 9Broken",
        );

        $result = $this->runChecked();

        self::assertStringContainsString('error: cannot parse tree line: └── 9Broken', $result['err']);
    }

    public function testATreeLineWithoutAParentLevelFails(): void
    {
        $this->writeFixture(
            [
                'BaseException' => "abstract class BaseException extends \\RuntimeException\n{\n}\n",
                'ChildException' => "final class ChildException extends BaseException\n{\n}\n",
            ],
            "BaseException\n│   └── ChildException",
        );

        $result = $this->runChecked();

        self::assertStringContainsString('error: cannot determine parent of tree line: │   └── ChildException', $result['err']);
    }

    public function testAMissingExceptionDirectoryIsAUsageError(): void
    {
        $this->writeUpgrade(<<<'MD'
            # Upgrade Guide

            ```text
            WorkermanExceptionInterface
            ```
            MD);

        $result = $this->runScript([], ['--root=' . $this->sandbox]);

        self::assertSame(2, $result['code']);
        self::assertStringContainsString('src/Exception is missing', $result['err']);
    }

    public function testAMissingUpgradeFileIsAUsageError(): void
    {
        $this->writeException('BaseException', "abstract class BaseException extends \\RuntimeException\n{\n}\n");

        $result = $this->runScript([], ['--root=' . $this->sandbox]);

        self::assertSame(2, $result['code']);
        self::assertStringContainsString('UPGRADE.md is missing or unreadable', $result['err']);
    }

    public function testAnEmptyRootValueIsAUsageError(): void
    {
        $this->writeFixture(
            ['BaseException' => "abstract class BaseException extends \\RuntimeException\n{\n}\n"],
            'BaseException (extends \RuntimeException)',
        );

        $result = $this->runScript([], ['--root=']);

        self::assertSame(2, $result['code'], $result['out']);
        self::assertStringContainsString('--root= requires a directory path', $result['err']);
    }

    public function testAnUnknownOptionIsAUsageError(): void
    {
        $result = $this->runScript([], ['--nope']);

        self::assertSame(2, $result['code']);
        self::assertStringContainsString('Unknown argument: --nope', $result['err']);
    }

    public function testHelpExitsZeroAndPrintsUsage(): void
    {
        foreach ([['--help'], ['-h']] as $flag) {
            $result = $this->runScript([], $flag);

            self::assertSame(0, $result['code'], $result['err']);
            self::assertStringContainsString('Usage: php bin/check-upgrade-exceptions.php', $result['out']);
            self::assertStringContainsString('--root=DIR', $result['out']);
        }
    }

    /**
     * @param array<string, string> $exceptions
     */
    private function writeFixture(array $exceptions, string $tree): void
    {
        foreach ($exceptions as $className => $body) {
            $this->writeException($className, $body);
        }

        $this->writeUpgrade(<<<"MD"
            # Upgrade Guide

            **Exception hierarchy:**

            ```text
            {$tree}
            ```
            MD);
    }

    private function writeException(string $className, string $body): void
    {
        $dir = $this->sandbox . '/src/Exception';
        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            self::fail('failed to create src/Exception in sandbox');
        }

        $namespace = "namespace CrazyGoat\\WorkermanBundle\\Exception;\n\n";
        $content = "<?php\n\ndeclare(strict_types=1);\n\n" . $namespace . $body;
        self::assertNotFalse(file_put_contents($dir . '/' . $className . '.php', $content));
    }

    private function writeUpgrade(string $content): void
    {
        self::assertNotFalse(file_put_contents($this->sandbox . '/UPGRADE.md', $content . "\n"));
    }

    /**
     * @return array{code: int, out: string, err: string}
     */
    private function runChecked(): array
    {
        $result = $this->runScript([], ['--root=' . $this->sandbox]);

        self::assertSame(1, $result['code'], 'expected a drift violation, got: ' . $result['out']);

        return $result;
    }
}

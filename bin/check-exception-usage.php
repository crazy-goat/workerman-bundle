<?php

declare(strict_types=1);

const EXCEPTION_DIR_REL = 'src/Exception';

const SEARCH_ROOTS = ['src', 'tests', 'e2e', 'benchmarks'];

/**
 * @param list<string> $argv
 * @return array{root: string}
 */
function checkExceptionUsageParseArgs(array $argv): array
{
    $options = ['root' => \dirname(__DIR__)];

    foreach (\array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            checkExceptionUsagePrintUsage($argv);

            exit(0);
        }

        if (str_starts_with($arg, '--root=')) {
            $value = substr($arg, 7);

            if ($value === '') {
                fwrite(STDERR, "--root= requires a directory path (see --help)\n");
                exit(2);
            }

            $options['root'] = $value;

            continue;
        }

        fwrite(STDERR, "Unknown argument: $arg (see --help)\n");
        exit(2);
    }

    $root = realpath($options['root']);

    if ($root === false) {
        fwrite(STDERR, sprintf("Root directory does not exist: %s\n", $options['root']));
        exit(2);
    }

    return ['root' => $root];
}

/** @param list<string> $argv */
function checkExceptionUsagePrintUsage(array $argv): void
{
    fwrite(STDOUT, ($argv[0] ?? 'bin/check-exception-usage.php') . " — verify every type in src/Exception/ is referenced outside its own file\n\n");
    fwrite(STDOUT, "Usage: php bin/check-exception-usage.php [options]\n\n");
    fwrite(STDOUT, "Options:\n");
    fwrite(STDOUT, "  --root=DIR            repository root whose src/Exception/ is checked\n");
    fwrite(STDOUT, "                        (default: the parent of bin/)\n");
    fwrite(STDOUT, "  --help                show this help\n");
}

/**
 * @return list<string>
 */
function checkExceptionUsagePhpFiles(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }

    $files = [];
    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::LEAVES_ONLY,
    );

    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getRealPath();
        }
    }

    return $files;
}

/**
 * @param array{int, string, int}|string $token
 */
function checkExceptionUsageIsTypeKeyword(array|string $token): bool
{
    if (!\is_array($token)) {
        return false;
    }

    $id = $token[0];

    return \in_array($id, [\T_INTERFACE, \T_CLASS, \T_TRAIT], true) || (\defined('T_ENUM') !== false && $id === \T_ENUM);
}

/**
 * @param list<array{int, string, int}|string> $tokens
 */
function checkExceptionUsageFollowsDoubleColon(array $tokens, int $index): bool
{
    for ($k = $index - 1; $k >= 0; --$k) {
        if (\is_array($tokens[$k]) && \in_array($tokens[$k][0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
            continue;
        }

        return \is_array($tokens[$k]) && $tokens[$k][0] === \T_DOUBLE_COLON;
    }

    return false;
}

/**
 * @param list<array{int, string, int}|string> $tokens
 */
function checkExceptionUsageNameAfter(array $tokens, int $index): ?string
{
    $count = \count($tokens);

    for ($j = $index + 1; $j < $count; ++$j) {
        if (!\is_array($tokens[$j])) {
            return null;
        }

        if (\in_array($tokens[$j][0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
            continue;
        }

        return $tokens[$j][0] === \T_STRING ? $tokens[$j][1] : null;
    }

    return null;
}

/**
 * @return list<string>
 */
function checkExceptionUsageDeclaredTypes(string $source): array
{
    $tokens = \token_get_all($source);

    $names = [];
    $count = \count($tokens);

    for ($i = 0; $i < $count; ++$i) {
        if (!checkExceptionUsageIsTypeKeyword($tokens[$i]) || checkExceptionUsageFollowsDoubleColon($tokens, $i)) {
            continue;
        }

        $name = checkExceptionUsageNameAfter($tokens, $i);

        if ($name !== null) {
            $names[] = $name;
        }
    }

    return $names;
}

/**
 * @param list<string> $haystack
 */
function checkExceptionUsageIsReferenced(string $name, string $ownPath, array $haystack): bool
{
    $pattern = '/\b' . preg_quote($name, '/') . '\b/';

    foreach ($haystack as $file) {
        if ($file === $ownPath) {
            continue;
        }

        $contents = @file_get_contents($file);
        if ($contents !== false && preg_match($pattern, $contents) === 1) {
            return true;
        }
    }

    return false;
}

/**
 * @param array{root: string} $options
 */
function checkExceptionUsageMain(array $options): void
{
    $exceptionDir = $options['root'] . '/' . EXCEPTION_DIR_REL;

    fwrite(STDOUT, sprintf("check-exception-usage: root %s\n", $options['root']));

    if (!is_dir($exceptionDir)) {
        fwrite(STDERR, sprintf("check-exception-usage: %s is missing under %s\n", EXCEPTION_DIR_REL, $options['root']));
        exit(2);
    }

    $haystack = [];
    foreach (SEARCH_ROOTS as $relativeRoot) {
        foreach (checkExceptionUsagePhpFiles($options['root'] . '/' . $relativeRoot) as $file) {
            $haystack[] = $file;
        }
    }

    $declared = [];
    foreach (checkExceptionUsagePhpFiles($exceptionDir) as $path) {
        $source = (string) file_get_contents($path);

        foreach (checkExceptionUsageDeclaredTypes($source) as $name) {
            $declared[] = ['name' => $name, 'path' => $path];
        }
    }

    if ($declared === []) {
        fwrite(STDERR, sprintf("check-exception-usage: no PHP types found in %s\n", $exceptionDir));
        exit(2);
    }

    $unused = [];

    foreach ($declared as $type) {
        if (!checkExceptionUsageIsReferenced($type['name'], $type['path'], $haystack)) {
            $unused[] = $type['name'];
        }
    }

    if ($unused !== []) {
        foreach ($unused as $name) {
            fwrite(STDERR, sprintf("check-exception-usage: error: %s is declared in %s but referenced by no other PHP file\n", $name, EXCEPTION_DIR_REL));
        }

        fwrite(STDERR, sprintf("check-exception-usage: FAILED — %d unused type(s) in %s\n", \count($unused), $exceptionDir));
        exit(1);
    }

    fwrite(STDOUT, sprintf("check-exception-usage: OK — %d type(s) in %s all referenced outside their own files\n", \count($declared), $exceptionDir));
    exit(0);
}

try {
    checkExceptionUsageMain(checkExceptionUsageParseArgs($_SERVER['argv'] ?? []));
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(2);
}

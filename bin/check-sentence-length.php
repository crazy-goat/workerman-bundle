<?php

declare(strict_types=1);

const SENTENCE_LENGTH_LIMIT = 25;

const SENTENCE_LENGTH_WORST = 10;

const SENTENCE_LENGTH_CONTRIBUTOR_PAGES = ['docs/release-workflow.md', 'docs/workflow.md'];

/**
 * @param list<string> $argv
 * @return array{root: string, all: bool}
 */
function checkSentenceLengthParseArgs(array $argv): array
{
    $root = \dirname(__DIR__);
    $all = false;

    foreach (\array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            checkSentenceLengthPrintUsage($argv);

            exit(0);
        }

        if ($arg === '--all') {
            $all = true;

            continue;
        }

        if (str_starts_with($arg, '--root=') && \strlen($arg) > 7) {
            $root = substr($arg, 7);

            continue;
        }

        fwrite(STDERR, "Unknown argument: $arg (see --help)\n");
        exit(2);
    }

    $resolved = realpath($root);

    if ($resolved === false || !is_dir($resolved)) {
        fwrite(STDERR, sprintf("Root directory does not exist: %s\n", $root));
        exit(2);
    }

    return ['root' => $resolved, 'all' => $all];
}

/** @param list<string> $argv */
function checkSentenceLengthPrintUsage(array $argv): void
{
    fwrite(STDOUT, ($argv[0] ?? 'bin/check-sentence-length.php') . sprintf(" — warn about sentences over %d words in the user pages; never fails\n\n", SENTENCE_LENGTH_LIMIT));
    fwrite(STDOUT, "Usage: php bin/check-sentence-length.php [options]\n\n");
    fwrite(STDOUT, "Options:\n");
    fwrite(STDOUT, "  --root=DIR            repository root holding README.md and docs/\n");
    fwrite(STDOUT, "                        (default: the parent of bin/)\n");
    fwrite(STDOUT, sprintf("  --all                 list every long sentence, not only the worst %d\n", SENTENCE_LENGTH_WORST));
    fwrite(STDOUT, "  --help                show this help\n");
}

/**
 * @return list<string>
 */
function checkSentenceLengthPages(string $root): array
{
    $pages = is_file($root . '/README.md') ? ['README.md'] : [];

    foreach (glob($root . '/docs/*.md') ?: [] as $file) {
        $page = 'docs/' . basename($file);

        if (!\in_array($page, SENTENCE_LENGTH_CONTRIBUTOR_PAGES, true)) {
            $pages[] = $page;
        }
    }

    return $pages;
}

/**
 * @return list<list<array{line: int, text: string}>>
 */
function checkSentenceLengthBlocks(string $markdown): array
{
    $blocks = [];
    $block = [];
    $fence = null;
    $markdown = (string) preg_replace_callback(
        '/<!--.*?-->/s',
        static fn(array $comment): string => str_repeat("\n", substr_count($comment[0], "\n")),
        $markdown,
    );

    foreach (explode("\n", $markdown) as $index => $line) {
        $text = trim((string) preg_replace('/^(\s*>)+/', '', $line));

        if (preg_match('/^(`{3,}|~{3,})/', $text, $match) === 1) {
            if ($fence === null) {
                $fence = $match[1];
            } elseif (str_starts_with($match[1], $fence)) {
                $fence = null;
            }
            $text = '';
        }

        $skipped = $fence !== null || $text === '' || $text[0] === '|' || $text[0] === '#';
        $startsItem = preg_match('/^([-*+]|\d+\.)\s+/', $text, $item) === 1;

        if (($skipped || $startsItem) && $block !== []) {
            $blocks[] = $block;
            $block = [];
        }

        if (!$skipped) {
            $block[] = ['line' => $index + 1, 'text' => $startsItem ? substr($text, \strlen($item[0])) : $text];
        }
    }

    if ($block !== []) {
        $blocks[] = $block;
    }

    return $blocks;
}

function checkSentenceLengthPlainText(string $text): string
{
    $text = (string) preg_replace('/(`+).+?\1/', 'code', $text);
    $text = (string) preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', $text);
    $text = (string) preg_replace('/\[([^\]]*)\](\([^)]*\)|\[[^\]]*\])/', '$1', $text);
    $text = (string) preg_replace('~<?https?://[^\s>)]*[^\s>).,:;!?]>?~', 'link', $text);
    $text = (string) preg_replace('/\b(e\.g|i\.e|etc|vs)\./i', '$1', $text);

    return str_replace(['*', '__'], '', $text);
}

function checkSentenceLengthWords(string $sentence): int
{
    $tokens = preg_split('/\s+/', $sentence, -1, \PREG_SPLIT_NO_EMPTY) ?: [];

    return \count(array_filter($tokens, static fn(string $token): bool => preg_match('/[\p{L}\p{N}]/u', $token) === 1));
}

/**
 * @param list<array{line: int, text: string}> $block
 * @return list<array{line: int, words: int, text: string}>
 */
function checkSentenceLengthLong(array $block): array
{
    $joined = '';
    $starts = [];

    foreach ($block as $row) {
        $starts[\strlen($joined)] = $row['line'];
        $joined .= checkSentenceLengthPlainText($row['text']) . ' ';
    }

    $long = [];
    $sentences = preg_split('/(?<=[.!?])["\')]*\s+/', $joined, -1, \PREG_SPLIT_NO_EMPTY | \PREG_SPLIT_OFFSET_CAPTURE) ?: [];

    foreach ($sentences as [$sentence, $offset]) {
        $words = checkSentenceLengthWords($sentence);

        if ($words <= SENTENCE_LENGTH_LIMIT) {
            continue;
        }

        $line = 0;
        foreach ($starts as $start => $number) {
            if ($start <= $offset) {
                $line = $number;
            }
        }

        $long[] = ['line' => $line, 'words' => $words, 'text' => trim($sentence)];
    }

    return $long;
}

/**
 * @return list<array{page: string, line: int, words: int, text: string}>
 */
function checkSentenceLengthFindings(string $root): array
{
    $found = [];

    foreach (checkSentenceLengthPages($root) as $page) {
        $markdown = file_get_contents($root . '/' . $page);

        foreach (checkSentenceLengthBlocks($markdown === false ? '' : $markdown) as $block) {
            foreach (checkSentenceLengthLong($block) as $sentence) {
                $found[] = ['page' => $page] + $sentence;
            }
        }
    }

    usort($found, static fn(array $a, array $b): int => [$b['words'], $a['page'], $a['line']] <=> [$a['words'], $b['page'], $b['line']]);

    return $found;
}

function checkSentenceLengthMain(): void
{
    /** @var list<string> $argv */
    $argv = $_SERVER['argv'] ?? [];
    $options = checkSentenceLengthParseArgs($argv);
    fwrite(STDOUT, sprintf("check-sentence-length: root %s\n", $options['root']));

    $found = checkSentenceLengthFindings($options['root']);

    if ($found === []) {
        fwrite(STDOUT, sprintf("check-sentence-length: OK — no sentence over %d words\n", SENTENCE_LENGTH_LIMIT));

        return;
    }

    fwrite(STDOUT, sprintf("check-sentence-length: WARNING — %d sentence(s) over %d words (lint does not fail)\n", \count($found), SENTENCE_LENGTH_LIMIT));

    foreach ($options['all'] ? $found : \array_slice($found, 0, SENTENCE_LENGTH_WORST) as $sentence) {
        fwrite(STDOUT, sprintf("  %s:%d (%d words) %s\n", $sentence['page'], $sentence['line'], $sentence['words'], preg_replace('/^(.{77}).{4,}$/su', '$1...', $sentence['text'])));
    }
}

checkSentenceLengthMain();

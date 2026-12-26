<?php

declare(strict_types=1);

namespace CrazyGoat\WorkermanBundle\Util;

use Symfony\Contracts\Service\Attribute\Required;

/**
 * @internal
 */
final readonly class MutablePropertyFinder
{
    private const SETUP_METHODS = ['__construct', '__destruct', '__clone', '__unserialize', '__wakeup'];

    private const WRITE_OPERATORS = ['=', '+=', '-=', '*=', '/=', '.=', '%=', '&=', '|=', '^=', '<<=', '>>=', '**=', '++', '--'];

    private const BY_REFERENCE_CALLS = ['unset', 'array_push', 'array_pop', 'array_shift', 'array_unshift', 'array_splice', 'sort', 'rsort', 'usort', 'uasort', 'uksort', 'asort', 'arsort', 'ksort', 'krsort', 'shuffle'];

    private string $vendorDir;

    public function __construct(string $projectDir)
    {
        $realDir = \realpath($projectDir);
        $this->vendorDir = \rtrim(\str_replace('\\', '/', $realDir === false ? $projectDir : $realDir), '/') . '/vendor/';
    }

    /**
     * @param \ReflectionClass<object> $class
     * @param list<string> $setupMethods
     * @return list<string>
     */
    public function find(\ReflectionClass $class, array $setupMethods = [], bool $includeVendor = false): array
    {
        $skipped = \array_map(\strtolower(...), [...self::SETUP_METHODS, ...$setupMethods]);
        $mutable = [];
        $written = [];
        for ($current = $class; $current !== false; $current = $current->getParentClass()) {
            if (!$includeVendor && $this->isVendor($current)) {
                continue;
            }

            foreach ($current->getProperties() as $property) {
                if ($property->class === $current->name && !$property->isStatic() && !$property->isReadOnly()) {
                    $mutable[$property->name] = true;
                }
            }

            foreach ($current->getMethods() as $method) {
                if ($method->class === $current->name && !\in_array(\strtolower($method->name), $skipped, true) && $method->getAttributes(Required::class) === []) {
                    $written += $this->writtenIn($method);
                }
            }
        }

        return \array_keys(\array_intersect_key($mutable, $written));
    }

    /**
     * @param \ReflectionClass<object> $class
     */
    public function isVendor(\ReflectionClass $class): bool
    {
        $file = $class->getFileName();

        return $file === false || \str_starts_with(\str_replace('\\', '/', $file), $this->vendorDir);
    }

    /**
     * @return array<string, true>
     */
    private function writtenIn(\ReflectionMethod $method): array
    {
        $file = $method->getFileName();
        $lines = $file !== false && \is_file($file) ? \file($file) : false;
        if ($lines === false) {
            return [];
        }

        $start = (int) $method->getStartLine() - 1;
        $source = \implode('', \array_slice($lines, $start, (int) $method->getEndLine() - $start));
        $tokens = \array_values(\array_filter(
            \PhpToken::tokenize('<?php ' . $source),
            static fn(\PhpToken $token): bool => !$token->isIgnorable(),
        ));

        $written = [];
        foreach ($tokens as $i => $token) {
            if ($token->text === '$this' && ($tokens[$i + 1] ?? null)?->is(\T_OBJECT_OPERATOR) && $this->isWrite($tokens, $i)) {
                $written[($tokens[$i + 2] ?? null)->text ?? ''] = true;
            }
        }

        return $written;
    }

    /**
     * @param list<\PhpToken> $tokens
     */
    private function isWrite(array $tokens, int $i): bool
    {
        $next = $i + 3;
        for ($depth = 0; isset($tokens[$next]) && ($depth > 0 || $tokens[$next]->text === '['); ++$next) {
            $depth += match ($tokens[$next]->text) {
                '[' => 1,
                ']' => -1,
                default => 0,
            };
        }

        $operator = ($tokens[$next] ?? null)->text ?? '';
        $before = ($tokens[$i - 1] ?? null)->text ?? '';
        $isMethod = isset($tokens[$i - 3]) && $tokens[$i - 3]->is([\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR, \T_DOUBLE_COLON]);
        $call = $before === '(' && !$isMethod ? \strtolower(\ltrim(($tokens[$i - 2] ?? null)->text ?? '', '\\')) : '';

        return \in_array($operator, self::WRITE_OPERATORS, true)
            || $before === '++'
            || $before === '--'
            || \in_array($call, self::BY_REFERENCE_CALLS, true);
    }
}

<?php

/**
 * Deterministic, zero-eval() step precondition evaluator for glpi-runbooks.
 *
 * Supported grammar:
 *   expr      := clause ( '||' clause )*
 *   clause    := term ( '&&' term )*
 *   term      := '!'? atom
 *   atom      := path ( op literal )?
 *   path      := ('inputs'|'steps'|'execution') ('.' [a-zA-Z0-9_-]+)+
 *   op        := '==' | '!=' | '>=' | '<=' | '>' | '<' | 'in' | 'contains'
 *   literal   := quoted_string | number | boolean | 'null' | string_list
 *
 * Malformed or unknown-namespace expressions fail closed (return false) and
 * never execute arbitrary PHP code.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Runbooks;

final class BranchEvaluator
{
    public const MAX_EXPRESSION_LENGTH = 512;

    /** @var list<string> */
    private const ALLOWED_ROOTS = ['inputs', 'steps', 'execution'];

    /**
     * Return true iff `$expression` is syntactically valid for `evaluate()`.
     */
    public static function isValid(?string $expression): bool
    {
        if ($expression === null || trim($expression) === '') {
            return true;
        }
        $expr = trim($expression);
        if (strlen($expr) > self::MAX_EXPRESSION_LENGTH) {
            return false;
        }
        try {
            self::parseAndEvaluate($expr, [], true);
            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Evaluate a `when` precondition against `$context`.
     * Empty/null expressions evaluate to `true` (unconditional step).
     * Malformed expressions fail closed (`false`).
     *
     * @param array<string, mixed> $context Keys: `inputs`, `steps`, `execution`
     */
    public static function evaluate(?string $expression, array $context): bool
    {
        if ($expression === null || trim($expression) === '') {
            return true;
        }
        $expr = trim($expression);
        if (strlen($expr) > self::MAX_EXPRESSION_LENGTH) {
            return false;
        }
        try {
            return self::parseAndEvaluate($expr, $context, false);
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function parseAndEvaluate(string $expr, array $context, bool $validateOnly): bool
    {
        $orParts = self::splitOutsideQuotes($expr, '||');
        if ($orParts === []) {
            throw new \InvalidArgumentException('Empty expression');
        }

        $orResult = false;
        foreach ($orParts as $orClause) {
            $andParts = self::splitOutsideQuotes($orClause, '&&');
            if ($andParts === []) {
                throw new \InvalidArgumentException('Empty clause');
            }
            $andResult = true;
            foreach ($andParts as $term) {
                $val = self::evaluateTerm($term, $context, $validateOnly);
                if (!$val) {
                    $andResult = false;
                }
            }
            if ($andResult) {
                $orResult = true;
            }
        }
        return $orResult;
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function evaluateTerm(string $rawTerm, array $context, bool $validateOnly): bool
    {
        $term = trim($rawTerm);
        if ($term === '') {
            throw new \InvalidArgumentException('Empty term');
        }

        $negate = false;
        if (str_starts_with($term, '!')) {
            $negate = true;
            $term = trim(substr($term, 1));
            if ($term === '') {
                throw new \InvalidArgumentException('Dangling negation');
            }
        }

        // Match: <path> <operator> <rhs>
        if (preg_match('/^([a-zA-Z_][a-zA-Z0-9_.-]*)\s+(==|!=|>=|<=|>|<|in|contains)\s+(.+)$/', $term, $m) === 1) {
            $path = $m[1];
            $op = $m[2];
            $rhsRaw = trim($m[3]);
            self::assertValidPath($path);
            $rhs = self::parseLiteral($rhsRaw, $op === 'in');
            if ($validateOnly) {
                return true;
            }
            $lhs = self::resolvePath($path, $context);
            $res = self::compare($lhs, $op, $rhs);
            return $negate ? !$res : $res;
        }

        // Truthy single path: e.g. `inputs.force_failover` or `!inputs.dry_run`
        self::assertValidPath($term);
        if ($validateOnly) {
            return true;
        }
        $val = self::resolvePath($term, $context);
        $truthy = self::isTruthy($val);
        return $negate ? !$truthy : $truthy;
    }

    private static function assertValidPath(string $path): void
    {
        if (preg_match('/^([a-z]+)(\.[a-zA-Z0-9_-]+)+$/', $path, $m) !== 1) {
            throw new \InvalidArgumentException('Invalid path: ' . $path);
        }
        if (!in_array($m[1], self::ALLOWED_ROOTS, true)) {
            throw new \InvalidArgumentException('Disallowed root namespace: ' . $m[1]);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function resolvePath(string $path, array $context): mixed
    {
        $segments = explode('.', $path);
        $cursor = $context;
        foreach ($segments as $seg) {
            if (!is_array($cursor) || !array_key_exists($seg, $cursor)) {
                return null;
            }
            $cursor = $cursor[$seg];
        }
        return $cursor;
    }

    private static function parseLiteral(string $raw, bool $expectList): mixed
    {
        if ($expectList) {
            if (!str_starts_with($raw, '[') || !str_ends_with($raw, ']')) {
                throw new \InvalidArgumentException('Operator `in` requires a bracketed list literal');
            }
            $inner = trim(substr($raw, 1, -1));
            if ($inner === '') {
                return [];
            }
            $items = self::splitOutsideQuotes($inner, ',');
            $out = [];
            foreach ($items as $item) {
                $out[] = self::parseScalarLiteral(trim($item));
            }
            return $out;
        }

        return self::parseScalarLiteral($raw);
    }

    private static function parseScalarLiteral(string $raw): mixed
    {
        if ($raw === '') {
            throw new \InvalidArgumentException('Empty literal');
        }
        if ((str_starts_with($raw, '"') && str_ends_with($raw, '"'))
            || (str_starts_with($raw, "'") && str_ends_with($raw, "'"))
        ) {
            if (strlen($raw) < 2) {
                throw new \InvalidArgumentException('Unterminated string literal');
            }
            $quote = $raw[0];
            $inner = substr($raw, 1, -1);
            return str_replace(['\\' . $quote, '\\\\'], [$quote, '\\'], $inner);
        }
        if ($raw === 'true') {
            return true;
        }
        if ($raw === 'false') {
            return false;
        }
        if ($raw === 'null') {
            return null;
        }
        if (preg_match('/^-?\d+(\.\d+)?$/', $raw) === 1) {
            return str_contains($raw, '.') ? (float) $raw : (int) $raw;
        }

        throw new \InvalidArgumentException('Unsupported literal: ' . $raw);
    }

    private static function compare(mixed $lhs, string $op, mixed $rhs): bool
    {
        if ($op === '==') {
            return self::scalarEquals($lhs, $rhs);
        }
        if ($op === '!=') {
            return !self::scalarEquals($lhs, $rhs);
        }
        if ($op === 'in') {
            if (!is_array($rhs)) {
                return false;
            }
            foreach ($rhs as $candidate) {
                if (self::scalarEquals($lhs, $candidate)) {
                    return true;
                }
            }
            return false;
        }
        if ($op === 'contains') {
            if (!is_string($lhs) || !is_string($rhs) || $rhs === '') {
                return false;
            }
            return str_contains($lhs, $rhs);
        }

        // Ordering operators: >, <, >=, <=
        if ($lhs === null || $rhs === null) {
            return false;
        }
        if (is_numeric($lhs) && is_numeric($rhs)) {
            $a = (float) $lhs;
            $b = (float) $rhs;
            return match ($op) {
                '>'  => $a > $b,
                '<'  => $a < $b,
                '>=' => $a >= $b,
                '<=' => $a <= $b,
                default => false,
            };
        }
        $a = (string) $lhs;
        $b = (string) $rhs;
        return match ($op) {
            '>'  => strcmp($a, $b) > 0,
            '<'  => strcmp($a, $b) < 0,
            '>=' => strcmp($a, $b) >= 0,
            '<=' => strcmp($a, $b) <= 0,
            default => false,
        };
    }

    private static function scalarEquals(mixed $a, mixed $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if ($a === null || $b === null) {
            return false;
        }
        if (is_bool($a) || is_bool($b)) {
            return self::isTruthy($a) === self::isTruthy($b);
        }
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }
        return (string) $a === (string) $b;
    }

    private static function isTruthy(mixed $value): bool
    {
        if ($value === null || $value === false) {
            return false;
        }
        if (is_string($value)) {
            $lower = strtolower(trim($value));
            return $lower !== '' && $lower !== 'false' && $lower !== '0' && $lower !== 'no';
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        return !empty($value);
    }

    /**
     * Split `$input` on `$delimiter` while ignoring delimiters inside single/double quotes
     * or square brackets.
     *
     * @return list<string>
     */
    private static function splitOutsideQuotes(string $input, string $delimiter): array
    {
        $parts = [];
        $buf = '';
        $len = strlen($input);
        $delimLen = strlen($delimiter);
        $inQuote = null;
        $bracketDepth = 0;

        for ($i = 0; $i < $len; $i++) {
            $ch = $input[$i];

            if ($inQuote !== null) {
                $buf .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    $buf .= $input[$i];
                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }

            if ($ch === '"' || $ch === "'") {
                $inQuote = $ch;
                $buf .= $ch;
                continue;
            }

            if ($ch === '[') {
                $bracketDepth++;
                $buf .= $ch;
                continue;
            }
            if ($ch === ']') {
                $bracketDepth = max(0, $bracketDepth - 1);
                $buf .= $ch;
                continue;
            }

            if ($bracketDepth === 0 && substr($input, $i, $delimLen) === $delimiter) {
                $trimmed = trim($buf);
                if ($trimmed === '') {
                    throw new \InvalidArgumentException('Empty operand around operator ' . $delimiter);
                }
                $parts[] = $trimmed;
                $buf = '';
                $i += $delimLen - 1;
                continue;
            }

            $buf .= $ch;
        }

        if ($inQuote !== null || $bracketDepth !== 0) {
            throw new \InvalidArgumentException('Unbalanced quotes or brackets in expression');
        }

        $trimmed = trim($buf);
        if ($trimmed === '') {
            throw new \InvalidArgumentException('Trailing operator ' . $delimiter);
        }
        $parts[] = $trimmed;

        return $parts;
    }
}

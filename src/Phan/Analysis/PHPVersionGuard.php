<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\Node;
use Closure;
use Phan\CodeBase;
use Phan\Config;
use Phan\Exception\FQSENException;
use Phan\Issue;
use Phan\Language\Context;
use Phan\Language\FQSEN\FullyQualifiedFunctionName;
use Phan\Language\FQSEN\FullyQualifiedGlobalConstantName;

use function is_int;
use function is_string;

/**
 * Decides whether a condition that checks the PHP version (a version guard) is always true,
 * always false or undetermined for the PHP versions Phan analyzes for
 * (`minimum_target_php_version` to `target_php_version`).
 *
 * Recognized conditions (the leading backslash is optional, the operands can be in either order).
 * The names must refer to PHP's global constants and function: not to a constant or function
 * of the current namespace, `namespace\NAME`, or a `use const`/`use function` import.
 *
 * - `PHP_VERSION_ID <op> <int>`
 * - `PHP_MAJOR_VERSION <op> <int>`
 * - `PHP_MINOR_VERSION <op> <int>` (only when the targeted versions share one major version)
 * - `version_compare(PHP_VERSION, '<version>', '<operator>')`
 * - `version_compare(PHP_VERSION, '<version>') <op> <int>`
 * - `&&`, `||` and `and`, `or` of the above
 *
 * where `<op>` is one of `<`, `<=`, `>`, `>=`, `==`, `===`, `!=`, `!==`, `<>`
 * and `<version>` is `M`, `M.m` or `M.m.p` (digits only).
 *
 * The range of versions comes from Config::get_closest_minimum_target_php_version_id() and
 * Config::get_closest_target_php_version_id(). Those are whole minor versions starting at PHP 8.1
 * (Phan 6 analyzes code as PHP 8.1 or newer), e.g. 8.1 to 8.4 is PHP_VERSION_ID 80100 to 80499.
 * PHP 8.6 is the newest version Phan knows, so a target of 8.6 has no upper bound.
 *
 * evaluate() returns early on the node kind and flags, so ordinary conditions cost a few comparisons.
 */
final class PHPVersionGuard
{
    // Bit masks for the possible results of comparing the PHP version with a value (like the result of version_compare())
    private const LESS = 1;
    private const EQUAL = 2;
    private const GREATER = 4;

    /**
     * @param Node|string|int|float|null $node a condition
     * @return ?bool true if the condition is true for every targeted PHP version, false if it is false for every targeted PHP version, null otherwise
     */
    public static function evaluate(CodeBase $code_base, Context $context, Node|string|int|float|null $node): ?bool
    {
        if (!$node instanceof Node) {
            return null;
        }
        $kind = $node->kind;
        if ($kind === ast\AST_BINARY_OP) {
            $flags = $node->flags;
            switch ($flags) {
                case ast\flags\BINARY_IS_SMALLER:
                case ast\flags\BINARY_IS_SMALLER_OR_EQUAL:
                case ast\flags\BINARY_IS_GREATER:
                case ast\flags\BINARY_IS_GREATER_OR_EQUAL:
                case ast\flags\BINARY_IS_EQUAL:
                case ast\flags\BINARY_IS_IDENTICAL:
                case ast\flags\BINARY_IS_NOT_EQUAL:
                case ast\flags\BINARY_IS_NOT_IDENTICAL:
                    return self::evaluateComparison($code_base, $context, $flags, $node->children['left'], $node->children['right']);
                case ast\flags\BINARY_BOOL_AND:
                    $left = self::evaluate($code_base, $context, $node->children['left']);
                    if ($left === false) {
                        return false;
                    }
                    $right = self::evaluate($code_base, $context, $node->children['right']);
                    if ($right === false) {
                        return false;
                    }
                    return $left && $right ? true : null;
                case ast\flags\BINARY_BOOL_OR:
                    $left = self::evaluate($code_base, $context, $node->children['left']);
                    if ($left === true) {
                        return true;
                    }
                    $right = self::evaluate($code_base, $context, $node->children['right']);
                    if ($right === true) {
                        return true;
                    }
                    return $left === false && $right === false ? false : null;
            }
            return null;
        }
        if ($kind === ast\AST_CALL) {
            $possible = self::possibleVersionCompareResults($code_base, $context, $node, true);
            if ($possible === null) {
                return null;
            }
            [$possible, $satisfying] = $possible;
            return self::decide($possible, $satisfying);
        }
        return null;
    }

    /**
     * Calls $analyze with issues hidden (Issue::$is_hiding_issues), for code that cannot run on any targeted PHP version.
     *
     * @template T
     * @param Closure():T $analyze
     * @return T
     */
    public static function withHiddenIssues(Closure $analyze): mixed
    {
        $was_hiding_issues = Issue::$is_hiding_issues;
        Issue::$is_hiding_issues = true;
        try {
            return $analyze();
        } finally {
            Issue::$is_hiding_issues = $was_hiding_issues;
        }
    }

    /**
     * @param Node|string|int|float|null $left
     * @param Node|string|int|float|null $right
     */
    private static function evaluateComparison(CodeBase $code_base, Context $context, int $flags, Node|string|int|float|null $left, Node|string|int|float|null $right): ?bool
    {
        // Put the value being checked on the left and the integer on the right.
        // (A negative integer such as `-1` is a node, so both operands can be nodes.)
        $value = $left instanceof Node ? self::integerLiteral($right) : null;
        if ($value === null) {
            if (!$right instanceof Node) {
                return null;
            }
            $value = self::integerLiteral($left);
            if ($value === null) {
                return null;
            }
            [$left, $flags] = [$right, self::flipComparison($flags)];
        }
        '@phan-var Node $left';
        if ($left->kind === ast\AST_CONST) {
            $possible = self::possibleConstantComparisons($code_base, $context, $left, $value);
        } elseif ($left->kind === ast\AST_CALL) {
            // version_compare(PHP_VERSION, '8.0') < 0
            $result = self::possibleVersionCompareResults($code_base, $context, $left, false);
            $possible = $result === null ? null : self::possibleComparisonsWithResultSet($result[0], $value);
        } else {
            return null;
        }
        if ($possible === null) {
            return null;
        }
        return self::decide($possible, self::satisfyingComparisons($flags));
    }

    /**
     * @param Node|string|int|float|null $node
     */
    private static function integerLiteral(Node|string|int|float|null $node): ?int
    {
        if (is_int($node)) {
            return $node;
        }
        if ($node instanceof Node && $node->kind === ast\AST_UNARY_OP && $node->flags === ast\flags\UNARY_MINUS) {
            $expr = $node->children['expr'];
            if (is_int($expr)) {
                return -$expr;
            }
        }
        return null;
    }

    private static function flipComparison(int $flags): int
    {
        switch ($flags) {
            case ast\flags\BINARY_IS_SMALLER:
                return ast\flags\BINARY_IS_GREATER;
            case ast\flags\BINARY_IS_SMALLER_OR_EQUAL:
                return ast\flags\BINARY_IS_GREATER_OR_EQUAL;
            case ast\flags\BINARY_IS_GREATER:
                return ast\flags\BINARY_IS_SMALLER;
            case ast\flags\BINARY_IS_GREATER_OR_EQUAL:
                return ast\flags\BINARY_IS_SMALLER_OR_EQUAL;
        }
        return $flags;
    }

    /**
     * @return int the bit mask of the results of comparing a value with another (LESS, EQUAL, GREATER) for which `value <op> other` is true
     */
    private static function satisfyingComparisons(int $flags): int
    {
        switch ($flags) {
            case ast\flags\BINARY_IS_SMALLER:
                return self::LESS;
            case ast\flags\BINARY_IS_SMALLER_OR_EQUAL:
                return self::LESS | self::EQUAL;
            case ast\flags\BINARY_IS_GREATER:
                return self::GREATER;
            case ast\flags\BINARY_IS_GREATER_OR_EQUAL:
                return self::GREATER | self::EQUAL;
            case ast\flags\BINARY_IS_EQUAL:
            case ast\flags\BINARY_IS_IDENTICAL:
                return self::EQUAL;
            default:
                // BINARY_IS_NOT_EQUAL, BINARY_IS_NOT_IDENTICAL
                return self::LESS | self::GREATER;
        }
    }

    /**
     * @param int $possible the bit mask of possible comparison results
     * @param int $satisfying the bit mask of comparison results for which the condition is true
     */
    private static function decide(int $possible, int $satisfying): ?bool
    {
        if (($possible & $satisfying) === 0) {
            return false;
        }
        if (($possible & ~$satisfying) === 0) {
            return true;
        }
        return null;
    }

    /**
     * Version ids are doubled so that the version strings `M` and `M.m` of version_compare(),
     * which are below every `M.m.p`, can be placed between two version ids.
     *
     * @return array{0:int,1:int} the lowest and highest targeted PHP_VERSION_ID, doubled
     */
    private static function doubledVersionIdRange(): array
    {
        $min = Config::get_closest_minimum_target_php_version_id();
        $max = Config::get_closest_target_php_version_id();
        // PHP 8.6 is the newest version Phan knows, so treat it as "8.6 or newer".
        return [2 * $min, $max >= 80600 ? \PHP_INT_MAX : 2 * ($max + 99)];
    }

    /**
     * @return ?int 2 * $value, or null if that does not fit in an int
     */
    private static function double(int $value): ?int
    {
        return $value <= \intdiv(\PHP_INT_MAX, 2) && $value >= \intdiv(\PHP_INT_MIN, 2) ? 2 * $value : null;
    }

    /**
     * @param int $low the lowest possible value (doubled)
     * @param int $high the highest possible value (doubled)
     * @param int $other the value compared with (doubled, odd values are never equal to the version)
     * @return int the bit mask of possible results of comparing a value in low..high with $other
     */
    private static function possibleComparisons(int $low, int $high, int $other): int
    {
        $result = 0;
        if ($low < $other) {
            $result |= self::LESS;
        }
        if ($high > $other) {
            $result |= self::GREATER;
        }
        if ($low <= $other && $other <= $high && ($other & 1) === 0) {
            $result |= self::EQUAL;
        }
        return $result;
    }

    private static function possibleConstantComparisons(CodeBase $code_base, Context $context, Node $node, int $value): ?int
    {
        $name_node = $node->children['name'];
        if (!$name_node instanceof Node) {
            return null;
        }
        $name = $name_node->children['name'];
        if ($name !== 'PHP_VERSION_ID' && $name !== 'PHP_MAJOR_VERSION' && $name !== 'PHP_MINOR_VERSION') {
            return null;
        }
        $other = self::double($value);
        if ($other === null || !self::isGlobalConstant($code_base, $context, $name_node, $name)) {
            return null;
        }
        // All values are doubled (see doubledVersionIdRange()), so that equality is possible only for even values.
        if ($name === 'PHP_VERSION_ID') {
            [$low, $high] = self::doubledVersionIdRange();
            return self::possibleComparisons($low, $high, $other);
        }
        $min = Config::get_closest_minimum_target_php_version_id();
        $max = Config::get_closest_target_php_version_id();
        if ($name === 'PHP_MAJOR_VERSION') {
            return self::possibleComparisons(
                2 * \intdiv($min, 10000),
                $max >= 80600 ? \PHP_INT_MAX : 2 * \intdiv($max, 10000),
                $other
            );
        }
        // PHP_MINOR_VERSION
        if ($max >= 80600 || \intdiv($min, 10000) !== \intdiv($max, 10000)) {
            return null;
        }
        return self::possibleComparisons(2 * (\intdiv($min, 100) % 100), 2 * (\intdiv($max, 100) % 100), $other);
    }

    /**
     * Checks that an unqualified or fully qualified constant name refers to the global constant $name.
     * (Called only after the name was compared, so it adds nothing for other constants.)
     */
    private static function isGlobalConstant(CodeBase $code_base, Context $context, Node $name_node, string $name): bool
    {
        $flags = $name_node->flags;
        if ($flags === ast\flags\NAME_FQ) {
            return true;
        }
        if ($flags !== ast\flags\NAME_NOT_FQ || $context->hasNamespaceMapFor(ast\flags\USE_CONST, $name)) {
            // namespace\PHP_VERSION_ID, or `use const Other\PHP_VERSION_ID;`
            return false;
        }
        $namespace = $context->getNamespace();
        if ($namespace === '' || $namespace === '\\') {
            return true;
        }
        try {
            // An unqualified name refers to a constant of the namespace if it is declared.
            return !$code_base->hasGlobalConstantWithFQSEN(FullyQualifiedGlobalConstantName::make($namespace, $name));
        } catch (FQSENException) {
            return false;
        }
    }

    /**
     * Checks that a function name refers to the global function version_compare().
     */
    private static function isGlobalVersionCompare(CodeBase $code_base, Context $context, Node $name_node, string $name): bool
    {
        $flags = $name_node->flags;
        if ($flags === ast\flags\NAME_FQ) {
            return true;
        }
        if ($flags !== ast\flags\NAME_NOT_FQ || $context->hasNamespaceMapFor(ast\flags\USE_FUNCTION, $name)) {
            return false;
        }
        $namespace = $context->getNamespace();
        if ($namespace === '' || $namespace === '\\') {
            return true;
        }
        try {
            return !$code_base->hasFunctionWithFQSEN(FullyQualifiedFunctionName::make($namespace, $name));
        } catch (FQSENException) {
            return false;
        }
    }

    /**
     * @param int $results the bit mask of possible results of version_compare() (LESS for -1, EQUAL for 0, GREATER for 1)
     * @return int the bit mask of possible results of comparing the result of version_compare() with $value
     */
    private static function possibleComparisonsWithResultSet(int $results, int $value): int
    {
        $possible = 0;
        foreach ([self::LESS => -1, self::EQUAL => 0, self::GREATER => 1] as $bit => $result) {
            if ($results & $bit) {
                if ($result < $value) {
                    $possible |= self::LESS;
                } elseif ($result > $value) {
                    $possible |= self::GREATER;
                } else {
                    $possible |= self::EQUAL;
                }
            }
        }
        return $possible;
    }

    /**
     * Checks a call to `version_compare(PHP_VERSION, '<version>'[, '<operator>'])`.
     *
     * @param bool $with_operator true for the form with 3 arguments (returning a bool), false for the form with 2 arguments
     * @return ?array{0:int,1:int} the bit mask of possible results of comparing PHP_VERSION with the version,
     *                              and (for $with_operator) the bit mask of results for which the operator is true
     */
    private static function possibleVersionCompareResults(CodeBase $code_base, Context $context, Node $node, bool $with_operator): ?array
    {
        $name_node = $node->children['expr'];
        if (!$name_node instanceof Node || $name_node->kind !== ast\AST_NAME) {
            return null;
        }
        $name = $name_node->children['name'];
        if (!is_string($name) || \strcasecmp($name, 'version_compare') !== 0) {
            return null;
        }
        $args = $node->children['args']->children ?? null;
        if (!\is_array($args) || \count($args) !== ($with_operator ? 3 : 2)) {
            return null;
        }
        $first = $args[0] ?? null;
        $second = $args[1] ?? null;
        if (self::isPHPVersionConstant($code_base, $context, $first) && is_string($second)) {
            $version = $second;
            $reversed = false;
        } elseif (self::isPHPVersionConstant($code_base, $context, $second) && is_string($first)) {
            $version = $first;
            $reversed = true;
        } else {
            return null;
        }
        if (!self::isGlobalVersionCompare($code_base, $context, $name_node, $name)) {
            return null;
        }
        $other = self::doubledVersionIdFromString($version);
        if ($other === null) {
            return null;
        }
        [$low, $high] = self::doubledVersionIdRange();
        // PHP_VERSION can be a prerelease of the minimum version (e.g. '8.6.0-dev' or '8.6.0RC1' for PHP_VERSION_ID 80600),
        // which version_compare() puts below '8.6.0' and above '8.6' and '8.5.99'. One below the doubled id is between those.
        $possible = self::possibleComparisons($low - 1, $high, $other);
        if ($reversed) {
            // version_compare('8.0', PHP_VERSION) compares in the other direction.
            $possible = ($possible & self::EQUAL) | (($possible & self::LESS) ? self::GREATER : 0) | (($possible & self::GREATER) ? self::LESS : 0);
        }
        if (!$with_operator) {
            return [$possible, 0];
        }
        $operator = $args[2] ?? null;
        if (!is_string($operator)) {
            return null;
        }
        switch ($operator) {
            case '<':
            case 'lt':
                return [$possible, self::LESS];
            case '<=':
            case 'le':
                return [$possible, self::LESS | self::EQUAL];
            case '>':
            case 'gt':
                return [$possible, self::GREATER];
            case '>=':
            case 'ge':
                return [$possible, self::GREATER | self::EQUAL];
            case '==':
            case 'eq':
                return [$possible, self::EQUAL];
            case '!=':
            case '<>':
            case 'ne':
                return [$possible, self::LESS | self::GREATER];
        }
        return null;
    }

    /**
     * @param Node|string|int|float|null $node
     */
    private static function isPHPVersionConstant(CodeBase $code_base, Context $context, Node|string|int|float|null $node): bool
    {
        if (!$node instanceof Node || $node->kind !== ast\AST_CONST) {
            return false;
        }
        $name_node = $node->children['name'];
        return $name_node instanceof Node && $name_node->children['name'] === 'PHP_VERSION'
            && self::isGlobalConstant($code_base, $context, $name_node, 'PHP_VERSION');
    }

    /**
     * Converts the version string of version_compare() to a doubled version id.
     * 'M.m.p' is placed at the version id, 'M' and 'M.m' just below 'M.m.0' (version_compare('8.0.0', '8.0') is 1).
     * Other strings (e.g. '8.0.0-dev', '8.0.0RC1') are not supported.
     */
    private static function doubledVersionIdFromString(string $version): ?int
    {
        if (!\preg_match('/^(\d{1,2})(?:\.(\d{1,2})(?:\.(\d{1,2}))?)?$/D', $version, $matches)) {
            return null;
        }
        $id = 10000 * (int)$matches[1] + 100 * (int)($matches[2] ?? 0) + (int)($matches[3] ?? 0);
        return isset($matches[3]) ? 2 * $id : 2 * $id - 1;
    }
}

<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\Node;
use Phan\Config;

use function is_int;
use function is_string;

/**
 * Decides whether a condition that checks the PHP version (a version guard) is always true,
 * always false or undetermined for the PHP versions Phan analyzes for
 * (`minimum_target_php_version` to `target_php_version`).
 *
 * Recognized conditions (the leading backslash is optional, the operands can be in either order):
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
    public static function evaluate(Node|string|int|float|null $node): ?bool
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
                    return self::evaluateComparison($flags, $node->children['left'], $node->children['right']);
                case ast\flags\BINARY_BOOL_AND:
                    $left = self::evaluate($node->children['left']);
                    if ($left === false) {
                        return false;
                    }
                    $right = self::evaluate($node->children['right']);
                    if ($right === false) {
                        return false;
                    }
                    return $left && $right ? true : null;
                case ast\flags\BINARY_BOOL_OR:
                    $left = self::evaluate($node->children['left']);
                    if ($left === true) {
                        return true;
                    }
                    $right = self::evaluate($node->children['right']);
                    if ($right === true) {
                        return true;
                    }
                    return $left === false && $right === false ? false : null;
            }
            return null;
        }
        if ($kind === ast\AST_CALL) {
            $possible = self::possibleVersionCompareResults($node, true);
            if ($possible === null) {
                return null;
            }
            [$possible, $satisfying] = $possible;
            return self::decide($possible, $satisfying);
        }
        return null;
    }

    /**
     * @param Node|string|int|float|null $left
     * @param Node|string|int|float|null $right
     */
    private static function evaluateComparison(int $flags, Node|string|int|float|null $left, Node|string|int|float|null $right): ?bool
    {
        // Put the value being checked on the left and the integer on the right.
        if ($left instanceof Node) {
            $value = self::integerLiteral($right);
            if ($value === null) {
                return null;
            }
        } elseif ($right instanceof Node) {
            $value = self::integerLiteral($left);
            if ($value === null) {
                return null;
            }
            [$left, $flags] = [$right, self::flipComparison($flags)];
        } else {
            return null;
        }
        if ($left->kind === ast\AST_CONST) {
            $possible = self::possibleConstantComparisons($left, $value);
        } elseif ($left->kind === ast\AST_CALL) {
            // version_compare(PHP_VERSION, '8.0') < 0
            $result = self::possibleVersionCompareResults($left, false);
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

    private static function possibleConstantComparisons(Node $node, int $value): ?int
    {
        $name_node = $node->children['name'];
        if (!$name_node instanceof Node) {
            return null;
        }
        $name = $name_node->children['name'];
        switch ($name) {
            case 'PHP_VERSION_ID':
                [$low, $high] = self::doubledVersionIdRange();
                return self::possibleComparisons($low, $high, 2 * $value);
            case 'PHP_MAJOR_VERSION':
                $min = Config::get_closest_minimum_target_php_version_id();
                $max = Config::get_closest_target_php_version_id();
                return self::possibleComparisons(
                    \intdiv($min, 10000),
                    $max >= 80600 ? \PHP_INT_MAX : \intdiv($max, 10000),
                    $value
                );
            case 'PHP_MINOR_VERSION':
                $min = Config::get_closest_minimum_target_php_version_id();
                $max = Config::get_closest_target_php_version_id();
                if ($max >= 80600 || \intdiv($min, 10000) !== \intdiv($max, 10000)) {
                    return null;
                }
                return self::possibleComparisons(\intdiv($min, 100) % 100, \intdiv($max, 100) % 100, $value);
        }
        return null;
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
    private static function possibleVersionCompareResults(Node $node, bool $with_operator): ?array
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
        if (self::isPHPVersionConstant($first) && is_string($second)) {
            $version = $second;
            $reversed = false;
        } elseif (self::isPHPVersionConstant($second) && is_string($first)) {
            $version = $first;
            $reversed = true;
        } else {
            return null;
        }
        $other = self::doubledVersionIdFromString($version);
        if ($other === null) {
            return null;
        }
        [$low, $high] = self::doubledVersionIdRange();
        $possible = self::possibleComparisons($low, $high, $other);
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
    private static function isPHPVersionConstant(Node|string|int|float|null $node): bool
    {
        if (!$node instanceof Node || $node->kind !== ast\AST_CONST) {
            return false;
        }
        $name_node = $node->children['name'];
        return $name_node instanceof Node && $name_node->children['name'] === 'PHP_VERSION';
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

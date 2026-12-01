<?php

declare(strict_types=1);

namespace Phan\Tests\Library;

use Phan\Library\RegexKeyExtractor;

/**
 * Generates random regular expressions from the constructs that affect the groups of a pattern,
 * for comparing the keys that RegexKeyExtractor extracts with the keys that preg_match() actually produces.
 */
final class RegexPatternGenerator
{
    private const ATOMS = [
        'a', 'b', 'c', '.', '\\d', '\\(', '\\)', '\\[', '\\]', '\\\\', '\\#', '\\ ', '\\x{41}', '\\x28', '\\c(', '\\c)', '\\c[',
        '\\Q(x]\\E', '\\Q#)\\E', '\\E', '\\p{L}', '\\N', ' ', "\n", "\t", '#c(x)', "#c(x)\n", '#)', '\\1', '\\g{1}', '\\k<n>',
        '(?1)', '(?-1)', '(?&n)', '(?P>n)', '(?P=n)', '(*SKIP)', '(*PRUNE)', '(*ACCEPT)', '(*FAIL)', '(*MARK:m)', '(*:m)',
        '(*SKIP:m)', '(?C)', '(?C1)', '(?C"a)b")', '^', '$', '\\b', '[[:<:]]', '(?#c[(x)',
    ];

    private const CLASS_ITEMS = [
        'a', '(', ')', '#', ' ', '-', '\\]', '\\\\', '\\Q]#\\E', '\\Q\\E', '\\E', '[:alpha:]', '[:^digit:]', '[', 'x-z', '\\c]', '\\d', '[:a', ':]',
        "\n", '\\x{5d}',
    ];

    private const OPTIONS = ['(?x)', '(?-x)', '(?xx)', '(?^)', '(?^x)', '(?i)', '(?n)', '(?-n)', '(?im-x)', '(?J)', '(?s-n)', '(?)'];

    private const NAMES = ['n', 'm', 'x1'];

    /**
     * @return list<string> $count patterns (with delimiters and modifiers), from the seed $seed
     */
    public static function generate(int $seed, int $count): array
    {
        \mt_srand($seed);
        $patterns = [];
        for ($i = 0; $i < $count; $i++) {
            $prefix = \mt_rand(0, 9) === 0 ? ['(*UTF)', '(*LIMIT_MATCH=100)', '(*CR)', '(*NO_JIT)'][\mt_rand(0, 3)] : '';
            $modifiers = ['', '', 'x', 'x', 'n', 'xn', 'J', 'i'][\mt_rand(0, 7)];
            // (?:...)? matches an empty subject, so that preg_match() returns the keys of all groups with PREG_UNMATCHED_AS_NULL
            $patterns[] = '~' . $prefix . '(?:' . self::sequence(3) . ')?~' . $modifiers;
        }
        return $patterns;
    }

    /** @param list<string> $list */
    private static function pick(array $list): string
    {
        return $list[\mt_rand(0, \count($list) - 1)];
    }

    private static function sequence(int $depth): string
    {
        $result = '';
        $n = \mt_rand(1, 4);
        for ($i = 0; $i < $n; $i++) {
            $result .= self::item($depth);
            if (\mt_rand(0, 6) === 0) {
                $result .= '|';
            }
        }
        if (\mt_rand(0, 15) === 0) {
            // An unterminated \Q
            $result .= '\\Q(a)';
        }
        return $result;
    }

    private static function item(int $depth): string
    {
        $r = \mt_rand(0, 9);
        if ($r <= 2 || $depth <= 0) {
            $item = self::pick(self::ATOMS);
        } elseif ($r === 3) {
            $item = self::characterClass();
        } elseif ($r === 4) {
            $item = self::pick(self::OPTIONS);
        } else {
            $item = self::group($depth - 1);
        }
        if (\mt_rand(0, 4) === 0) {
            $item .= self::pick(['?', '*', '+', '{1,2}', '*?', '++']);
        }
        return $item;
    }

    private static function characterClass(): string
    {
        $result = '[';
        if (\mt_rand(0, 2) === 0) {
            $result .= '^';
        }
        if (\mt_rand(0, 3) === 0) {
            $result .= self::pick(['\\Q\\E', '\\E', ' ']);
        }
        if (\mt_rand(0, 2) === 0) {
            $result .= ']';
        }
        $n = \mt_rand(0, 3);
        for ($i = 0; $i < $n; $i++) {
            $result .= self::pick(self::CLASS_ITEMS);
        }
        return $result . ']';
    }

    private static function group(int $depth): string
    {
        $name = self::pick(self::NAMES);
        $body = self::sequence($depth);
        switch (\mt_rand(0, 21)) {
            case 0:
            case 1:
            case 2:
                return "($body)";
            case 3:
                return "(?:$body)";
            case 4:
                return '(?|' . $body . '|' . self::sequence($depth) . ')';
            case 5:
                return self::pick(['(?>', '(?=', '(?!', '(?<=', '(?<!', '(*pla:', '(*atomic:', '(*nla:']) . $body . ')';
            case 6:
                return "(?<$name>$body)";
            case 7:
                return "(?'$name'$body)";
            case 8:
                return "(?P<$name>$body)";
            case 9:
            case 10:
                return self::pick(['(?x:', '(?-x:', '(?xx:', '(?^:', '(?^x:', '(?n:', '(?-n:', '(?i-x:', '(?:']) . $body . ')';
            case 11:
                return self::pick(['(?(1)', '(?(<n>)', "(?('n')", '(?(R)', '(?(DEFINE)', '(?(n)', '(?(R1)', '(?(-1)'])
                    . $body . (\mt_rand(0, 1) ? '|' . self::sequence($depth) : '') . ')';
            case 12:
                return '(?(' . self::pick(['?=', '?!', '?<=', '*pla:']) . self::sequence($depth) . ')' . $body . '|' . self::sequence($depth) . ')';
            case 13:
                return "(?#$name($name)";
            default:
                return self::item($depth);
        }
    }

    /**
     * Compares the keys extracted from each of the patterns with the keys of preg_match().
     *
     * @param list<string> $patterns
     * @return array{valid:int,fallback:int,mismatches:list<array{0:string,1:list<int|string>,2:list<int|string>}>}
     */
    public static function compare(array $patterns): array
    {
        $valid = 0;
        $fallback = 0;
        $mismatches = [];
        foreach ($patterns as $pattern) {
            $result = @\preg_match($pattern, '', $matches, \PREG_UNMATCHED_AS_NULL);
            if ($result !== 1) {
                // PHP rejects the pattern, or it does not match an empty string
                continue;
            }
            $valid++;
            $expected = \array_keys($matches);
            try {
                $actual = \array_keys(RegexKeyExtractor::getKeys($pattern));
            } catch (\InvalidArgumentException) {
                $fallback++;
                continue;
            }
            if ($expected !== $actual) {
                $mismatches[] = [$pattern, $expected, $actual];
            }
        }
        return ['valid' => $valid, 'fallback' => $fallback, 'mismatches' => $mismatches];
    }
}

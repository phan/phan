<?php

declare(strict_types=1);

namespace Phan\Tests\Library;

use Phan\Library\RegexKeyExtractor;
use Phan\Tests\TestBase;

/**
 * Tests of RegexKeyExtractor
 */
final class RegexKeyExtractorTest extends TestBase
{
    /**
     * Test that $expected_keys are extracted from $regex
     *
     * @param string $regex a regular expression for preg_match
     * @param list<int|string> $expected_keys
     * @dataProvider getKeysProvider
     */
    public function testGetKeys(string $regex, array $expected_keys): void
    {
        $expected = self::toArraySet($expected_keys);
        $actual = RegexKeyExtractor::getKeys($regex);
        $this->assertSame($expected, $actual, "wrong patterns parsed for $regex");
    }

    /**
     * Test that the keys extracted from $regex are the keys that preg_match() actually produces,
     * in the same order.
     *
     * @param string $regex a regular expression for preg_match
     * @param string $subject a string matched by $regex
     * @dataProvider getKeysMatchingPHPProvider
     */
    public function testGetKeysMatchesPHP(string $regex, string $subject): void
    {
        $this->assertSame(1, \preg_match($regex, $subject, $matches, \PREG_UNMATCHED_AS_NULL), "expected $regex to match '$subject'");
        $expected = self::toArraySet(\array_keys($matches));
        $actual = RegexKeyExtractor::getKeys($regex);
        $this->assertSame($expected, $actual, "wrong patterns parsed for $regex");
    }

    /**
     * @return list<array{0:string,1:string}>
     */
    public static function getKeysMatchingPHPProvider(): array
    {
        return [
            ['/(?<=[\s(]|^)[!-]e:(?P<search>[0-9,]*)/', 'a !e:1,2'],
            ['/(?<!x)(?<word>[a-z]+)/', 'abc'],
            ['/(?=(a))(?!b)(a)/', 'a'],
            ['/(?:a)(b)/', 'ab'],
            ['/(?>a+)(b)/', 'aab'],
            ['/(?i)(a)/', 'A'],
            ['/(?i:(a)(?-i)b)(c)/', 'Abc'],
            ['/(?^)(a)/', 'a'],
            ['/(?#comment (with parens)(a)/', 'a'],
            ['/(?(1)a|b)(c)/', 'bc'],
            ['/(a)?(?(1)(b)|(c))/', 'ab'],
            ['/(?(?=(x))x|(y))/', 'y'],
            ['/(?(<n>)a|b)(?<n>c)/', 'bc'],
            ['/(?|(a)|(b)(c))(d)/', 'bcd'],
            ['/(?|(?<x>a)|(?<x>b))(d)/', 'bd'],
            ["/(?'q'a)(b)/", 'ab'],
            ['/(?P<n>a)(?P=n)(?P>n)/', 'aaa'],
            ['/(a|b(?R)?)(c)/', 'bac'],
            ['/(a)(?1)(?-1)(?+1)(b)/', 'aaabb'],
            ['/(?<n>a)(?&n)/', 'aa'],
            ['/[(](a)[^)]\((b)\)/', '(ax(b)'],
            ['/[]()](a)[^]()](b)/', ')axb'],
            ['/[[:alpha:](](a)/', '(a'],
            ['/\Q(x)\E(a)/', '(x)a'],
            ['/(*UTF8)(a)(*SKIP)(*PRUNE)/', 'a'],
            ['/(*pla:(a))(a)/', 'a'],
            ["/(a) # comment (x)\n (b)/x", 'ab'],
            ['/#(a)/', '#a'],
            ['{(a)\}}', 'a}'],
            ["/(?-x:#(?<hash>a)\n)(?<tail>b)/x", "#a\nb"],
            ['/(?x)(?-x)#(a)/', '#a'],
            ["/(?:(?x)# (b)\n)#(a)/", '#a'],
            ['/(?xx)[ ]#](a)/', ']a'],
            ['/(?^x:(?^)#(a))/', '#a'],
            ['/(?n)(a)(?<n>b)(?-n:(c))/', 'abc'],
            ["/[\\Q]#\\E](a)\n(b)/x", ']ab'],
            ['/[^\Q\E]](a)/', 'xa'],
            ['/[[:<:]](a)/', 'a'],
            ['/[[:alpha:]#](a)/x', '#a'],
            ['/(a)#(b)/x', 'a'],
            ['/(?J)(?<n>a)|(?<n>b)/', 'b'],
            ["/\\c((a)/", 'ha'],
            ['/(a)\Q(b)/', 'a(b)'],
            ['(\((a)\))', '(a)'],
        ];
    }

    /**
     * @return list<array{0:string,1:list<int|string>}>
     */
    public static function getKeysProvider(): array
    {
        return [
            ['//',          [0]],
            ['/\(a\)/',     [0]],
            ['/\(a\)/i',    [0]],
            ['()',          [0]],
            ['/(a)/',       [0, 1]],
            ['((a(b?)))',   [0, 1, 2]],
        ];
    }

    /**
     * Compares the keys extracted from a few hundred generated patterns with the keys that preg_match() produces.
     * (RegexPatternGenerator generates the same patterns for the same seed. Run it with more seeds and patterns to look for more mismatches.)
     */
    public function testGeneratedPatternsMatchPHP(): void
    {
        $result = RegexPatternGenerator::compare(RegexPatternGenerator::generate(1, 400));
        // (Some of the patterns are not valid, or not valid for the PCRE2 version of this PHP version)
        $this->assertGreaterThan(80, $result['valid']);
        $this->assertSame([], $result['mismatches']);
    }

    /**
     * @param list<int|string> $list
     * @return array<int|string,true>
     */
    private static function toArraySet(array $list): array
    {
        $set = [];
        foreach ($list as $key) {
            $set[$key] = true;
        }
        return $set;
    }
}

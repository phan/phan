<?php

declare(strict_types=1);

namespace Phan\Library;

use InvalidArgumentException;

use function strlen;
use function strpos;

/**
 * This determines the offsets and group names of the matches of a regular expression (the keys of `$matches` of `preg_match()`).
 *
 * This scans the pattern the way PCRE2 parses it, as far as that affects the capturing groups:
 * escapes (including `\Q...\E`), character classes (including POSIX classes and a leading `]`), comments of the `x` option,
 * inline option settings (scoped to their group), and every kind of group.
 *
 * Anything that is not positively recognized makes getKeys() throw, so that the caller falls back to a generic type:
 * a wrong array shape is worse than no array shape.
 */
class RegexKeyExtractor
{
    /** The name of a group */
    private const NAME_REGEX = '[A-Za-z_][A-Za-z0-9_]*';

    /** The names of the PCRE2 alphabetic assertions and other groups such as `(*pla:...)`, which do not capture */
    private const ALPHA_ASSERTION_NAMES = [
        'pla' => true, 'plb' => true, 'nla' => true, 'nlb' => true, 'napla' => true, 'naplb' => true,
        'positive_lookahead' => true, 'positive_lookbehind' => true, 'negative_lookahead' => true, 'negative_lookbehind' => true,
        'non_atomic_positive_lookahead' => true, 'non_atomic_positive_lookbehind' => true,
        'atomic' => true, 'sr' => true, 'asr' => true, 'script_run' => true, 'atomic_script_run' => true,
    ];

    /**
     * The backtracking control verbs and the options at the start of a pattern that do not affect the groups or the keys.
     * (Not the newline conventions, which change where a comment of the `x` option ends, and not the verbs that set a mark,
     * which adds the key 'MARK' when the mark is reached)
     */
    private const VERB_NAMES = [
        'ACCEPT' => true, 'FAIL' => true, 'F' => true, 'COMMIT' => true, 'PRUNE' => true, 'SKIP' => true, 'THEN' => true,
        'UTF' => true, 'UTF8' => true, 'UCP' => true, 'NO_AUTO_POSSESS' => true, 'NO_DOTSTAR_ANCHOR' => true, 'NO_JIT' => true,
        'NO_START_OPT' => true, 'NOTEMPTY' => true, 'NOTEMPTY_ATSTART' => true, 'BSR_ANYCRLF' => true, 'BSR_UNICODE' => true,
    ];

    /** The options at the start of a pattern that take a number */
    private const LIMIT_VERB_NAMES = [
        'LIMIT_MATCH' => true, 'LIMIT_DEPTH' => true, 'LIMIT_HEAP' => true, 'LIMIT_RECURSION' => true,
    ];

    /**
     * @var string the inner pattern of the regular expression, followed by ')'
     */
    private $pattern;

    /**
     * @var int the length of $this->pattern
     */
    private $length;

    /**
     * @var int the byte offset in $this->pattern
     */
    private $offset = 0;

    /**
     * @var int the number of capturing groups seen so far
     */
    private $group_count = 0;

    /**
     * @var array<int,string> the names of the named capturing groups, by group number
     */
    private $group_names = [];

    /**
     * @var bool whether the `x` option is set: whitespace is ignored and '#' starts a comment
     */
    private $is_extended;

    /**
     * @var bool whether the `xx` option is set: also, a space or a tab in a character class is ignored
     */
    private $is_extended_more = false;

    /**
     * @var bool whether the `n` option is set: groups without names do not capture
     */
    private $is_no_auto_capture;

    private function __construct(string $pattern, bool $is_extended, bool $is_no_auto_capture)
    {
        $this->pattern = $pattern;
        $this->length = strlen($pattern);
        $this->is_extended = $is_extended;
        $this->is_no_auto_capture = $is_no_auto_capture;
    }

    /**
     * @param string|mixed $regex
     * @return array<string|int,true> the keys that would be parsed into $matches by preg_match, in the same order
     * @throws InvalidArgumentException if the regex could not be parsed by these heuristics
     */
    public static function getKeys(mixed $regex): array
    {
        if (!\is_string($regex)) {
            throw new InvalidArgumentException("regex is not a string");
        }
        [$inner_pattern, $modifiers] = self::extractInnerRegexPattern($regex);

        $matcher = new self(
            $inner_pattern . ')',
            strpos($modifiers, 'x') !== false,
            strpos($modifiers, 'n') !== false
        );
        $matcher->extractGroupBody(false);
        if ($matcher->offset !== strlen($inner_pattern) + 1) {
            throw new InvalidArgumentException("Could not parse the groups of '$inner_pattern'");
        }
        return $matcher->getMatchKeys();
    }

    /**
     * @return array<int|string,true> the keys of the matches: the number of each group, after its name if it has one.
     */
    private function getMatchKeys(): array
    {
        $keys = [0 => true];
        for ($i = 1; $i <= $this->group_count; $i++) {
            $name = $this->group_names[$i] ?? null;
            if ($name !== null) {
                $keys[$name] = true;
            }
            $keys[$i] = true;
        }
        return $keys;
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function fail(string $reason): never
    {
        throw new InvalidArgumentException($reason);
    }

    /**
     * Moves past the next $char, or fails if there is none.
     */
    private function consumeUntil(string $char): void
    {
        $end = strpos($this->pattern, $char, $this->offset);
        if ($end === false) {
            self::fail('Unparseable');
        }
        $this->offset = $end + 1;
    }

    /**
     * Moves past the text matching $regex (anchored at the current offset), or fails.
     */
    private function consumeRegex(string $regex): void
    {
        if (!\preg_match($regex, $this->pattern, $match, 0, $this->offset)) {
            self::fail('Unparseable');
        }
        $this->offset += strlen($match[0]);
    }

    /**
     * Extracts the groups nested in the body of a group, up to and including the closing ')'.
     * Called with $this->offset just after the start of the group.
     *
     * @param bool $is_branch_reset whether this is a branch reset group (?|...),
     *                              where each alternative numbers its groups from the same starting number.
     */
    private function extractGroupBody(bool $is_branch_reset): void
    {
        // An option setting such as (?x) applies until the end of the group that contains it.
        $is_extended = $this->is_extended;
        $is_extended_more = $this->is_extended_more;
        $is_no_auto_capture = $this->is_no_auto_capture;

        $pattern = $this->pattern;
        $start_group_count = $this->group_count;
        $max_group_count = $start_group_count;
        while ($this->offset < $this->length) {
            $c = $pattern[$this->offset++];
            switch ($c) {
                case '\\':
                    $this->skipEscape();
                    break;
                case '[':
                    $this->skipCharacterClass();
                    break;
                case '#':
                    if ($this->is_extended) {
                        $this->skipExtendedComment();
                    }
                    break;
                case '|':
                    if ($is_branch_reset) {
                        $max_group_count = \max($max_group_count, $this->group_count);
                        $this->group_count = $start_group_count;
                    }
                    break;
                case ')':
                    if ($is_branch_reset) {
                        $this->group_count = \max($max_group_count, $this->group_count);
                    }
                    $this->is_extended = $is_extended;
                    $this->is_extended_more = $is_extended_more;
                    $this->is_no_auto_capture = $is_no_auto_capture;
                    return;
                case '(':
                    $this->extractGroup();
                    break;
            }
        }
        self::fail('Reached the end of the pattern before the end of the group');
    }

    /**
     * Skips over an escape sequence. Called with $this->offset just after the backslash.
     */
    private function skipEscape(): void
    {
        $c = $this->pattern[$this->offset] ?? '';
        if ($c === 'Q') {
            // Quoted literal text \Q...\E, which ends at the end of the pattern if there is no \E
            $end = strpos($this->pattern, '\\E', $this->offset + 1);
            // (For an unterminated \Q, continue at the ')' that was added after the pattern)
            $this->offset = $end !== false ? $end + 2 : $this->length - 1;
            return;
        }
        if ($c === 'c') {
            // \c followed by any character, e.g. \c(
            $this->offset += 2;
            return;
        }
        // Other escapes are a backslash and a character, followed by characters that cannot be '(', ')', '[', '#' or '\'
        // (\x{41}, \p{L}, \g{-1}, \k<name>, ...)
        $this->offset++;
    }

    /**
     * Skips over a comment of the `x` option, which ends at a newline.
     * Called with $this->offset just after the '#'.
     */
    private function skipExtendedComment(): void
    {
        $end = strpos($this->pattern, "\n", $this->offset);
        $comment_end = $end !== false ? $end : $this->length - 1;
        if (strpos(\substr($this->pattern, $this->offset, $comment_end - $this->offset), "\r") !== false) {
            // This would end the comment for some newline conventions.
            self::fail('Carriage return in a comment');
        }
        // (A comment that is not ended continues to the end of the pattern: continue at the ')' that was added after the pattern)
        $this->offset = $end !== false ? $end + 1 : $this->length - 1;
    }

    /**
     * Skips over a character class such as [a-z()], [^]x], [\Q]\E], or [[:alpha:]]
     * Called with $this->offset just after the '['.
     */
    private function skipCharacterClass(): void
    {
        $pattern = $this->pattern;
        if (\substr_compare($pattern, '[:<:]]', $this->offset, 6) === 0 || \substr_compare($pattern, '[:>:]]', $this->offset, 6) === 0) {
            // [[:<:]] and [[:>:]] are word boundaries
            $this->offset += 6;
            return;
        }
        // At the start of a class, PCRE2 skips \E, \Q\E, a '^', and (with `xx`) spaces and tabs.
        // A ']' after those is a literal.
        $is_negated = false;
        while (true) {
            if (\substr_compare($pattern, '\\E', $this->offset, 2) === 0) {
                $this->offset += 2;
            } elseif (\substr_compare($pattern, '\\Q\\E', $this->offset, 4) === 0) {
                $this->offset += 4;
            } elseif (!$is_negated && ($pattern[$this->offset] ?? '') === '^') {
                $is_negated = true;
                $this->offset++;
            } elseif ($this->is_extended_more && \in_array($pattern[$this->offset] ?? '', [' ', "\t"], true)) {
                $this->offset++;
            } else {
                break;
            }
        }
        if (($pattern[$this->offset] ?? '') === ']') {
            $this->offset++;
        }
        while ($this->offset < $this->length) {
            $c = $pattern[$this->offset++];
            if ($c === '\\') {
                $next = $pattern[$this->offset] ?? '';
                if ($next === 'Q') {
                    $end = strpos($pattern, '\\E', $this->offset + 1);
                    if ($end === false) {
                        throw new InvalidArgumentException('Unterminated \\Q in a character class');
                    }
                    $this->offset = $end + 2;
                } elseif ($next === 'c') {
                    $this->offset += 2;
                } else {
                    $this->offset++;
                }
                continue;
            }
            if ($c === '[') {
                $terminator = $pattern[$this->offset] ?? '';
                if ($terminator === ':' || $terminator === '.' || $terminator === '=') {
                    $end = $this->findEndOfPosixClass($this->offset);
                    if ($end !== null) {
                        if ($terminator !== ':') {
                            self::fail('Unsupported POSIX collating element');
                        }
                        $this->offset = $end + 2;
                    }
                }
                continue;
            }
            if ($c === ']') {
                return;
            }
        }
        self::fail('Unterminated character class');
    }

    /**
     * Returns the offset of the ':' of ':]' that ends a POSIX class such as [:alpha:] that starts at $start (the offset of the first ':'),
     * or null if PCRE2 does not see a POSIX class there (the same as check_posix_syntax() of PCRE2).
     */
    private function findEndOfPosixClass(int $start): ?int
    {
        $pattern = $this->pattern;
        $terminator = $pattern[$start];
        // (The last character of $this->pattern is the ')' that was added after the pattern)
        $end = $this->length - 1;
        for ($i = $start + 1; $end - $i >= 2; $i++) {
            $c = $pattern[$i];
            if ($c === '\\' && ($pattern[$i + 1] === ']' || $pattern[$i + 1] === '\\')) {
                $i++;
            } elseif (($c === '[' && $pattern[$i + 1] === $terminator) || $c === ']') {
                return null;
            } elseif ($c === $terminator && $pattern[$i + 1] === ']') {
                return $i;
            }
        }
        return null;
    }

    /**
     * Called with $this->offset just after the '(' that opens a group.
     */
    private function extractGroup(): void
    {
        $pattern = $this->pattern;
        $c = $pattern[$this->offset] ?? '';
        if ($c === '*') {
            $this->extractVerb();
            return;
        }
        if ($c !== '?') {
            // A group without a name, which captures unless the `n` option is set
            if (!$this->is_no_auto_capture) {
                $this->group_count++;
            }
            $this->extractGroupBody(false);
            return;
        }
        $c = $pattern[++$this->offset] ?? '';
        switch ($c) {
            case ':':  // non-capturing group
            case '>':  // atomic group
            case '=':  // lookahead
            case '!':  // negative lookahead
            case '*':  // non-atomic lookahead
                $this->offset++;
                $this->extractGroupBody(false);
                return;
            case '|':
                // Branch reset group
                $this->offset++;
                $this->extractGroupBody(true);
                return;
            case '<':
                $next = $pattern[$this->offset + 1] ?? '';
                if ($next === '=' || $next === '!' || $next === '*') {
                    // lookbehind, negative lookbehind, non-atomic lookbehind
                    $this->offset += 2;
                    $this->extractGroupBody(false);
                    return;
                }
                $this->offset++;
                $this->extractNamedGroup('>');
                return;
            case "'":
                $this->offset++;
                $this->extractNamedGroup("'");
                return;
            case 'P':
                $next = $pattern[$this->offset + 1] ?? '';
                if ($next === '<') {
                    $this->offset += 2;
                    $this->extractNamedGroup('>');
                    return;
                }
                // (?P=name) is a backreference, (?P>name) is a subroutine call
                $this->consumeRegex('/\GP[=>]' . self::NAME_REGEX . '\)/');
                return;
            case '#':
                // A comment, which cannot contain ')'
                $this->consumeUntil(')');
                return;
            case '(':
                $this->extractConditionalGroup();
                return;
            case 'C':
                $this->skipCallout();
                return;
        }
        if (\preg_match('/\G(?:R|[-+]?[0-9]+|&' . self::NAME_REGEX . ')\)/', $pattern, $match, 0, $this->offset)) {
            // Recursion (?R) and subroutine calls (?1), (?-1), (?+1), (?&name)
            $this->offset += strlen($match[0]);
            return;
        }
        $this->extractOptionSetting();
    }

    /**
     * Extracts a group with a name, (?<name>...), (?'name'...), or (?P<name>...)
     * Called with $this->offset at the start of the name.
     */
    private function extractNamedGroup(string $end_char): void
    {
        if (!\preg_match('/\G(' . self::NAME_REGEX . ')' . \preg_quote($end_char, '/') . '/', $this->pattern, $match, 0, $this->offset)) {
            self::fail('Unparseable group name');
        }
        $this->offset += strlen($match[0]);
        // (A group with a name captures even with the `n` option)
        $this->group_count++;
        // (In a branch reset group, the same group can be named in more than one alternative)
        $this->group_names[$this->group_count] ??= $match[1];
        $this->extractGroupBody(false);
    }

    /**
     * Extracts a conditional group (?(condition)yes|no), which does not capture.
     * Called with $this->offset at the '(' of the condition.
     */
    private function extractConditionalGroup(): void
    {
        $pattern = $this->pattern;
        $this->offset++;
        if (\preg_match('/\G(?:\?(?:=|!|<=|<!)|\*[a-z_]+:)/', $pattern, $unused_match, 0, $this->offset)) {
            // The condition is an assertion, which may contain capturing groups
            $this->extractGroup();
        } else {
            // The condition is a group number or name, or a check for recursion, or DEFINE, or a version check
            $this->consumeRegex('/\G(?:[-+]?[0-9]+|<' . self::NAME_REGEX . '>|\'' . self::NAME_REGEX . '\'|R[0-9]*|R&' . self::NAME_REGEX
                . '|DEFINE|VERSION>?=[0-9]+(?:\.[0-9]+)?|' . self::NAME_REGEX . ')\)/');
        }
        $this->extractGroupBody(false);
    }

    /**
     * Skips over a callout (?C), (?C1) or (?C"text"). Called with $this->offset at the 'C'.
     */
    private function skipCallout(): void
    {
        $pattern = $this->pattern;
        $this->offset++;
        $delimiter = $pattern[$this->offset] ?? '';
        $end_delimiter = $delimiter === '{' ? '}' : $delimiter;
        if ($delimiter !== '' && strpos('`\'"^%#${', $delimiter) !== false) {
            // A string, in which a doubled delimiter is a literal delimiter
            $i = $this->offset + 1;
            while (true) {
                $end = strpos($pattern, $end_delimiter, $i);
                if ($end === false) {
                    throw new InvalidArgumentException('Unterminated callout string');
                }
                if (($pattern[$end + 1] ?? '') === $end_delimiter) {
                    $i = $end + 2;
                    continue;
                }
                $this->offset = $end + 1;
                break;
            }
            $this->consumeRegex('/\G\)/');
            return;
        }
        $this->consumeRegex('/\G[0-9]*\)/');
    }

    /**
     * Extracts an option setting such as (?i), (?x), (?-x), (?xx), (?im-sx), (?^), (?^x), or a group with options, (?x:...)
     * Called with $this->offset just after the '?'.
     */
    private function extractOptionSetting(): void
    {
        if (!\preg_match('/\G(\^)?([imnsxUJ]*)(?:(-)([imnsxUJ]*))?([):])/', $this->pattern, $match, 0, $this->offset)) {
            self::fail('Support for this group is not implemented');
        }
        [$all, $reset, $set, $hyphen, $unset, $end] = $match;
        if ($reset !== '' && $hyphen !== '') {
            self::fail('Invalid option setting');
        }
        $this->offset += strlen($all);
        $old_is_extended = $this->is_extended;
        $old_is_extended_more = $this->is_extended_more;
        $old_is_no_auto_capture = $this->is_no_auto_capture;
        if ($reset !== '') {
            // (?^) unsets the options i, m, n, s, and x
            $this->is_extended = false;
            $this->is_extended_more = false;
            $this->is_no_auto_capture = false;
        }
        $x_count = \substr_count($set, 'x');
        if ($x_count > 0) {
            $this->is_extended = true;
            if ($x_count > 1) {
                $this->is_extended_more = true;
            }
        }
        if (strpos($set, 'n') !== false) {
            $this->is_no_auto_capture = true;
        }
        if (strpos($unset, 'x') !== false) {
            // Unsetting x also unsets xx
            $this->is_extended = false;
            $this->is_extended_more = false;
        }
        if (strpos($unset, 'n') !== false) {
            $this->is_no_auto_capture = false;
        }
        if ($end === ')') {
            // The options apply to the rest of the enclosing group (extractGroupBody() restores them at its end)
            return;
        }
        // A group with options (?x:...): the options apply in the group
        $this->extractGroupBody(false);
        $this->is_extended = $old_is_extended;
        $this->is_extended_more = $old_is_extended_more;
        $this->is_no_auto_capture = $old_is_no_auto_capture;
    }

    /**
     * Extracts a backtracking control verb such as (*SKIP), an option at the start of the pattern such as (*UTF),
     * or a PCRE2 alphabetic assertion such as (*pla:...).
     * Called with $this->offset at the '*'.
     */
    private function extractVerb(): void
    {
        $pattern = $this->pattern;
        $this->offset++;
        \preg_match('/\G([A-Za-z_][A-Za-z0-9_]*|)(=[0-9]+)?/', $pattern, $match, 0, $this->offset);
        $name = $match[1] ?? '';
        $has_number = ($match[2] ?? '') !== '';
        $this->offset += strlen($match[0] ?? '');
        $next = $pattern[$this->offset] ?? '';
        if ($next === ':') {
            if (!$has_number && isset(self::ALPHA_ASSERTION_NAMES[$name])) {
                $this->offset++;
                $this->extractGroupBody(false);
                return;
            }
            if ($name === 'SKIP') {
                // (*SKIP:name) does not set a mark
                $this->consumeUntil(')');
                return;
            }
            // (*MARK:name), (*:name), (*PRUNE:name), ... set a mark, which adds the key 'MARK' if it is reached.
            self::fail('Unsupported verb with a name');
        }
        if ($next === ')') {
            if ($has_number ? isset(self::LIMIT_VERB_NAMES[$name]) : isset(self::VERB_NAMES[$name])) {
                $this->offset++;
                return;
            }
        }
        self::fail('Unsupported verb');
    }

    /**
     * Extracts everything between the pattern delimiters, and the modifiers after the end delimiter, as PHP does.
     * @return array{0:string,1:string}
     * @throws InvalidArgumentException if the delimiters are invalid
     */
    private static function extractInnerRegexPattern(string $pattern): array
    {
        $pattern = \ltrim($pattern, " \t\n\r\v\f");
        $length = strlen($pattern);
        if ($length === 0) {
            self::fail('Empty regex');
        }
        $start_chr = $pattern[0];
        if (\ctype_alnum($start_chr) || $start_chr === '\\' || $start_chr === "\0") {
            self::fail('Invalid delimiter');
        }
        $i = strpos('([{<', $start_chr);
        $end_chr = $i !== false ? ')]}>'[$i] : $start_chr;
        $depth = 1;
        for ($end_pos = 1; $end_pos < $length; $end_pos++) {
            $c = $pattern[$end_pos];
            if ($c === '\\' && $end_pos + 1 < $length) {
                $end_pos++;
                continue;
            }
            if ($c === $end_chr) {
                if (--$depth === 0) {
                    break;
                }
            } elseif ($i !== false && $c === $start_chr) {
                $depth++;
            }
        }
        if ($end_pos >= $length) {
            self::fail("Failed to find match for '$start_chr'");
        }
        return [\substr($pattern, 1, $end_pos - 1), \substr($pattern, $end_pos + 1)];
    }
}

<?php

declare(strict_types=1);

namespace Phan\Library;

use InvalidArgumentException;

use function strlen;
use function strpos;

/**
 * This contains a heuristic for guessing the offsets and groups that are possible for a given regular expression.
 *
 * This may not be aware of all edge cases.
 */
class RegexKeyExtractor
{
    /**
     * @var string the inner pattern of the regular expression
     */
    private $pattern;

    /**
     * @var int the byte offset in $this->pattern
     */
    private $offset = 0;

    /**
     * @var associative-array<string|int,true> the offsets or names of patterns
     */
    private $matches = [];

    /**
     * @var bool whether the 'x' modifier was used, making '#' start a comment
     */
    private $is_extended;

    private function __construct(string $pattern, bool $is_extended)
    {
        $this->pattern = $pattern;
        $this->is_extended = $is_extended;
    }

    /**
     * @param string|mixed $regex
     * @return array<string|int,true> the best guess at the keys that would be parsed into $matches by preg_match, based on the regex and flags passed to preg_match
     * @throws InvalidArgumentException if the regex could not be parsed by these heuristics
     */
    public static function getKeys(mixed $regex): array
    {
        if (!\is_string($regex)) {
            throw new InvalidArgumentException("regex is not a string");
        }
        [$inner_pattern, $modifiers] = self::extractInnerRegexPattern($regex);

        $matcher = new self($inner_pattern . ')', strpos($modifiers, 'x') !== false);
        // Group 0 is the full match
        $matcher->matches[] = true;
        $matcher->extractGroupBody(false);
        $expected_length = strlen($inner_pattern);
        $parsed_length = $matcher->offset - 1;

        if ($parsed_length !== $expected_length) {
            throw new InvalidArgumentException("Only matched $parsed_length of $expected_length for '$inner_pattern'");
        }
        return $matcher->getMatchKeys();
    }

    private function consumeUntil(string $next_char): void
    {
        $end = strpos($this->pattern, $next_char, $this->offset);
        if ($end === false) {
            throw new InvalidArgumentException('Unparseable');
        }
        $this->offset = $end + 1;
    }

    /**
     * Called with $this->offset just after the '(' that opens a group.
     * @throws InvalidArgumentException if an invalid pattern was seen
     */
    private function extractGroup(): void
    {
        $pattern = $this->pattern;
        $c = $pattern[$this->offset] ?? '';
        if ($c === '*') {
            // Backtracking control verbs such as (*SKIP), (*MARK:name), (*UTF8),
            // or PCRE2 alphabetic assertions such as (*pla:...) and (*atomic:...)
            $this->offset++;
            $name_length = \strspn($pattern, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_', $this->offset);
            $name = \substr($pattern, $this->offset, $name_length);
            $this->offset += $name_length;
            if (($pattern[$this->offset] ?? '') === ':' && $name !== '' && \strtolower($name) === $name) {
                // An alphabetic assertion: a non-capturing group that may contain capturing groups.
                $this->offset++;
                $this->extractGroupBody(false);
                return;
            }
            $this->consumeUntil(')');
            return;
        }
        if ($c !== '?') {
            // A plain capturing group
            $this->matches[] = true;
            $this->extractGroupBody(false);
            return;
        }
        $c = $pattern[++$this->offset] ?? '';
        switch ($c) {
            case ':':  // non-capturing group
            case '=':  // lookahead
            case '!':  // negative lookahead
            case '>':  // atomic group
                $this->offset++;
                $this->extractGroupBody(false);
                return;
            case '<':
                $next = $pattern[$this->offset + 1] ?? '';
                if ($next === '=' || $next === '!') {
                    // lookbehind or negative lookbehind
                    $this->offset += 2;
                    $this->extractGroupBody(false);
                    return;
                }
                $this->extractNamedGroup('>');
                return;
            case "'":
                $this->extractNamedGroup("'");
                return;
            case 'P':
                $next = $pattern[++$this->offset] ?? '';
                if ($next === '<') {
                    $this->extractNamedGroup('>');
                    return;
                }
                if ($next === '=' || $next === '>') {
                    // (?P=name) is a backreference, (?P>name) is a subroutine call
                    $this->consumeUntil(')');
                    return;
                }
                throw new InvalidArgumentException('Unparseable named pattern');
            case '#':
                // A comment, which cannot contain ')'
                $this->consumeUntil(')');
                return;
            case '|':
                // Branch reset group
                $this->offset++;
                $this->extractGroupBody(true);
                return;
            case '(':
                // Conditional group (?(condition)yes|no). The group itself does not capture.
                if (($pattern[$this->offset + 1] ?? '') === '?' || ($pattern[$this->offset + 1] ?? '') === '*') {
                    // The condition is an assertion, which may contain capturing groups
                    $this->offset++;
                    $this->extractGroup();
                } else {
                    // The condition is a group number, name, or recursion check
                    $this->consumeUntil(')');
                }
                $this->extractGroupBody(false);
                return;
            case 'R':
            case '&':
            case '+':
            case 'C':
                // Recursion (?R), subroutine calls (?&name)/(?+1), callouts (?C1)
                $this->consumeUntil(')');
                return;
        }
        if (\ctype_digit($c) || ($c === '-' && \ctype_digit($pattern[$this->offset + 1] ?? ''))) {
            // Subroutine calls such as (?1) and (?-1)
            $this->consumeUntil(')');
            return;
        }
        // Internal option setting such as (?i), (?-i), (?i:...), (?^)
        $flags_length = \strspn($pattern, 'imsxUXJ^-', $this->offset);
        if ($flags_length === 0) {
            throw new InvalidArgumentException('Support for complex patterns is not implemented');
        }
        $this->offset += $flags_length;
        $c = $pattern[$this->offset++] ?? '';
        if ($c === ')') {
            return;
        }
        if ($c === ':') {
            $this->extractGroupBody(false);
            return;
        }
        // e.g. (?n), which disables numbered captures, is not supported
        throw new InvalidArgumentException('Unparseable internal option setting');
    }

    /**
     * Extracts a named group such as (?<name>...), (?'name'...), or (?P<name>...)
     * Called with $this->offset at the character before the name.
     */
    private function extractNamedGroup(string $end_char): void
    {
        $old_offset = $this->offset++;
        $this->consumeUntil($end_char);
        // NOTE: Subpattern names must not be the empty strings, and must start with non-digits,
        // PregRegexPlugin would tell the user that.
        // Add both a named subgroup and a positional subgroup, in the order preg_match uses.
        $this->matches[\substr($this->pattern, $old_offset + 1, $this->offset - $old_offset - 2)] = true;
        $this->matches[] = true;
        $this->extractGroupBody(false);
    }

    /**
     * Extracts the groups nested in the body of a group, up to and including the closing ')'.
     *
     * @param bool $is_branch_reset whether this is a branch reset group (?|...),
     *                              where each alternative numbers its groups from the same starting number.
     * @throws InvalidArgumentException if an invalid pattern was seen
     */
    private function extractGroupBody(bool $is_branch_reset): void
    {
        $pattern = $this->pattern;
        $original_matches = $this->matches;
        $possible_matches = $original_matches;
        $len = strlen($pattern);
        while ($this->offset < $len) {
            $c = $pattern[$this->offset++];
            switch ($c) {
                case '\\':
                    if (($pattern[$this->offset] ?? '') === 'Q') {
                        // Skip over quoted literal text \Q...\E
                        $end = strpos($pattern, '\\E', $this->offset);
                        if ($end === false) {
                            throw new InvalidArgumentException('Unterminated \\Q');
                        }
                        $this->offset = $end + 2;
                        break;
                    }
                    // Skip over escaped characters
                    $this->offset++;
                    break;
                case '[':
                    $this->skipCharacterClass();
                    break;
                case '#':
                    if ($this->is_extended) {
                        // A comment until the end of the line in extended mode
                        $end = strpos($pattern, "\n", $this->offset);
                        if ($end === false) {
                            throw new InvalidArgumentException('Unterminated comment');
                        }
                        $this->offset = $end + 1;
                    }
                    break;
                case '|':
                    if ($is_branch_reset) {
                        $possible_matches += $this->matches;
                        $this->matches = $original_matches;
                    }
                    break;
                case ')':
                    // We have reached the end of this group
                    if ($is_branch_reset) {
                        $possible_matches += $this->matches;
                        $this->matches = $possible_matches;
                    }
                    return;
                case '(':
                    $this->extractGroup();
                    break;
            }
        }
        throw new InvalidArgumentException('Reached the end of the pattern before extracting the group');
    }

    /**
     * Skips over a character class such as [a-z()], [^]x], or [[:alpha:]]
     * Called with $this->offset just after the '['.
     */
    private function skipCharacterClass(): void
    {
        $pattern = $this->pattern;
        if (($pattern[$this->offset] ?? '') === '^') {
            $this->offset++;
        }
        if (($pattern[$this->offset] ?? '') === ']') {
            // A ']' at the start of a class is a literal
            $this->offset++;
        }
        $len = strlen($pattern);
        while ($this->offset < $len) {
            $c = $pattern[$this->offset++];
            if ($c === '\\') {
                $this->offset++;
                continue;
            }
            if ($c === '[' && ($pattern[$this->offset] ?? '') === ':') {
                // POSIX class such as [:alpha:]
                $end = strpos($pattern, ':]', $this->offset + 1);
                if ($end !== false) {
                    $this->offset = $end + 2;
                }
                continue;
            }
            if ($c === ']') {
                return;
            }
        }
        throw new InvalidArgumentException('Unterminated character class');
    }

    /** @return associative-array<int|string,true> */
    private function getMatchKeys(): array
    {
        return $this->matches;
    }


    /**
     * Extracts everything between the pattern delimiters, and the modifiers after the end delimiter.
     * @return array{0:string,1:string}
     * @throws InvalidArgumentException if the length mismatched
     */
    private static function extractInnerRegexPattern(string $pattern): array
    {
        $pattern = \trim($pattern);

        $start_chr = $pattern[0] ?? '/';
        $i = \strpos('({[', $start_chr);
        if ($i !== false) {
            $end_chr = ')}]'[$i];
        } else {
            $end_chr = $start_chr;
        }
        // TODO: Reject characters that preg_match would reject
        $end_pos = \strrpos($pattern, $end_chr);
        if ($end_pos === false) {
            throw new InvalidArgumentException("Failed to find match for '$start_chr'");
        }

        $inner = \substr($pattern, 1, $end_pos - 1);
        if ($i !== false) {
            // Unescape '/x\/y/' as 'x/y'
            $inner = \str_replace('\\' . $start_chr, $start_chr, $inner);
        }
        return [$inner, (string)\substr($pattern, $end_pos + 1)];
    }
}

<?php

declare(strict_types=1);

namespace Phan\AST;

use Phan\Language\Element\Comment\Builder;
use Phan\Language\UnionType;
use PhpToken;

use function count;
use function preg_match;
use function preg_match_all;
use function str_contains;
use function strlen;
use function strpos;
use function strspn;

/**
 * Finds statement-level doc comments with `@var` tags (e.g. `/** @var Foo[] $files *\/` before `$files = $repo->find();`).
 *
 * php-ast only attaches doc comments to declarations, so these are found in the file contents when the file is parsed,
 * and recorded in a side table keyed by file and by the line number that php-ast would assign
 * to the statement after the comment. BlockAnalysisVisitor::visitStmtList() looks statements up in that table.
 *
 * 1. Files without `@var` or `-var` only pay for two str_contains() calls.
 * 2. Other files are searched with strpos() for doc comments with such a tag that are not followed by a declaration.
 * 3. Only files with such a candidate are tokenized, so that a doc comment in a string, a heredoc or another comment is not used,
 *    and to find the statement after it.
 */
final class InlineVarComments
{
    /**
     * Code after a doc comment that php-ast attaches the doc comment to (or that can't start a statement).
     * Used to skip tokenizing files whose only candidates are doc comments of declarations.
     */
    private const DECLARATION_REGEX = '~\G(?:(?:abstract|final|readonly|public|private|protected|var|const|function|class|interface|trait|enum|namespace|use|case|fn)\b|#\[|static\s+(?:function|fn)\b|[})\]]|\z)~';

    /**
     * Tokens after a doc comment that php-ast attaches the doc comment to (the doc comment of a declaration).
     */
    private const DECLARATION_TOKENS = [
        \T_ABSTRACT => true,
        \T_FINAL => true,
        \T_READONLY => true,
        \T_PUBLIC => true,
        \T_PRIVATE => true,
        \T_PROTECTED => true,
        \T_VAR => true,
        \T_CONST => true,
        \T_FUNCTION => true,
        \T_FN => true,
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
        \T_NAMESPACE => true,
        \T_USE => true,
        \T_CASE => true,
        \T_ATTRIBUTE => true,
    ];

    /**
     * Tokens that may start a statement but are not where php-ast takes the statement's line number from.
     * (php-ast uses the line number of the first child node, e.g. `return\n    $x;` is on the line of `$x`)
     */
    private const SKIP_FOR_LINE_TOKENS = [
        \T_RETURN => true,
        \T_ECHO => true,
        \T_PRINT => true,
        \T_THROW => true,
        \T_YIELD => true,
        \T_YIELD_FROM => true,
        \T_NEW => true,
        \T_CLONE => true,
        \T_FOREACH => true,
        \T_IF => true,
        \T_ELSEIF => true,
        \T_WHILE => true,
        \T_SWITCH => true,
        \T_FOR => true,
        \T_UNSET => true,
        \T_GLOBAL => true,
        \T_STATIC => true,
        \T_INCLUDE => true,
        \T_INCLUDE_ONCE => true,
        \T_REQUIRE => true,
        \T_REQUIRE_ONCE => true,
        \T_WHITESPACE => true,
        \T_COMMENT => true,
        \T_DOC_COMMENT => true,
        40 => true,  // (
        38 => true,  // &
        64 => true,  // @
        33 => true,  // !
    ];

    /**
     * @var array<string,array<int,list<string>>> maps file paths to line numbers of statements to the doc comments before those statements.
     */
    private static $comments_for_file = [];

    /**
     * @var array<string,array<string,list<int>>> maps file paths to the text of every statement-level doc comment
     * to the lines of the statements after them (there can be several identical comments).
     * Used to avoid treating such a comment as the doc comment of a closure inside the statement.
     */
    private static $comment_set_for_file = [];

    /**
     * @var array<string,list<array{0:string,1:string}>> cache of parsed tags: comment text => list of [variable name or '', type string]
     */
    private static $parsed_tags_cache = [];

    /**
     * Returns false if $contents can't contain an `(at)var`, `(at)phan-var`, `(at)phpstan-var` or `(at)psalm-var` tag.
     */
    public static function mayContainVarTags(string $contents): bool
    {
        return str_contains($contents, '@var') || str_contains($contents, '-var');
    }

    /**
     * Forget anything recorded for $file_path (e.g. when the file is parsed again with different contents in daemon mode).
     */
    public static function forgetFile(string $file_path): void
    {
        unset(self::$comments_for_file[$file_path], self::$comment_set_for_file[$file_path]);
    }

    /**
     * Scan the contents of $file_path and record its statement-level doc comments with `@var` tags.
     * Replaces anything previously recorded for $file_path.
     */
    public static function recordFile(string $file_path, string $contents): void
    {
        $result = self::scan($contents);
        if ($result) {
            [self::$comments_for_file[$file_path], self::$comment_set_for_file[$file_path]] = $result;
        } else {
            self::forgetFile($file_path);
        }
    }

    /**
     * Returns true if the doc comment text $comment has an `(at)var`, `(at)phan-var`, `(at)phpstan-var` or `(at)psalm-var` tag.
     */
    private static function hasVarTag(string $comment): bool
    {
        // (A simple regular expression without nested repetition, so a long comment can't exhaust the JIT stack)
        return preg_match('/@(?:phan-|phpstan-|psalm-)?var\b/', $comment) > 0;
    }

    /**
     * Returns the start offsets of the doc comments in $contents that may have an (at)var tag and are not before a declaration.
     * This only looks at the text, so it can be fooled by strings and comments: scan() checks the candidates with the tokenizer.
     *
     * @return list<int>
     */
    private static function findCandidates(string $contents): array
    {
        $result = [];
        $next_tag = self::nextTagPosition($contents, 0);
        $pos = 0;
        while ($next_tag !== null) {
            $start = strpos($contents, '/**', $pos);
            if ($start === false) {
                break;
            }
            $end = strpos($contents, '*/', $start + 2);
            if ($end === false) {
                break;
            }
            if ($next_tag < $start) {
                // (a tag that is not in a doc comment)
                $next_tag = self::nextTagPosition($contents, $start);
                if ($next_tag === null) {
                    break;
                }
            }
            if ($next_tag < $end && self::hasVarTag(\substr($contents, $start, $end + 2 - $start))) {
                $after = $end + 2;
                $after += strspn($contents, " \t\r\n", $after);
                if (!preg_match(self::DECLARATION_REGEX, $contents, $_, 0, $after)) {
                    $result[] = $start;
                }
            }
            $pos = $end + 2;
        }
        return $result;
    }

    /**
     * @param list<PhpToken> $tokens
     * @return ?int the index of the token that starts at the byte offset $pos, if any
     */
    private static function findTokenAt(array $tokens, int $pos): ?int
    {
        $lo = 0;
        $hi = count($tokens) - 1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            $mid_pos = $tokens[$mid]->pos;
            if ($mid_pos === $pos) {
                return $mid;
            }
            if ($mid_pos < $pos) {
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        return null;
    }

    /**
     * @return ?int the position of the next `@var` or `-var` at or after $offset
     */
    private static function nextTagPosition(string $contents, int $offset): ?int
    {
        if ($offset >= strlen($contents)) {
            return null;
        }
        $a = strpos($contents, '@var', $offset);
        $b = strpos($contents, '-var', $offset);
        if ($a === false) {
            return $b === false ? null : $b;
        }
        return $b === false ? $a : \min($a, $b);
    }

    /**
     * Finds the statement-level doc comments with (at)var tags in $contents.
     *
     * @return ?array{0:array<int,list<string>>,1:array<string,list<int>>}
     * the doc comments by the line number of the statement after them, and the line numbers of those statements by doc comment
     */
    public static function scan(string $contents): ?array
    {
        if (!self::mayContainVarTags($contents)) {
            return null;
        }
        $candidates = self::findCandidates($contents);
        if (!$candidates) {
            return null;
        }
        $tokens = PhpToken::tokenize($contents);
        $n = count($tokens);
        $by_line = [];
        $comment_set = [];
        foreach ($candidates as $candidate_pos) {
            $i = self::findTokenAt($tokens, $candidate_pos);
            if ($i === null) {
                continue;
            }
            $token = $tokens[$i];
            if ($token->id !== \T_DOC_COMMENT) {
                // e.g. `/**` in a string or in another comment
                continue;
            }
            if (!self::beginsLine($tokens, $i)) {
                // e.g. `$a = 1; /** @var T $b *\/ $b = f();`
                continue;
            }
            // Find the next token that is code. In templates, a doc comment before a closing tag applies to the next statement,
            // e.g. the echo of the inline HTML after it.
            $j = $i + 1;
            while ($j < $n) {
                $id = $tokens[$j]->id;
                if ($id === \T_WHITESPACE || $id === \T_COMMENT || $id === \T_DOC_COMMENT || $id === \T_CLOSE_TAG || $id === \T_OPEN_TAG) {
                    $j++;
                    continue;
                }
                break;
            }
            if ($j >= $n) {
                continue;
            }
            $next = $tokens[$j];
            if (isset(self::DECLARATION_TOKENS[$next->id])) {
                continue;
            }
            if ($next->id === \T_STATIC) {
                $k = $j + 1;
                while ($k < $n && $tokens[$k]->id === \T_WHITESPACE) {
                    $k++;
                }
                if ($k < $n && ($tokens[$k]->id === \T_FUNCTION || $tokens[$k]->id === \T_FN)) {
                    continue;
                }
            }
            $text = $next->text;
            if ($text === '}' || $text === ')' || $text === ']') {
                continue;
            }
            $statement_start_line = $next->line;
            $k = $j;
            while ($k < $n && isset(self::SKIP_FOR_LINE_TOKENS[$tokens[$k]->id])) {
                $k++;
            }
            $line = $k < $n ? $tokens[$k]->line : $statement_start_line;
            $comment = $token->text;
            if ($line !== $statement_start_line) {
                // e.g. `foreach (\n    $values as $v)`: the polyfill parser uses the line of `foreach`, php-ast uses the line of `$values`.
                // Nothing else can start on the line of the keyword.
                $by_line[$statement_start_line][] = $comment;
            }
            $by_line[$line][] = $comment;
            $comment_set[$comment][] = $statement_start_line;
        }
        if (!$by_line) {
            return null;
        }
        return [$by_line, $comment_set];
    }

    /**
     * Returns true if only whitespace (or an opening tag) is before the token $tokens[$i] on its line.
     * @param list<PhpToken> $tokens
     */
    private static function beginsLine(array $tokens, int $i): bool
    {
        if ($i === 0) {
            return true;
        }
        $prev = $tokens[$i - 1];
        if ($prev->id === \T_WHITESPACE) {
            if (str_contains($prev->text, "\n") || str_contains($prev->text, "\r")) {
                return true;
            }
            if ($i === 1) {
                return true;
            }
            $prev = $tokens[$i - 2];
        }
        if ($prev->id === \T_OPEN_TAG) {
            // `<?php /** @var Foo $model *\/` at the start of a line of a template
            return true;
        }
        // A line comment includes the newline at its end
        return $prev->id === \T_COMMENT && \substr($prev->text, -1) === "\n";
    }

    /**
     * @return ?array<int,list<string>> maps line numbers of statements in $file_path to the statement-level doc comments before those statements
     */
    public static function getCommentsForFile(string $file_path): ?array
    {
        return self::$comments_for_file[$file_path] ?? null;
    }

    /**
     * Returns true if $doc_comment (attached by php-ast to a closure or arrow function on line $lineno)
     * is a statement-level doc comment with `@var` tags that was recorded for $file_path.
     *
     * PHP attaches a pending doc comment to the next closure or arrow function, even inside a later statement.
     */
    public static function isStatementComment(string $file_path, string $doc_comment, int $lineno): bool
    {
        foreach (self::$comment_set_for_file[$file_path][$doc_comment] ?? [] as $line) {
            if ($line <= $lineno) {
                return true;
            }
        }
        return false;
    }

    /**
     * PHP attaches a pending doc comment to the next closure, arrow function, function or class, even in a later statement.
     * If $doc_comment of such a declaration on line $lineno is a statement-level doc comment, this returns it without its (at)var tags.
     */
    public static function withoutStatementVarTags(string $file_path, string $doc_comment, int $lineno): string
    {
        if ($doc_comment === '' || !self::isStatementComment($file_path, $doc_comment, $lineno)) {
            return $doc_comment;
        }
        return self::removeVarTags($doc_comment);
    }

    /**
     * Remove the `@var` tags (that apply to the statement) from a statement-level doc comment that php-ast attached to a closure.
     */
    public static function removeVarTags(string $doc_comment): string
    {
        $result = \preg_replace('/@(?:phan-|phpstan-|psalm-)?var\b[^\n]*/', '', $doc_comment);
        return \is_string($result) ? $result : '';
    }

    private const TAG_REGEX = '@(phan-|phpstan-|psalm-)?var(?:-force)?\s+(?<type>' . UnionType::union_type_regex . ')(?<rest>[^\n]*)/';

    /**
     * What may follow the type of a tag: a variable name (and a description after it)
     */
    private const NAME_REGEX = '/^\s+&?\$(' . Builder::WORD_REGEX . ')(?![a-zA-Z0-9_\x7f-\xff])/';

    /**
     * @return list<array{0:string,1:string}> the [variable name or '', type string] pairs of the `@var` tags in $comment.
     * When there are several tags for the same variable, `(at)phan-var` takes precedence over `(at)phpstan-var` and `(at)psalm-var`,
     * which take precedence over `(at)var`.
     *
     * A tag is ignored if Phan can't read its type completely (e.g. `(at)var null | int-mask-of<Foo::*> $flags`),
     * instead of using a part of the type or treating it as a tag without a variable name.
     * A tag without a variable name may be followed by a description that has no `$` (`(at)var int the count`).
     */
    public static function parseTags(string $comment): array
    {
        $cached = self::$parsed_tags_cache[$comment] ?? null;
        if ($cached !== null) {
            return $cached;
        }
        // Join types written on several lines (`(at)var array{` on one line and the fields on the next lines)
        $normalized = Builder::withMultilineTypesJoined($comment);
        $by_name = [];
        $matches = [];
        $count = preg_match_all('/' . self::TAG_REGEX, $normalized, $matches, \PREG_SET_ORDER);
        if ($count === false && \preg_last_error() === \PREG_JIT_STACKLIMIT_ERROR) {
            $count = preg_match_all('/(*NO_JIT)' . self::TAG_REGEX, $normalized, $matches, \PREG_SET_ORDER);
        }
        if ($count) {
            foreach ($matches as $group) {
                $rest = \rtrim($group['rest']);
                if (\substr($rest, -2) === '*/') {
                    $rest = \rtrim(\substr($rest, 0, -2));
                }
                if (preg_match(self::NAME_REGEX, $rest, $name_match)) {
                    $name = $name_match[1];
                } elseif ($rest === '' || (preg_match('/^\s+[^\s$|&<>{}()\[\],:?*=\'"]/', $rest) && !str_contains($rest, '$'))) {
                    $name = '';
                } else {
                    // The type ends before the end of what was written, e.g. `null | int-mask-of<Foo::*>` or `Foo<Bar $x`.
                    continue;
                }
                $prefix = $group[1];
                $priority = $prefix === 'phan-' ? 2 : ($prefix !== '' ? 1 : 0);
                if (isset($by_name[$name]) && $by_name[$name][1] > $priority) {
                    continue;
                }
                $by_name[$name] = [$group['type'], $priority];
            }
        }
        $result = [];
        foreach ($by_name as $name => [$type, $_]) {
            $result[] = [(string)$name, $type];
        }
        if (\count(self::$parsed_tags_cache) > 10000) {
            self::$parsed_tags_cache = [];
        }
        return self::$parsed_tags_cache[$comment] = $result;
    }
}

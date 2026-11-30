<?php

declare(strict_types=1);

namespace Phan\AST;

use Phan\Language\Element\Comment\Builder;
use Phan\Language\UnionType;

use function preg_match;
use function preg_match_all;
use function str_contains;
use function strlen;
use function strpos;
use function strspn;
use function substr_count;

/**
 * Finds statement-level doc comments with `@var` tags (e.g. `/** @var Foo[] $files *\/` before `$files = $repo->find();`).
 *
 * php-ast only attaches doc comments to declarations, so these are found with a regular expression over the file contents
 * when the file is parsed, and recorded in a side table keyed by file and by the line number that php-ast would assign
 * to the statement after the comment. BlockAnalysisVisitor::visitStmtList() looks statements up in that table.
 *
 * Files without a candidate comment only pay for two str_contains() calls.
 */
final class InlineVarComments
{
    /**
     * A `/**` doc comment that contains an `@var`, `@phan-var`, `@phpstan-var` or `@psalm-var` tag.
     */
    private const CANDIDATE_REGEX = '~/\*\*(?:[^*]|\*(?!/))*?@(?:phan-|phpstan-|psalm-)?var\b(?:[^*]|\*(?!/))*\*/~';

    /**
     * Code after a doc comment that php-ast attaches the doc comment to (or that can't start a statement).
     */
    private const DECLARATION_REGEX = '~\G(?:(?:abstract|final|readonly|public|private|protected|var|const|function|class|interface|trait|enum|namespace|use|case|fn)\b|#\[|static\s+(?:function|fn)\b|[})\]]|\z)~';

    /**
     * Keywords and punctuation that may start a statement but are not where php-ast takes the statement's line number from.
     * (php-ast uses the line number of the first child node, e.g. `return\n    $x;` is on the line of `$x`)
     */
    private const SKIP_FOR_LINE_REGEX = '~\G(?:(?:return|echo|print|throw|yield|from|new|clone|foreach|if|while|switch|for|unset|global|static|include_once|include|require_once|require)\b|[\s(&@!]+)+~';

    /**
     * @var array<string,array<int,list<string>>> maps file paths to line numbers of statements to the doc comments before those statements.
     */
    private static $comments_for_file = [];

    /**
     * @var array<string,array<string,int>> maps file paths to the text of every statement-level doc comment to the line where the doc comment ends.
     * Used to avoid treating such a comment as the doc comment of a closure inside the statement.
     */
    private static $comment_set_for_file = [];

    /**
     * @var array<string,list<array{0:string,1:string,2:int}>> cache of parsed tags: comment text => list of [variable name or '', type string, priority]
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
     * Finds the statement-level doc comments with (at)var tags in $contents.
     *
     * @return ?array{0:array<int,list<string>>,1:array<string,int>}
     * the doc comments by the line number of the statement after them, and the line numbers of those statements by doc comment
     */
    public static function scan(string $contents): ?array
    {
        if (!self::mayContainVarTags($contents)) {
            return null;
        }
        if (!preg_match_all(self::CANDIDATE_REGEX, $contents, $matches, \PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $by_line = [];
        $comment_set = [];
        $line = 1;
        $line_offset = 0;
        $len = strlen($contents);
        foreach ($matches[0] as [$comment, $start]) {
            // Only use doc comments that begin a line (after indentation).
            // This rejects `/**` inside of string literals and inline comments such as `$a = 1; /** @var T $b *\/ $b = f();`
            $i = $start - 1;
            while ($i >= 0 && ($contents[$i] === ' ' || $contents[$i] === "\t")) {
                $i--;
            }
            if ($i >= 0 && $contents[$i] !== "\n" && $contents[$i] !== "\r") {
                // Also allow an opening tag before the doc comment in templates (`<?php /** @var Foo $model *\/ ?` + `>`).
                if (!($i >= 4 && \substr($contents, $i - 4, 5) === '<?php' && $i + 1 < $start && ($i === 4 || $contents[$i - 5] === "\n"))) {
                    continue;
                }
            }
            // Skip whitespace and other comments after the doc comment.
            $pos = $start + strlen($comment);
            while (true) {
                $pos += strspn($contents, " \t\r\n", $pos);
                if ($pos >= $len) {
                    break;
                }
                $c = $contents[$pos];
                if ($c === '/' && ($contents[$pos + 1] ?? '') === '*') {
                    $end = strpos($contents, '*/', $pos + 2);
                    if ($end === false) {
                        break;
                    }
                    $pos = $end + 2;
                    continue;
                }
                if (($c === '/' && ($contents[$pos + 1] ?? '') === '/') || ($c === '#' && ($contents[$pos + 1] ?? '') !== '[')) {
                    $end = strpos($contents, "\n", $pos);
                    if ($end === false) {
                        $pos = $len;
                        break;
                    }
                    $pos = $end;
                    continue;
                }
                if ($c === '?' && ($contents[$pos + 1] ?? '') === '>') {
                    // In templates, a doc comment before a closing tag applies to the next statement, e.g. the echo of the inline HTML.
                    // (The closing tag includes a single newline after it)
                    $pos += 2;
                    if (($contents[$pos] ?? '') === "\r") {
                        $pos++;
                    }
                    if (($contents[$pos] ?? '') === "\n") {
                        $pos++;
                    }
                    if (\substr($contents, $pos, 5) === '<?php') {
                        $pos += 5;
                        continue;
                    }
                    break;
                }
                break;
            }
            if (preg_match(self::DECLARATION_REGEX, $contents, $unused_match, 0, $pos)) {
                // php-ast attaches this doc comment to a declaration (or there is no statement after it)
                continue;
            }
            if ($pos > $line_offset) {
                // (Several doc comments can be before the same statement)
                $line += substr_count($contents, "\n", $line_offset, $pos - $line_offset);
                $line_offset = $pos;
            }
            $statement_start_line = $line;
            if (preg_match(self::SKIP_FOR_LINE_REGEX, $contents, $skip_match, 0, $pos)) {
                $pos += strlen($skip_match[0]);
                if ($pos > $line_offset) {
                    $line += substr_count($contents, "\n", $line_offset, $pos - $line_offset);
                    $line_offset = $pos;
                }
                if ($line !== $statement_start_line) {
                    // e.g. `foreach (\n    $values as $v)`: the polyfill parser uses the line of `foreach`, php-ast uses the line of `$values`.
                    // Nothing else can start on the line of the keyword.
                    $by_line[$statement_start_line][] = $comment;
                }
            }
            $by_line[$line][] = $comment;
            $comment_set[$comment] = $statement_start_line;
        }
        if (!$by_line) {
            return null;
        }
        return [$by_line, $comment_set];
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
        $line = self::$comment_set_for_file[$file_path][$doc_comment] ?? null;
        return $line !== null && $line <= $lineno;
    }

    /**
     * Remove the `@var` tags (that apply to the statement) from a statement-level doc comment that php-ast attached to a closure.
     */
    public static function removeVarTags(string $doc_comment): string
    {
        $result = \preg_replace('/@(?:phan-|phpstan-|psalm-)?var\b[^\n]*/', '', $doc_comment);
        return \is_string($result) ? $result : '';
    }

    private const TAG_REGEX = '/@(phan-|phpstan-|psalm-)?var(?:-force)?\s+(?<type>' . UnionType::union_type_regex . ')(?=\s|\*|$)(?:\s+&?\$(?<name>' . Builder::WORD_REGEX . '))?/';

    /**
     * @return list<array{0:string,1:string}> the [variable name or '', type string] pairs of the `@var` tags in $comment.
     * When there are several tags for the same variable, `(at)phan-var` takes precedence over `(at)phpstan-var` and `(at)psalm-var`,
     * which take precedence over `(at)var`.
     */
    public static function parseTags(string $comment): array
    {
        $cached = self::$parsed_tags_cache[$comment] ?? null;
        if ($cached !== null) {
            return $cached;
        }
        $by_name = [];
        if (preg_match_all(self::TAG_REGEX, $comment, $matches, \PREG_SET_ORDER)) {
            foreach ($matches as $group) {
                $prefix = $group[1];
                $priority = $prefix === 'phan-' ? 2 : ($prefix !== '' ? 1 : 0);
                $name = $group['name'] ?? '';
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

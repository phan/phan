<?php

declare(strict_types=1);

namespace Phan\Tests\AST;

use ast\Node;
use Phan\AST\InlineVarComments;
use Phan\AST\TolerantASTConverter\TolerantASTConverter;
use Phan\Config;
use Phan\Tests\TestBase;

/**
 * Tests that InlineVarComments finds statement-level doc comments and maps them to the line numbers
 * that php-ast (and the polyfill parser) use for the statements after them.
 */
final class InlineVarCommentsTest extends TestBase
{
    private const SOURCE = <<<'EOT'
<?php
/** @var Foo $global */
$global = f();
function f($a) {
    /** @var int $x */
    $x
      = g();
    /** @var int $y */
    return
        $y;
    /** @var int $z */
    foreach (
        $a as $z) {
        /** @var string $inner */ $inner = $z;
    }
    $s = '/** @var int $notAComment */';
    $b = 1; /** @var int $c */ $c = 2;
    /** @var int $d */
    // line comment
    /** @phpstan-var int $e */
    echo $d, $e;
    /** @var int $prop */
    $this->prop = 1;
    /** @var int */
    $nameless = h();
    /**
     * @var int $multi1
     * @var int $multi2
     */
    [$multi1, $multi2] = $a;
}
class C {
    /** @var int */
    public $p;
    /** @var int */
    const X = 1;
    /** @var int $m */
    public function m() {}
}
/** @var int $notAStatement */
function g() {}
/** @var Closure $cl */
static function () {};
EOT;

    /**
     * @param array<int,true> $lines
     * @return array<int,true> the lines of statements in AST_STMT_LIST nodes
     */
    private static function getStatementLines(Node $node, array &$lines = []): array
    {
        foreach ($node->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($node->kind === \ast\AST_STMT_LIST) {
                $lines[$child->lineno] = true;
            }
            self::getStatementLines($child, $lines);
        }
        return $lines;
    }

    /**
     * @param ?array{0:array<int,list<int>>,1:list<array{0:string,1:int,2:int,3:list<string>}>,2:array<int,list<string>>,3:list<string>} $result
     * @return ?array<int,list<string>> the comments by the first line of the statement after them
     */
    private static function byFirstLine(?array $result): ?array
    {
        if ($result === null) {
            return null;
        }
        $by_line = [];
        foreach ($result[1] as [$comment, $first_line]) {
            $by_line[$first_line][] = $comment;
        }
        return $by_line;
    }

    public function testScan(): void
    {
        $result = InlineVarComments::scan(self::SOURCE);
        $this->assertNotNull($result);
        $ranges = [];
        foreach ($result[1] as [$comment, $first_line, $last_line]) {
            $ranges[] = "$first_line-$last_line:" . \preg_replace('/\s+/', ' ', $comment);
        }
        $this->assertSame([
            '3-3:/** @var Foo $global */',
            '6-7:/** @var int $x */',
            '9-10:/** @var int $y */',
            '12-13:/** @var int $z */',
            '14-14:/** @var string $inner */',
            '21-21:/** @var int $d */',
            '21-21:/** @phpstan-var int $e */',
            '23-23:/** @var int $prop */',
            '25-25:/** @var int */',
            '30-30:/** * @var int $multi1 * @var int $multi2 */',
        ], $ranges);
        self::assertStatementsInRanges(self::SOURCE, $result);
    }

    /**
     * The invariant: for each comment, php-ast and the polyfill parser both put a statement of a statement list
     * in the range of lines recorded for the statement after the comment.
     */
    public function testRangesForBothParsers(): void
    {
        $root = \dirname(__DIR__, 3);
        foreach (['tests/files/src/6059_inline_var_comments.php', 'tests/files/src/6065_inline_var_comments_lexing.php'] as $file) {
            $contents = (string)\file_get_contents("$root/$file");
            $result = InlineVarComments::scan($contents);
            $this->assertNotNull($result, $file);
            self::assertStatementsInRanges($contents, $result);
        }
    }

    /**
     * @param array{0:array<int,list<int>>,1:list<array{0:string,1:int,2:int,3:list<string>}>,2:array<int,list<string>>,3:list<string>} $result
     */
    private static function assertStatementsInRanges(string $contents, array $result): void
    {
        $native_lines = self::getStatementLines(\ast\parse_code($contents, Config::AST_VERSION));
        $errors = [];
        $polyfill_lines = self::getStatementLines((new TolerantASTConverter())->parseCodeAsPHPAST($contents, Config::AST_VERSION, $errors));
        foreach ($result[1] as [$comment, $first_line, $last_line]) {
            foreach (['native' => $native_lines, 'polyfill' => $polyfill_lines] as $parser => $lines) {
                $found = false;
                for ($line = $first_line; $line <= $last_line; $line++) {
                    if (isset($lines[$line])) {
                        $found = true;
                        break;
                    }
                }
                self::assertTrue($found, "$parser: no statement on lines $first_line-$last_line for $comment");
            }
        }
    }

    public function testNoCandidates(): void
    {
        $this->assertNull(InlineVarComments::scan("<?php\n/** @param int \$x */\nfunction f(\$x) {}\n"));
        $this->assertNull(InlineVarComments::scan("<?php\nclass A {\n    /** @var int */\n    public \$x;\n}\n"));
    }

    public function testTemplate(): void
    {
        $result = InlineVarComments::scan("<?php /** @var Foo \$model */ ?>\n<h1><?= \$model->name ?></h1>\n");
        $this->assertSame([2 => ['/** @var Foo $model */']], self::byFirstLine($result));
        // Not after an opening tag in a string
        $this->assertNull(InlineVarComments::scan("<?php\n\$a = '<?php /** @var Foo \$model */';\n\$model = 1;\n"));
    }

    public function testParseTags(): void
    {
        $this->assertSame([['x', 'int']], InlineVarComments::parseTags('/** @var int $x */'));
        $this->assertSame([['', 'list<string>']], InlineVarComments::parseTags('/** @var list<string> */'));
        // (at)phan-var takes precedence over (at)phpstan-var and (at)psalm-var, which take precedence over (at)var
        $this->assertSame([['x', 'string']], InlineVarComments::parseTags("/**\n * @phpstan-var string \$x\n * @var int \$x\n */"));
        $this->assertSame([['x', 'Foo']], InlineVarComments::parseTags("/**\n * @phan-var Foo \$x\n * @psalm-var Bar \$x\n */"));
        // A type that Phan can't read completely is ignored, instead of using part of it
        $this->assertSame([], InlineVarComments::parseTags('/** @var ($x is int ? int : string) $y */'));
        $this->assertSame([], InlineVarComments::parseTags('/** @var $x Foo */'));
    }
    public function testLongComments(): void
    {
        // A long doc comment before the annotation (e.g. a license header) must not make the scan fail (the JIT stack of PCRE).
        foreach ([12_000, 100_000] as $size) {
            $license = "/**\n" . \str_repeat(" * License text License text License text License text\n", \intdiv($size, 55)) . " */\n";
            $code = "<?php\n" . $license . "function lic(): void {}\nfunction t(): void {\n    /** @var string \$x */\n    \$x = 42;\n}\n";
            $result = InlineVarComments::scan($code);
            $this->assertNotNull($result, "size $size");
            $this->assertSame(['/** @var string $x */'], \array_merge(...\array_values(self::byFirstLine($result) ?? [])), "size $size");

            // A long doc comment with a tag
            $tags = InlineVarComments::parseTags("/**\n" . \str_repeat(" * Description\n", \intdiv($size, 15)) . " * @var int \$y\n */");
            $this->assertSame([['y', 'int']], $tags, "size $size");
        }
        // Thousands of doc comments
        $code = "<?php\nfunction t(): void {\n" . \str_repeat("    /** @var int \$x */\n    \$x = f();\n    /** Not a tag */\n    \$y = 1;\n", 5000) . "}\n";
        $result = InlineVarComments::scan($code);
        $this->assertNotNull($result);
        $this->assertCount(5000, $result[1]);
        $this->assertSame(4, \array_key_first(self::byFirstLine($result) ?? []));
    }

    public function testManyDeclarationDocComments(): void
    {
        // The search for candidates takes linear time: before, each doc comment searched the rest of the file for `-var` again.
        // (That took about 9 seconds for this input. The bound is generous so that this can't fail on a slow machine.)
        $code = "<?php\nclass Big {\n" . \str_repeat("    /** @var int */\n    public \$p = 0;\n", 200_000) . "}\n";
        $start = \microtime(true);
        $this->assertNull(InlineVarComments::scan($code));
        $this->assertLessThan(3.0, \microtime(true) - $start);
    }

    public function testStatementOnFirstLine(): void
    {
        $result = InlineVarComments::scan("<?php /** @var DateTime \$d */ echo \$d->format('c');\n");
        $this->assertSame([1 => ['/** @var DateTime $d */']], self::byFirstLine($result));
    }

    public function testDeclarationAfterStaticAndComment(): void
    {
        // The doc comment of a closure, not of a statement
        $this->assertNull(InlineVarComments::scan("<?php\n\$f =\n    /** @var DateTime \$item */\n    static /* explanation */ function () {};\n"));
        $this->assertNull(InlineVarComments::scan("<?php\n\$f =\n    /** @var DateTime \$item */\n    static\n    fn() => 1;\n"));
        $this->assertNull(InlineVarComments::scan("<?php\n\$f =\n    /** @var DateTime \$item */\n    #[Pure]\n    function () {};\n"));
    }

    public function testScalarStatement(): void
    {
        // `'marker';` uses up the comment, so it isn't recorded for a statement
        $this->assertNull(InlineVarComments::scan("<?php\nfunction f() {\n    /** @var string */\n    'marker'; \$x = 42;\n}\n"));
        $this->assertNull(InlineVarComments::scan("<?php\nfunction f() {\n    /** @var string */\n    ; \$x = 42;\n}\n"));
    }

    public function testCommentOpenerInString(): void
    {
        // `/**` in a string is not paired with the end of the real doc comment after it
        $result = InlineVarComments::scan("<?php\nfunction f() {\n    \$marker = '/**';\n    /** @var string \$x */\n    \$x = 42;\n}\n");
        $this->assertSame([5 => ['/** @var string $x */']], self::byFirstLine($result));
    }

    public function testTagParsing(): void
    {
        // A type that is not read completely is ignored, instead of using a part of it as a tag without a name
        $this->assertSame([], InlineVarComments::parseTags('/** @var null | Foo[\'k\'] $flags */'));
        // (A pseudo-type with a `-` in its name is read)
        $this->assertSame([['flags', 'null | int-mask-of<Foo::*>']], InlineVarComments::parseTags('/** @var null | int-mask-of<Foo::*> $flags */'));
        $this->assertSame([], InlineVarComments::parseTags('/** @var int| $x */'));
        $this->assertSame([], InlineVarComments::parseTags('/** @var Foo<Bar $x */'));
        // Tags for an array element or a property are not read
        $this->assertSame([], InlineVarComments::parseTags('/** @var int $items[0] */'));
        $this->assertSame([], InlineVarComments::parseTags('/** @var Foo $obj->prop */'));
        $this->assertSame([], InlineVarComments::parseTags('/** @var Foo $obj?->prop */'));
        $this->assertSame([], InlineVarComments::parseTags('/** @var Foo $class::$prop */'));
        // Punctuation after the name is a description
        $this->assertSame([['feeds', 'array']], InlineVarComments::parseTags('/** @var array $feeds; */'));
        $this->assertSame([['x', '(int|string)']], InlineVarComments::parseTags('/** @var (int|string) $x */'));
        // A tag without a name may have a description
        $this->assertSame([['', 'int']], InlineVarComments::parseTags('/** @var int the count */'));
        $this->assertSame([['x', 'int']], InlineVarComments::parseTags('/** @var int $x the count */'));
        // A type on several lines
        $this->assertSame(
            [['row', 'array{id:int,name:string}']],
            \array_map(
                /**
                 * @param array{0:string,1:string} $tag
                 * @return array{0:string,1:string}
                 */
                static fn(array $tag): array => [$tag[0], \str_replace(' ', '', $tag[1])],
                InlineVarComments::parseTags("/**\n * @var array{\n *   id: int,\n *   name: string\n * } \$row\n */"))
        );
    }

    public function testStringsAndComments(): void
    {
        $this->assertNull(InlineVarComments::scan("<?php\n\$s = \"\n    /** @var string \\\$x */\n    \"; \$x = 42;\n"));
        $this->assertNull(InlineVarComments::scan("<?php\n\$s = <<<EOT\n    /** @var string \\\$x */\n    EOT; \$x = 42;\n"));
        $this->assertNull(InlineVarComments::scan("<?php\n\$s = <<<'EOT'\n    /** @var string \$x */\n    EOT; \$x = 42;\n"));
        $this->assertNull(InlineVarComments::scan("<?php\n/*\n/** @var string \$x */\n\$x = 42;\n"));
        $this->assertNull(InlineVarComments::scan("<p>\n/** @var string \$x */\n<?php \$x = 42;\n"));
    }

    /**
     * Compares scan() with a straightforward walk over the tokens of PhpToken::tokenize(), for the files of Phan and its tests,
     * so that the text search that scan() does before tokenizing can't miss a comment that the tokenizer finds.
     */
    public function testSameAsTokenizer(): void
    {
        $root = \dirname(__DIR__, 3);
        $files = [];
        foreach (['src', 'tests/files/src'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $files[] = (string)$file;
                }
            }
        }
        $this->assertGreaterThan(1000, \count($files));
        $total = 0;
        foreach ($files as $path) {
            $contents = (string)\file_get_contents($path);
            $expected = self::findWithTokenizer($contents);
            $result = InlineVarComments::scan($contents);
            $actual = $result[3] ?? [];
            \sort($actual);
            $this->assertSame($expected, $actual, $path);
            $total += \count($expected);
        }
        $this->assertGreaterThan(10, $total);
    }

    /**
     * @return list<string> "line:comment" for the statement-level doc comments with (at)var tags, sorted
     */
    private static function findWithTokenizer(string $contents): array
    {
        $tokens = \PhpToken::tokenize($contents);
        $n = \count($tokens);
        $result = [];
        $declarations = [\T_ABSTRACT, \T_FINAL, \T_READONLY, \T_PUBLIC, \T_PRIVATE, \T_PROTECTED, \T_VAR, \T_CONST, \T_FUNCTION, \T_FN, \T_CLASS, \T_INTERFACE, \T_TRAIT, \T_ENUM, \T_NAMESPACE, \T_USE, \T_CASE, \T_ATTRIBUTE];
        foreach ($tokens as $i => $token) {
            if (!$token->is(\T_DOC_COMMENT) || !\preg_match('/@(?:phan-|phpstan-|psalm-)?var\b/', $token->text)) {
                continue;
            }
            // Only doc comments that begin a line
            $before = '';
            for ($k = $i - 1; $k >= 0; $k--) {
                $before = $tokens[$k]->text . $before;
                if (\str_contains($before, "\n") || $tokens[$k]->is(\T_OPEN_TAG)) {
                    break;
                }
            }
            $line_prefix = \substr($before, (int)\strrpos("\n" . $before, "\n"));
            if ($k >= 0 && !$tokens[$k]->is(\T_OPEN_TAG) && \trim($line_prefix) !== '') {
                continue;
            }
            $j = $i + 1;
            while ($j < $n && $tokens[$j]->is([\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT, \T_CLOSE_TAG, \T_OPEN_TAG])) {
                $j++;
            }
            if ($j >= $n || $tokens[$j]->is($declarations) || \in_array($tokens[$j]->text, ['}', ')', ']', ';'], true)) {
                continue;
            }
            if ($tokens[$j]->is([\T_CONSTANT_ENCAPSED_STRING, \T_LNUMBER, \T_DNUMBER])) {
                // `'marker';` (a statement without an AST node) uses up the comment
                $k = $j + 1;
                while ($k < $n && $tokens[$k]->is([\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT])) {
                    $k++;
                }
                if ($k >= $n || $tokens[$k]->text === ';' || $tokens[$k]->is(\T_CLOSE_TAG)) {
                    continue;
                }
            }
            if ($tokens[$j]->is(\T_STATIC)) {
                $k = $j + 1;
                while ($k < $n && $tokens[$k]->is([\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT])) {
                    $k++;
                }
                if ($k < $n && $tokens[$k]->is([\T_FUNCTION, \T_FN])) {
                    continue;
                }
            }
            $result[] = $tokens[$j]->line . ':' . $token->text;
        }
        \sort($result);
        return $result;
    }
}

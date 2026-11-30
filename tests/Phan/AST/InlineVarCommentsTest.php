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

    public function testScan(): void
    {
        $result = InlineVarComments::scan(self::SOURCE);
        $this->assertNotNull($result);
        $lines = [];
        foreach ($result[0] as $line => $comments) {
            foreach ($comments as $comment) {
                $lines[] = $line . ':' . \preg_replace('/\s+/', ' ', $comment);
            }
        }
        $this->assertSame([
            '3:/** @var Foo $global */',
            '6:/** @var int $x */',
            '9:/** @var int $y */',
            '10:/** @var int $y */',
            '12:/** @var int $z */',
            '13:/** @var int $z */',
            '14:/** @var string $inner */',
            '21:/** @var int $d */',
            '21:/** @phpstan-var int $e */',
            '23:/** @var int $prop */',
            '25:/** @var int */',
            '30:/** * @var int $multi1 * @var int $multi2 */',
        ], $lines);

        // Each line is the line number that php-ast and the polyfill parser use for a statement.
        $native_lines = self::getStatementLines(\ast\parse_code(self::SOURCE, Config::AST_VERSION));
        $errors = [];
        $polyfill_lines = self::getStatementLines((new TolerantASTConverter())->parseCodeAsPHPAST(self::SOURCE, Config::AST_VERSION, $errors));
        foreach ($result[0] as $line => $_) {
            if ($line === 9 || $line === 12) {
                // The line of the keyword of a statement that is split over several lines.
                // The polyfill uses the line of `foreach` for a foreach statement split over several lines.
                $this->assertArrayNotHasKey($line, $native_lines, "native line $line");
                continue;
            }
            $this->assertArrayHasKey($line, $native_lines, "native line $line");
            if ($line !== 13) {
                $this->assertArrayHasKey($line, $polyfill_lines, "polyfill line $line");
            }
        }
        $this->assertArrayHasKey(12, $polyfill_lines);
    }

    public function testNoCandidates(): void
    {
        $this->assertNull(InlineVarComments::scan("<?php\n/** @param int \$x */\nfunction f(\$x) {}\n"));
        $this->assertNull(InlineVarComments::scan("<?php\nclass A {\n    /** @var int */\n    public \$x;\n}\n"));
    }

    public function testTemplate(): void
    {
        $result = InlineVarComments::scan("<?php /** @var Foo \$model */ ?>\n<h1><?= \$model->name ?></h1>\n");
        $this->assertSame([2 => ['/** @var Foo $model */']], $result[0] ?? null);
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
}

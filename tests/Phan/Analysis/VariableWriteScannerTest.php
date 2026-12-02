<?php

declare(strict_types=1);

namespace Phan\Tests\Analysis;

use ast;
use ast\Node;
use Phan\Analysis\VariableWriteScanner;
use Phan\Config;
use Phan\Tests\TestBase;

/**
 * Checks that VariableWriteScanner finds a write of a variable in every position of an expression or statement
 * within a loop, by generating code for each position and each kind of write.
 */
final class VariableWriteScannerTest extends TestBase
{
    /**
     * Expressions that modify $flag. `%s` in a position is replaced by each of them.
     */
    private const WRITES = [
        '$flag = true',
        '$flag++',
        '--$flag',
        '$flag .= "x"',
        '$flag ??= 1',
        '[$flag] = [true]',
        '[, [\'k\' => $flag]] = [1, [\'k\' => 2]]',
        '$flag[] = 1',
        '$flag->p = 1',
        '$flag["k"]->p[0] = 1',
        '$x = &$flag',
        'by_ref($flag)',
        'by_ref(value: $flag)',
        'by_ref(...$flag)',
        'by_ref($flag[0])',
        '$o->m($flag)',
        '$o?->m($flag)',
        'C::m($flag)',
        'new C($flag)',
        '$closure($flag)',
    ];

    /**
     * Statements that modify $flag.
     */
    private const WRITE_STATEMENTS = [
        'unset($flag);',
        'unset($flag[0]);',
        'static $flag;',
        'global $flag;',
        'foreach ($xs as $flag) {}',
        'foreach ($xs as $flag => $_) {}',
        'foreach ($xs as &$flag) {}',
        'foreach ($xs as [$flag]) {}',
        'try {} catch (Exception $flag) {}',
        '[&$flag] = $xs;',
        '$f = function () use (&$flag) {};',
        '$$name = 1;',
        'extract($xs);',
        'parse_str($s, $flag);',
        'eval("");',
        'include $file;',
        'goto end; end:',
    ];

    /**
     * Positions of an expression in a statement (`%s` is the expression), within the body of a loop of a function.
     */
    private const POSITIONS = [
        '%s;',
        '$a[%s];',
        '$a[%s] = 1;',
        '$a[0][%s] = 1;',
        '$a->p[%s] = 1;',
        'unset($a[%s]);',
        'isset($a[%s]);',
        'empty($a[%s]);',
        'g(%s);',
        'g(name: %s);',
        'g(...[%s]);',
        'g(1, ...g(%s));',
        '$o->{%s}();',
        '$o->{%s};',
        '$o?->{%s};',
        '$o->m(%s);',
        '$o?->m(%s);',
        'C::m(%s);',
        'C::{%s}();',
        'C::$p[%s];',
        '$a[%s]::m();',
        '$a[%s]::$p;',
        '$a[%s]::C;',
        'new C(%s);',
        'new ($a[%s])();',
        '(function () {})(%s);',
        '$closure(%s);',
        '(%s) ? 1 : 2;',
        '$c ? (%s) : 2;',
        '$c ? 1 : (%s);',
        '$c ?: (%s);',
        '$c ?? (%s);',
        '(%s) && $c;',
        '$c || (%s);',
        '!(%s);',
        '-(%s);',
        '(%s) + 1;',
        '(%s) . "x";',
        '(string)(%s);',
        '@(%s);',
        'match (%s) { default => 1 };',
        'match ($c) { (%s) => 1, default => 2 };',
        'match ($c) { 1 => (%s), default => 2 };',
        'match ($c) { 1 => 1, default => (%s) };',
        'switch (%s) {}',
        'switch ($c) { case (%s): break; }',
        'switch ($c) { case 1: %s; }',
        'switch ($c) { default: %s; }',
        'echo "x{$a[%s]}";',
        'echo "x{$a[%s]->p}y";',
        'echo <<<EOT
x{$a[%s]}
EOT;',
        '[(%s) => $b] = $a;',
        'list((%s) => $b) = $a;',
        'yield %s;',
        'yield (%s) => 1;',
        'yield from [%s];',
        'throw new Exception(%s);',
        '$c ?: throw new Exception(%s);',
        'clone (%s);',
        'print %s;',
        'echo %s;',
        'echo 1, %s;',
        'exit(%s);',
        '(%s) instanceof C;',
        '$c instanceof $a[%s];',
        'declare(ticks=1) { %s; }',
        'for (%s; $c; ) {}',
        'for (; %s; ) {}',
        'for (;; %s) {}',
        'for ($i = 0, %s; $c; ) {}',
        'while (%s) {}',
        'while ($c) { %s; }',
        'do {} while (%s);',
        'do { %s; } while ($c);',
        'foreach ([%s] as $v) {}',
        'foreach ($xs as $a[%s] => $v) {}',
        'foreach ($xs as $a[%s]) {}',
        'foreach ($xs as [$a[%s]]) {}',
        'foreach ($xs as $v) { %s; }',
        'if (%s) {}',
        'if ($c) { %s; }',
        'if ($c) {} elseif (%s) {}',
        'if ($c) {} else { %s; }',
        'try { %s; } catch (Exception $e) {}',
        'try {} catch (Exception $e) { %s; }',
        'try {} finally { %s; }',
        'static $s = %s;',
        'return %s;',
        '{ %s; }',
        '$f = fn() => 1; %s;',
        'list(, $b) = [%s];',
        '[$a[%s]] = [1];',
        'isset($o->{%s});',
        'g(fn() => 1, %s);',
        'g(function () {}, %s);',
        '$x = [%s];',
        '$x = [1 => %s];',
        '$x = [(%s) => 1];',
        '$x = [...[%s]];',
    ];

    /**
     * Positions where an assignment is not executed by the function: the bodies of nested functions and classes,
     * and constant expressions (default values and attribute arguments can't contain assignments).
     */
    private const OTHER_SCOPES = [
        '$f = function () { %s; };',
        '$f = fn() => %s;',
        '$f = static function () { %s; };',
        'function nested_function() { %s; }',
        '$o = new class { public function m() { %s; } };',
    ];

    /**
     * @return Node the loop of the body of the generated function
     */
    private static function parseLoop(string $statement): Node
    {
        $code = "<?php\nfunction scanned(\$c, \$a, \$o, \$xs, \$s, \$name, \$file, \$closure) {\n    while (\$c) {\n        $statement\n    }\n}\n";
        try {
            $ast = ast\parse_code($code, Config::AST_VERSION);
        } catch (\ParseError $e) {
            self::fail("Could not parse the generated code for '$statement': " . $e->getMessage());
        }
        $function = $ast->children[0];
        self::assertInstanceOf(Node::class, $function);
        $loop = $function->children['stmts']->children[0] ?? null;
        self::assertInstanceOf(Node::class, $loop);
        self::assertSame(ast\AST_WHILE, $loop->kind);
        return $loop;
    }

    /**
     * @param array{written:array<string,true>,unset:array<string,true>,references:array<string,true>,calls:array<string,list<Node>>,all:bool} $result
     */
    private static function reportsWriteOfFlag(array $result): bool
    {
        return $result['all'] || isset($result['written']['flag']) || isset($result['calls']['flag']);
    }

    public function testFindsWritesInEveryPosition(): void
    {
        $missed = [];
        $count = 0;
        foreach (self::POSITIONS as $position) {
            foreach (self::WRITES as $write) {
                $statement = \sprintf($position, $write);
                if ($write === '$flag ??= 1' && \str_starts_with($position, 'static ')) {
                    // (not a valid initializer)
                    continue;
                }
                $count++;
                if (!self::reportsWriteOfFlag(VariableWriteScanner::scan(self::parseLoop($statement)))) {
                    $missed[] = $statement;
                }
            }
        }
        $this->assertSame([], $missed, "The scan missed the write of \$flag in these statements (of $count)");
    }

    public function testFindsWriteStatements(): void
    {
        $missed = [];
        foreach (self::WRITE_STATEMENTS as $statement) {
            foreach (['%s', 'if ($c) { %s }', 'try { %s } finally {}', 'switch ($c) { case 1: %s }', 'foreach ($xs as $v) { %s }', 'declare(ticks=1) { %s }'] as $wrapper) {
                $code = \sprintf($wrapper, $statement);
                if (!self::reportsWriteOfFlag(VariableWriteScanner::scan(self::parseLoop($code)))) {
                    $missed[] = $code;
                }
            }
        }
        $this->assertSame([], $missed, 'The scan missed the write of $flag in these statements');
    }

    public function testDetailsOfWrites(): void
    {
        $result = VariableWriteScanner::scan(self::parseLoop('unset($flag); $x = &$y; foreach ($xs as &$v) {} [&$w] = $xs; $f = function () use (&$u) {}; static $s; global $g;'));
        $this->assertSame(['flag' => true], $result['unset']);
        foreach (['x', 'y', 'v', 'w', 'u', 's', 'g'] as $name) {
            $this->assertArrayHasKey($name, $result['references'], "\$$name is a reference");
        }
        $this->assertArrayNotHasKey('flag', $result['references']);
        $this->assertFalse($result['all']);
        foreach (['$$name = 1;', 'extract($xs);', 'eval("");', 'include $file;', 'goto end; end:', 'unset($$name);'] as $statement) {
            $this->assertTrue(VariableWriteScanner::scan(self::parseLoop($statement))['all'], $statement);
        }
    }

    public function testIgnoresOtherScopes(): void
    {
        $reported = [];
        foreach (self::OTHER_SCOPES as $position) {
            foreach (self::WRITES as $write) {
                $statement = \sprintf($position, $write);
                $result = VariableWriteScanner::scan(self::parseLoop($statement));
                if ($result['all'] || isset($result['written']['flag']) || isset($result['calls']['flag'])) {
                    $reported[] = $statement;
                }
            }
        }
        $this->assertSame([], $reported, 'These assign another $flag');
    }
}

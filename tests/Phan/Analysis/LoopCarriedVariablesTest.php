<?php

declare(strict_types=1);

namespace Phan\Tests\Analysis;

use Phan\Analysis;
use Phan\Config;
use Phan\IssueInstance;
use Phan\Output\Collector\BufferingCollector;
use Phan\Phan;
use Phan\Tests\CodeBaseAwareTestBase;

/**
 * Tests that the variables assigned in a loop body (Analysis\LoopCarriedVariables) are collected and analyzed
 * for every shape of variable name and target of an assignment, without crashing.
 */
final class LoopCarriedVariablesTest extends CodeBaseAwareTestBase
{
    private const FILE = 'loop_carried_variables_test.php';

    public function tearDown(): void
    {
        Config::setValue('ignore_undeclared_variables_in_global_scope', false);
        parent::tearDown();
    }

    /**
     * Analyzes $code and returns the issues, as "line type"
     * @return list<string>
     * @suppress PhanThrowTypeAbsentForCall
     */
    private function analyze(string $code): array
    {
        $collector = new BufferingCollector();
        Phan::setIssueCollector($collector);
        $code_base = $this->code_base;
        Analysis::parseFile($code_base, self::FILE, false, $code);
        $code_base->setShouldHydrateRequestedElements(true);
        Analysis::analyzeFunctions($code_base);
        Analysis::analyzeFile($code_base, self::FILE, null, $code);
        $issues = \array_map(static function (IssueInstance $issue): string {
            return $issue->getLine() . ' ' . $issue->getIssue()->getType();
        }, $collector->getCollectedIssues());
        \sort($issues);
        return $issues;
    }

    /**
     * @return array<string,array{0:string}> statements that are put in a loop body, in a function and in the global scope
     */
    public static function variableNameProvider(): array
    {
        $cases = [
            'numeric name' => '${"123"} = $v; echo ${"123"};',
            'numeric name in single quotes' => '${\'0\'} = $v;',
            'name with a space' => '${\'a b\'} = $v; echo ${\'a b\'};',
            'dynamic name' => '$name = "x"; ${$name} = $v;',
            'variable variable' => '$name = "x"; $$name = $v; echo $$name;',
            'variable variable of an expression' => '${"x" . $v} = $v;',
            'list with numeric names' => '[${\'1\'}, ${\'2\'}] = [$v, $v];',
            'keyed list with numeric name' => '[\'k\' => ${\'1\'}] = [\'k\' => $v];',
            'nested list' => '[[$a, ${\'7\'}], $b] = [[$v, $v], $v];',
            'list with references' => '$arr = [1, 2]; [&$r1, &${\'8\'}] = $arr;',
            'reference to a numeric name' => '$x = 1; ${\'9\'} = &$x;',
            'coalesce assignment of a numeric name' => '${\'10\'} ??= $v;',
            'global with an odd name' => 'global ${\'g 1\'};',
            'global numeric name' => 'global ${\'11\'};',
            'static variable' => 'static $st = 0; $st++;',
            'superglobal' => '$_GET = []; $GLOBALS[\'x\'] = $v;',
            'this' => 'echo isset($this) ? 1 : 0;',
            'nested foreach with numeric names' => 'foreach ([$v] as ${\'12\'} => ${\'13\'}) {}',
            'catch' => 'try { echo $v; } catch (\Exception $e) { echo $e->getMessage(); }',
            'closure use by reference of a numeric name' => '$f = function () use (&$z) { $z = 1; }; $f();',
            'arrow function' => '$f = fn() => ${"14"}; $f(); ${"14"} = 1;',
        ];
        $result = [];
        foreach ($cases as $name => $statements) {
            $result[$name] = [$statements];
        }
        return $result;
    }

    /**
     * @dataProvider variableNameProvider
     */
    public function testVariableNamesInLoopBody(string $statements): void
    {
        $code = "<?php\nfunction loop_test_fn(array \$xs): void {\n"
            . "    foreach (\$xs as \$v) { $statements }\n"
            . "    for (\$i = 0; \$i < 2; \$i++) { \$v = \$i; $statements }\n"
            . "    \$v = 0; while (\$v < 2) { $statements \$v++; }\n"
            . "    do { $statements } while (\$xs);\n"
            . "}\n"
            . "foreach ([1, 2] as \$v) { $statements }\n";
        // Must not throw. (e.g. a numeric variable name is an integer key in the collected names)
        $issues = $this->analyze($code);
        $this->assertNotContains('3 PhanUndeclaredVariable', $issues, 'Unexpected issues: ' . \implode(', ', $issues));
    }

    public function testIgnoreUndeclaredVariablesInGlobalScope(): void
    {
        Config::setValue('ignore_undeclared_variables_in_global_scope', true);
        $issues = $this->analyze(<<<'EOT'
<?php
foreach ([1, 2] as $x) { echo $y; $y = 1; unset($y); }
foreach ([1, 2] as $v) { echo $memo ?? 'default'; $memo = $v; unset($memo); }
function in_function(array $xs): void { foreach ($xs as $x) { echo $z; $z = $x; return; } }
EOT
        );
        $this->assertSame(['4 PhanUndeclaredVariable'], $issues);
    }

    private const LOOP_KINDS = [
        'foreach' => ['foreach ($xs as $x) {', '}'],
        'for' => ['for ($i = 0; $i < 9; $i++) {', '}'],
        'while' => ['while ($c) {', '}'],
        'do-while' => ['do {', '} while ($c);'],
    ];

    /**
     * The end of a loop body (after `if ($c) { echo $v; }`, which reads $v),
     * and whether the read is reported (true when no path that reaches the next iteration assigns $v).
     */
    private const BODY_ENDS = [
        'fallthrough' => ['$v = 1;', false],
        'continue' => ['$v = 1; continue;', false],
        'conditional continue' => ['if ($c) { $v = 1; continue; } return;', false],
        'continue 2 from a nested loop' => ['foreach ($xs as $y) { if ($c) { $v = 1; continue 2; } } return;', false],
        'break' => ['$v = 1; break;', true],
        'conditional break' => ['if ($c) { $v = 1; break; }', true],
        'break 2 from a nested do-while' => ['do { if ($c) { $v = 1; break 2; } break; } while (true); break;', true],
        'return' => ['$v = 1; return;', true],
        'throw' => ['$v = 1; throw new \\RuntimeException();', true],
        'call that never returns' => ['$v = 1; loop_test_never();', true],
        'exit' => ['$v = 1; exit(1);', true],
        'unset' => ['$v = 1; unset($v);', true],
        'goto (not followed: treated as completing)' => ['$v = 1; goto end;', false],
        'switch with break' => ['switch ($x) { case 1: $v = 1; break; default: break; }', false],
        'switch with continue (acts like break)' => ['switch ($x) { case 1: $v = 1; continue; default: break; }', false],
        'switch with continue 2 (continues the loop)' => ['switch ($x) { case 1: $v = 1; continue 2; default: return; } return;', false],
        'switch with break 2 (leaves the loop)' => ['switch ($x) { case 1: $v = 1; break 2; default: return; } return;', true],
        'match' => ['$z = match ($x) { 1 => $v = 1, default => 0 }; echo $z;', false],
        'switch case ending with continue 2, then unset' => ['switch ($x) { case 1: $v = 1; continue 2; default: break; } unset($v);', false],
        'switch case ending with continue (acts like break), then unset' => ['switch ($x) { case 1: $v = 1; continue; default: break; } unset($v);', true],
        'continue 2 in an if in a switch case, then unset' => ['switch ($x) { case 1: if ($c) { $v = 1; continue 2; } break; } unset($v);', false],
        'continue 2 in try/finally in a switch case, then unset' => ['switch ($x) { case 1: try { $v = 1; continue 2; } finally { echo "f"; } default: break; } unset($v);', false],
        'switch case falling through to continue 2, then unset' => ['switch ($x) { case 1: $v = 1; case 2: continue 2; default: break; } unset($v);', false],
        'switch case returning or continuing 2, then unset' => ['switch ($x) { case 1: if ($c) { return; } $v = 1; continue 2; default: break; } unset($v);', false],
        'continue 3 from a switch in a nested loop, then unset' => ['foreach ($xs as $y) { switch ($y) { case 1: $v = 1; continue 3; default: break; } } unset($v);', false],
        'continue 2 from a switch in a nested loop (continues the nested loop), then unset' => ['foreach ($xs as $y) { switch ($y) { case 1: $v = 1; continue 2; default: break; } unset($v); } unset($v);', true],
        'break in finally' => ['try { $v = 1; } finally { break; }', true],
    ];

    /**
     * @return array<string,array{0:string,1:string,2:string,3:bool}>
     */
    public static function backEdgeProvider(): array
    {
        $result = [];
        foreach (self::LOOP_KINDS as $kind => [$start, $end]) {
            foreach (self::BODY_ENDS as $name => [$body_end, $is_reported]) {
                if ($name === 'call that never returns' && ($kind === 'for' || $kind === 'while')) {
                    // Known limitation: BlockAnalysisVisitor computes (and caches on the nodes) the exit status of the body of
                    // a `for` or `while` loop without the code base before analyzing it, so the call is not known to never return.
                    $is_reported = false;
                }
                $result["$kind, $name"] = [$start, $end, $body_end, $is_reported];
            }
        }
        // Loops whose condition is a constant
        $result['do-while (false)'] = ['do {', '} while (false);', '$v = 1;', true];
        $result['do-while (0) with continue'] = ['do {', '} while (0);', '$v = 1; continue;', true];
        $result['do-while (false) used as a block with break'] = ['do {', '} while (false);', 'if ($c) { $v = 1; break; } $v = 2;', true];
        $result['while (false)'] = ['while (false) {', '}', '$v = 1;', true];
        $result['while (true) with break'] = ['while (true) {', '}', '$v = 1; break;', true];
        $result['while (true) with conditional break'] = ['while (true) {', '}', '$v = 1; if ($c) { break; }', false];
        $result['for (;;)'] = ['for (;;) {', '}', '$v = 1; if ($c) { break; }', false];
        $result['for with a variable condition'] = ['for ($i = 0; $i < 1; $i++) {', '}', '$v = 1;', false];
        return $result;
    }

    /**
     * @dataProvider backEdgeProvider
     */
    public function testBackEdges(string $loop_start, string $loop_end, string $body_end, bool $is_reported): void
    {
        $code = "<?php\nfunction loop_test_never(): never { exit(1); }\n"
            . "function loop_test_fn(bool \$c, array \$xs, int \$x): void {\n"
            . "    $loop_start\n"
            . "        if (\$c) { echo \$v; }\n"
            . "        $body_end\n"
            . "    $loop_end\n"
            . "    end:\n"
            . "}\n";
        $issues = $this->analyze($code);
        $this->assertSame($is_reported, \in_array('5 PhanUndeclaredVariable', $issues, true), "Issues for\n$code\n" . \implode("\n", $issues));
    }
}

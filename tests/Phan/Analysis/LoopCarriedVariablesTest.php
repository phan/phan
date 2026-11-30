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
}

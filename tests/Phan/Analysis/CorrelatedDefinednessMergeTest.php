<?php

declare(strict_types=1);

namespace Phan\Tests\Analysis;

use Phan\Tests\TestBase;

/**
 * Checks that a variable that is assigned under a condition on a tracked variable (see CorrelatedDefinedness)
 * is still reported as possibly undeclared after each construct that may skip that assignment entirely
 * (a catch that may not run, a loop with no iterations, a switch, a short-circuiting operator, `?->`, `match`, ...):
 * the cases recorded for the assignment must not survive the merge that adds the "not assigned" alternative.
 *
 * The code is generated for each construct and analyzed by Phan (in a separate process).
 */
final class CorrelatedDefinednessMergeTest extends TestBase
{
    /** The assignment of $v under the condition on $flag, as a statement */
    private const ASSIGN_STATEMENT = 'if ($flag) { $v = 1; }';

    /** The assignment of $v under the condition on $flag, as an expression */
    private const ASSIGN_EXPRESSION = '($flag ? ($v = 1) : 0)';

    /** Statements that may skip the statement `%s` */
    private const STATEMENT_CONSTRUCTS = [
        'try { work(); %s } catch (Exception $e) {}',
        'try { work(); } catch (Exception $e) { %s }',
        'try { work(); } catch (RuntimeException $e) { %s } catch (LogicException $e) {}',
        'foreach ($xs as $_) { %s }',
        'foreach ($xs as $_) { if ($c) { continue; } %s }',
        'foreach ($xs as $_) { if ($c) { break; } %s }',
        'for ($i = 0; $i < $n; $i++) { %s }',
        'while ($c) { %s }',
        'do { if ($c) { break; } %s } while (false);',
        'switch ($n) { case 1: %s break; }',
        'switch ($n) { case 1: %s break; default: break; }',
        'switch ($n) { case 1: break; default: %s }',
        'if ($c) { %s }',
        'if ($c) {} else { %s }',
        'if ($c) {} elseif ($d) { %s }',
        'if ($c) { try { work(); %s } catch (Exception $e) {} }',
        'try { if ($c) { %s } } finally {}',
        '$f = function () use ($flag) { %s };',
    ];

    /** Expressions that may skip the expression `%s` */
    private const EXPRESSION_CONSTRUCTS = [
        '$c && %s;',
        '$c || %s;',
        '$c and %s;',
        '$c ? %s : 0;',
        '$c ? 0 : %s;',
        '$c ?: %s;',
        '$o ?? %s;',
        '$o?->m(%s);',
        '$o?->p[%s];',
        'match ($n) { 1 => %s, default => 0 };',
        'match ($n) { 1 => 0, default => %s };',
        '$f = fn() => %s;',
    ];

    public function testAssignmentThatMaySkipIsReported(): void
    {
        $functions = [];
        $use_lines = [];
        $line = 4;
        $constructs = [];
        foreach (self::STATEMENT_CONSTRUCTS as $construct) {
            $constructs[] = \sprintf($construct, self::ASSIGN_STATEMENT);
        }
        foreach (self::EXPRESSION_CONSTRUCTS as $construct) {
            $constructs[] = \sprintf($construct, self::ASSIGN_EXPRESSION);
        }
        foreach ($constructs as $i => $construct) {
            $functions[] = "function f$i(bool \$flag, bool \$c, bool \$d, int \$n, array \$xs, ?object \$o) {\n    $construct\n    if (\$flag) { echo \$v; }\n}";
            $use_lines[$line + 2] = $construct;
            $line += 4;
        }
        $code = "<?php\nfunction work(): void {}\n\n" . \implode("\n", $functions) . "\n";
        $output = self::runPhan($code);
        $reported = [];
        foreach (\explode("\n", $output) as $output_line) {
            if (\preg_match('/:(\d+) PhanPossiblyUndeclaredVariable Variable \$v is possibly undeclared/', $output_line, $matches)) {
                $reported[(int)$matches[1]] = true;
            }
            if (\preg_match('/PhanSyntaxError|PhanInvalidNode/', $output_line)) {
                $this->fail("The generated code is invalid: $output_line");
            }
        }
        $missed = [];
        foreach ($use_lines as $use_line => $construct) {
            if (!isset($reported[$use_line]) && !\str_contains($construct, 'function') && !\str_contains($construct, 'fn()')) {
                $missed[] = $construct;
            }
        }
        $this->assertSame([], $missed, "\$v must be reported as possibly undeclared after these (Phan output:\n$output)");
    }

    /**
     * @return string the issues that Phan reports for the code $code
     */
    private static function runPhan(string $code): string
    {
        $dir = \sys_get_temp_dir() . '/phan-correlated-' . \getmypid();
        @\mkdir($dir);
        $file = "$dir/generated.php";
        \file_put_contents($file, $code);
        try {
            $phan = \dirname(__DIR__, 3) . '/phan';
            // An array command avoids the quoting rules of cmd.exe on Windows
            $process = \proc_open([\PHP_BINARY, $phan, '-n', '--no-progress-bar', '--disable-cache', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!\is_resource($process)) {
                throw new \RuntimeException('Failed to start Phan');
            }
            $output = (string)\stream_get_contents($pipes[1]);
            $output .= (string)\stream_get_contents($pipes[2]);
            \fclose($pipes[1]);
            \fclose($pipes[2]);
            \proc_close($process);
        } finally {
            @\unlink($file);
            @\rmdir($dir);
        }
        return $output;
    }

    /**
     * Calls that receive the tested variable $flag: only a call of an internal function that takes it by value keeps it tracked.
     * (true: $v must be reported after the call; false: the call can't modify $flag, so $v is defined)
     */
    private const CALLS = [
        'user_by_value($flag);' => true,
        'user_by_ref($flag);' => true,
        // (The unpacked array is a copy: these can't modify $flag)
        'user_by_ref(...[$flag]);' => false,
        'user_by_value(x: $flag);' => true,
        '$o->m($flag);' => true,
        '$o?->m($flag);' => true,
        'C::m($flag);' => true,
        'new C($flag);' => true,
        '$cb($flag);' => true,
        '(function ($x) {})($flag);' => true,
        'settype($flag, "bool");' => true,
        'sort($flag);' => true,
        'strlen(...[$flag]);' => false,
        'strlen(nope: $flag);' => true,
        '$this->privateMethod($flag);' => true,
        '$this->finalMethod($flag);' => true,
        'self::privateStatic($flag);' => true,
        'static::privateStatic($flag);' => true,
        'parent::parentMethod($flag);' => true,
        'is_bool($flag);' => false,
        '\is_bool($flag);' => false,
        'var_export($flag, true);' => false,
        'echo $flag ? 1 : 0;' => false,
    ];

    public function testSubjectPassedToCallIsReported(): void
    {
        $methods = [];
        $expected = [];
        $line = 13;
        $i = 0;
        foreach (self::CALLS as $call => $is_reported) {
            $methods[] = "    public function m$i(bool \$flag, object \$o, callable \$cb) {\n        if (\$flag) { \$v = 1; }\n        $call\n        if (\$flag) { echo \$v; }\n    }";
            $expected[$line + 3] = [$call, $is_reported];
            $line += 5;
            $i++;
        }
        $code = "<?php\nfunction user_by_value(\$x) {}\nfunction user_by_ref(&\$x) {}\nclass C { public function __construct(\$x) {} public static function m(\$x) {} }\n"
            . "class P { public function parentMethod(\$x) {} }\n"
            . "final class K extends P {\n"
            . "    private function privateMethod(\$x) {}\n"
            . "    final public function finalMethod(\$x) {}\n"
            . "    private static function privateStatic(\$x) {}\n"
            . "    public function unused(): void {}\n"
            . "    public function unused2(): void {}\n"
            . "    public function unused3(): void {}\n"
            . \implode("\n", $methods) . "\n}\n";
        $output = self::runPhan($code);
        $reported = [];
        foreach (\explode("\n", $output) as $output_line) {
            if (\preg_match('/:(\d+) PhanPossiblyUndeclaredVariable Variable \$v is possibly undeclared/', $output_line, $matches)) {
                $reported[(int)$matches[1]] = true;
            }
            if (\preg_match('/PhanSyntaxError|PhanInvalidNode/', $output_line)) {
                $this->fail("The generated code is invalid: $output_line");
            }
        }
        $wrong = [];
        foreach ($expected as $use_line => [$call, $is_reported]) {
            if (isset($reported[$use_line]) !== $is_reported) {
                $wrong[] = ($is_reported ? 'not reported: ' : 'reported: ') . $call;
            }
        }
        $this->assertSame([], $wrong, "Phan output:\n$output");
    }
}

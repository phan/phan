<?php

declare(strict_types=1);

namespace Phan\Tests\Analysis;

use Phan\Tests\TestBase;
use RuntimeException;

/**
 * The type that a property with a declared nullable type (`?array`) has in a scope after each way of writing it (see PropertyWrites),
 * for each form of access: `$this->p`, `$obj->p`, `self::$p`, `ClassName::$p`, `parent::$p`, a dynamic name that is a known string,
 * a receiver that is a union of two classes, a write through another variable that refers to the same object,
 * and a write in a branch (after the type inferred in the scope that contains the branch).
 *
 * One file with two functions for each combination is analyzed once (by running Phan):
 * - after the property was assigned a non-null value (`P = ['a' => []]`): the read after the write is or is not reported as nullable,
 *   an offset that the shape from before the write does not have is not reported (for the writes that are not tracked),
 *   and a read after a later `P = null` is reported;
 * - without an assignment before the write (the property may be null): the read after the write is or is not reported as nullable.
 *   A write that does not guarantee a value that is not null must keep that report.
 */
final class PropertyWriteTableTest extends TestBase
{
    /**
     * The ways of writing the property `P` (replaced by the access), with:
     * - whether the property is not null after the write when it was not null before;
     * - whether the property is not null after the write when it may have been null before;
     * - whether the shape inferred before the write is forgotten (`P[5]` is not reported)
     */
    private const WRITES = [
        'assignment' => ['P = [1];', true, true, false],
        'assignment in a branch' => ['if (\rand(0, 1)) { P = [1]; }', true, false, false],
        'offset' => ["P['b'] = [1];", true, true, false],
        'destructuring' => ['[P] = [[1]];', true, true, false],
        'reference output' => ["\\preg_match('/x/', 'x', P);", true, true, false],
        'param-out' => ['paramOut(P);', true, true, false],
        'foreach target' => ['foreach ([[1]] as P) {}', true, true, false],
        'foreach target, maybe no iteration' => ['foreach (lists() as P) {}', true, false, false],
        'whole-property reference' => ['$r = &P; $r = [1];', false, false, true],
        'reference to offset' => ["\$r = &P['a']; \$r = [1];", true, true, true],
        'foreach by reference' => ['foreach (P as &$v) { $v = [1]; }', true, false, true],
        'reference in array' => ['$refs = [&P]; $refs[0] = [1];', false, false, true],
        'reference destructuring' => ["['a' => &\$r] = P; \$r = [1];", true, false, true],
        'internal reference parameter' => ['\sort(P);', true, true, true],
        'user reference parameter' => ['touchReference(P);', false, false, true],
        'offset as reference argument' => ["\\sort(P['a']);", true, true, true],
        'ignored reference' => ['ignoredReference(P);', true, false, false],
        'ignored reference to offset' => ["ignoredReference(P['a']);", true, false, false],
    ];

    /**
     * The writes after which a static property that may have been null is not reported, as on v6 (a limitation; also for `self::$p in a branch`):
     * after the branches merge, the static property has the type of the write on one branch and its declared type `?array` on the other,
     * and `array|?array` is accepted where `array` is expected (only a part of the types must be compatible).
     * (After `if (self::$p === null) { self::$p = [...]; }`, the same leniency is what avoids a false positive.)
     */
    private const NOT_REPORTED_FROM_NULL_FOR_STATIC_PROPERTIES = ['assignment in a branch', 'foreach target, maybe no iteration'];

    /**
     * The forms of access: [the access for the write, the access for the reads,
     * where the function is declared ('class' for a method of PWT\C, 'child' for one of PWT\D, '' for a function),
     * whether the method is static, a statement before the write, the parameter list of a function,
     * the writes it is used for (null for all of them),
     * whether the read after the write is reported when the property may have been null before (the write may not change what is read),
     * the statement that contains the write (`%s`)]
     */
    private const RECEIVERS = [
        '$this->p' => ['$this->p', '$this->p', 'class', false, '', '', null, false, '%s'],
        '$obj->p' => ['$obj->p', '$obj->p', '', false, '', 'C $obj', null, false, '%s'],
        'self::$p' => ['self::$sp', 'self::$sp', 'class', true, '', '', null, false, '%s'],
        'ClassName::$p' => ['\\PWT\\C::$sp', '\\PWT\\C::$sp', '', false, '', '', null, false, '%s'],
        'parent::$p' => ['parent::$sp', 'parent::$sp', 'child', true, '', '', null, false, '%s'],
        // A dynamic name that is a known string: the same property as `$obj->p`
        '$obj->$name' => ['$obj->$name', '$obj->p', '', false, '$name = \'p\';', 'C $obj', null, false, '%s'],
        // The property of each class that the variable may be an instance of (after a write that is not tracked, what was inferred is forgotten:
        // a read gives the type of the property of one of the classes)
        'C|C2 $box' => ['$box->p', '$box->p', '', false, '', 'C|C2 $box', null, false, '%s'],
        // A write through another variable that may refer to the same object: what was inferred for `$obj->p` also gets the type after the write
        // (or is forgotten after a reference to the whole property), and the property of an object without an inferred type keeps its declared type
        '$alias = $obj' => ['$alias->p', '$obj->p', '', false, '$alias = $obj;', 'C $obj', null, true, '%s'],
        // A write in a branch, after the type inferred in the scope that contains it: the types of both branches
        '$this->p in a branch' => ['$this->p', '$this->p', 'class', false, '', '', null, true, 'if (\rand(0, 1)) { %s }'],
        'self::$p in a branch' => ['self::$sp', 'self::$sp', 'class', true, '', '', null, true, 'if (\rand(0, 1)) { %s }'],
    ];

    /** @var ?array<int,list<string>> the issues reported for the generated file, by line */
    private static $issues_by_line = null;

    /**
     * @var array<string,array{read:int,offset:?int,null_read:int,read_from_null:int,non_null:bool,non_null_from_null:bool}>
     * for each combination, the lines of the reads and what is expected
     */
    private static $cells = [];

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function combinationProvider(): array
    {
        $result = [];
        foreach (self::WRITES as $write_name => $_) {
            foreach (self::RECEIVERS as $receiver_name => $receiver) {
                if ($receiver[6] === null || \in_array($write_name, $receiver[6], true)) {
                    $result["$write_name, $receiver_name"] = [$write_name, $receiver_name];
                }
            }
        }
        return $result;
    }

    /**
     * @dataProvider combinationProvider
     */
    public function testWrite(string $write_name, string $receiver_name): void
    {
        $issues_by_line = self::getIssuesByLine();
        $cell = self::$cells["$write_name, $receiver_name"];
        $label = "($write_name, $receiver_name)";
        $this->assertReported($issues_by_line, $cell['read'], !$cell['non_null'], "the read after the write, after a value that is not null $label");
        if ($cell['offset'] !== null) {
            // (It is reported as nullable after the writes that may leave null)
            $this->assertDoesNotMatchRegularExpression('/InvalidDimOffset/', \implode("\n", $issues_by_line[$cell['offset']] ?? []), "an offset that the shape before the write does not have $label");
        }
        $this->assertReported($issues_by_line, $cell['null_read'], true, "the read after `= null` $label");
        $this->assertReported($issues_by_line, $cell['read_from_null'], !$cell['non_null_from_null'], "the read after the write, when the property may have been null $label");
    }

    /**
     * @param array<int,list<string>> $issues_by_line
     */
    private function assertReported(array $issues_by_line, int $line, bool $expect_nullable, string $message): void
    {
        $issues = $issues_by_line[$line] ?? [];
        if ($expect_nullable) {
            $this->assertMatchesRegularExpression('/Nullable|of type null/', \implode("\n", $issues), "reported: $message");
        } else {
            $this->assertSame([], $issues, "not reported: $message");
        }
    }

    /**
     * @return array<int,list<string>>
     */
    private static function getIssuesByLine(): array
    {
        if (self::$issues_by_line !== null) {
            return self::$issues_by_line;
        }
        $lines = [
            '<?php',
            'namespace PWT;',
            'function takesArray(array $a): int { return \count($a); }',
            'function touchReference(&$a): void {}',
            '/** @param mixed $a @phan-ignore-reference */',
            'function ignoredReference(&$a): void {}',
            '/** @param-out array{0:string} $a */',
            'function paramOut(&$a): void { $a = [\'x\']; }',
            '/** @return list<array> */',
            'function lists(): array { return []; }',
            'class C2 { public ?array $p = null; }',
        ];
        $methods = ['class' => [], 'child' => []];
        $i = 0;
        foreach (self::WRITES as $write_name => [$write, $non_null, $non_null_from_null, $shape_forgotten]) {
            foreach (self::RECEIVERS as $receiver_name => [$write_access, $read_access, $where, $is_static, $setup, $params, $only, $reported_from_null, $statement]) {
                if ($only !== null && !\in_array($write_name, $only, true)) {
                    continue;
                }
                $key = "$write_name, $receiver_name";
                $write_code = \sprintf($statement, \str_replace('P', $write_access, $write));
                $functions = [];
                foreach ([true, false] as $has_value_before) {
                    $i++;
                    $body = $setup !== '' ? ["        $setup"] : [];
                    if ($has_value_before) {
                        // A shape that the writes that are not tracked do not keep: there is no `P[5]`
                        $body[] = "        {$read_access} = ['a' => []];";
                    }
                    $body[] = "        $write_code";
                    $body[] = "        takesArray({$read_access});";
                    if ($has_value_before && $shape_forgotten) {
                        $body[] = "        \$x = {$read_access}[5];";
                    }
                    if ($has_value_before) {
                        $body[] = "        {$read_access} = null;";
                        $body[] = "        takesArray({$read_access});";
                    }
                    $header = $where === ''
                        ? ["function f{$i}($params): void {"]
                        : ['    public ' . ($is_static ? 'static ' : '') . "function m{$i}(): void {"];
                    $functions[] = [\array_merge($header, $body, [$where === '' ? '}' : '    }']), $has_value_before, \count($header) + ($setup !== '' ? 1 : 0)];
                }
                self::$cells[$key] = [
                    'read' => 0,
                    'offset' => null,
                    'null_read' => 0,
                    'read_from_null' => 0,
                    'non_null' => $non_null && !($receiver_name === 'C|C2 $box' && $shape_forgotten),
                    'non_null_from_null' => ($non_null_from_null && !$reported_from_null && !($receiver_name === 'C|C2 $box' && $shape_forgotten))
                        || (\str_contains($read_access, '::') && \in_array($write_name, self::NOT_REPORTED_FROM_NULL_FOR_STATIC_PROPERTIES, true))
                        || ($receiver_name === 'self::$p in a branch' && $non_null_from_null),
                ];
                foreach ($functions as $function) {
                    if ($where === '') {
                        self::addFunction($lines, $key, $function, $shape_forgotten);
                    } else {
                        $methods[$where][] = [$key, $function, $shape_forgotten];
                    }
                }
            }
        }
        foreach (['class' => 'class C', 'child' => 'class D extends C'] as $where => $declaration) {
            $lines[] = $declaration . ' {';
            if ($where === 'class') {
                $lines[] = '    public ?array $p = null;';
                $lines[] = '    public static ?array $sp = null;';
            }
            foreach ($methods[$where] as [$key, $function, $shape_forgotten]) {
                self::addFunction($lines, $key, $function, $shape_forgotten);
            }
            $lines[] = '}';
        }
        $directory = \sys_get_temp_dir() . '/phan_property_write_table_' . \getmypid();
        if (!\is_dir($directory)) {
            \mkdir($directory, 0700, true);
        }
        $file = "$directory/table.php";
        \file_put_contents($file, \implode("\n", $lines) . "\n");
        $command = [\PHP_BINARY, \dirname(__DIR__, 3) . '/phan', '--no-progress-bar', '-n', '--disable-cache', '--output-mode', 'text', $file];
        $process = \proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory);
        if (!\is_resource($process)) {
            throw new RuntimeException('Failed to start Phan');
        }
        $stdout = (string)\stream_get_contents($pipes[1]);
        $stderr = (string)\stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        \proc_close($process);
        \unlink($file);
        \rmdir($directory);
        $issues_by_line = [];
        // Windows: lines end in "\r\n", and a path may start with a drive letter
        foreach (\preg_split('/\R/', $stdout) ?: [] as $issue) {
            if (\preg_match('/^.*?:(\d+) (Phan\w+) (.*)$/D', $issue, $match)) {
                $issue_type = $match[2];
                if (\in_array($issue_type, ['PhanUnusedVariable', 'PhanUnusedVariableReference', 'PhanUnreferencedFunction', 'PhanEmptyForeachBody'], true)) {
                    continue;
                }
                $issues_by_line[(int)$match[1]][] = "$issue_type $match[3]";
            }
        }
        if (!$issues_by_line) {
            // Every combination expects a report after `= null`, so this is a failure to run Phan or to read its output
            throw new RuntimeException("Saw no issues from Phan. stdout: $stdout\nstderr: $stderr");
        }
        return self::$issues_by_line = $issues_by_line;
    }

    /**
     * Adds the lines of a function for the combination $key, and records the lines of its reads.
     * @param list<string> $lines
     * @param array{0:list<string>,1:bool,2:int} $function [lines, whether a value is assigned before the write, the number of lines before it]
     */
    private static function addFunction(array &$lines, string $key, array $function, bool $shape_forgotten): void
    {
        [$function_lines, $has_value_before, $before] = $function;
        // The line of the first statement of the body that is generated for each combination: the assignment, or the write
        $first = \count($lines) + 1 + $before;
        \array_push($lines, ...$function_lines);
        if (!$has_value_before) {
            // write, read
            self::$cells[$key]['read_from_null'] = $first + 1;
            return;
        }
        // assignment, write, read, [offset read], `= null`, read
        self::$cells[$key]['read'] = $first + 2;
        if ($shape_forgotten) {
            self::$cells[$key]['offset'] = $first + 3;
        }
        self::$cells[$key]['null_read'] = $first + ($shape_forgotten ? 5 : 4);
    }
}

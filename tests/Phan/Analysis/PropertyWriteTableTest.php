<?php

declare(strict_types=1);

namespace Phan\Tests\Analysis;

use Phan\Tests\TestBase;
use RuntimeException;

/**
 * The type that a property with a declared nullable type has in a scope after each way of writing it (see PropertyWrites),
 * for each form of access: `$this->p`, `$obj->p`, `self::$p`, `ClassName::$p` and `parent::$p`.
 *
 * One file with a function for each combination is analyzed once (by running Phan). For each combination:
 * - after the write, reading the property is not reported as possibly null, and an offset that a shape from before the write
 *   does not have is not reported (for the writes that are not tracked);
 * - after a later `= null`, reading the property is reported as possibly null.
 */
final class PropertyWriteTableTest extends TestBase
{
    /** Whether the write is tracked precisely (the type of what was written is used) */
    private const PRECISE = true;
    private const UNTRACKED = false;

    /**
     * The ways of writing the property `P` (replaced by the access), and whether they are precise
     */
    private const WRITES = [
        'assignment' => ['P = [1];', self::PRECISE],
        'offset' => ["P['b'] = [1];", self::PRECISE],
        'destructuring' => ['[P] = [[1]];', self::PRECISE],
        'reference output' => ["preg_match('/x/', 'x', P);", self::PRECISE],
        'foreach target' => ['foreach ([[1]] as P) {}', self::PRECISE],
        'reference' => ['$r = &P; $r = [1];', self::UNTRACKED],
        'reference to offset' => ["\$r = &P['a']; \$r = [1];", self::UNTRACKED],
        'foreach by reference' => ['foreach (P as &$v) { $v = [1]; }', self::UNTRACKED],
        'reference in array' => ['$refs = [&P]; $refs[0] = [1];', self::UNTRACKED],
        'reference destructuring' => ["['a' => &\$r] = P; \$r = [1];", self::UNTRACKED],
        'read-write reference parameter' => ['sort(P);', self::UNTRACKED],
        'user reference parameter' => ['touchReference(P);', self::UNTRACKED],
        'offset as reference argument' => ["sort(P['a']);", self::UNTRACKED],
    ];

    /**
     * The forms of access: [the access, where the function is declared ('class' for a method of PWT\C, 'child' for one of PWT\D, '' for a function),
     * whether the method is static]
     */
    private const RECEIVERS = [
        '$this->p' => ['$this->p', 'class', false],
        '$obj->p' => ['$obj->p', '', false],
        'self::$p' => ['self::$sp', 'class', true],
        'ClassName::$p' => ['\\PWT\\C::$sp', '', false],
        'parent::$p' => ['parent::$sp', 'child', true],
    ];

    /** @var ?array<int,list<string>> the issues reported for the generated file, by line */
    private static $issues_by_line = null;

    /** @var array<string,array{0:int,1:?int,2:int}> for each combination, the lines of the read after the write, of the offset read, and of the read after `= null` */
    private static $lines = [];

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function combinationProvider(): array
    {
        $result = [];
        foreach (self::WRITES as $write_name => $_) {
            foreach (self::RECEIVERS as $receiver_name => $_) {
                $result["$write_name, $receiver_name"] = [$write_name, $receiver_name];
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
        [$read_line, $offset_line, $null_line] = self::$lines["$write_name, $receiver_name"];
        $this->assertSame([], $issues_by_line[$read_line] ?? [], "the read after the write ($write_name, $receiver_name)");
        if ($offset_line !== null) {
            $this->assertSame([], $issues_by_line[$offset_line] ?? [], "an offset that the shape before the write does not have ($write_name, $receiver_name)");
        }
        $null_issues = \implode("\n", $issues_by_line[$null_line] ?? []);
        $this->assertMatchesRegularExpression('/Nullable|null/', $null_issues, "the read after `= null` ($write_name, $receiver_name)");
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
        ];
        $methods = ['class' => [], 'child' => []];
        $i = 0;
        foreach (self::WRITES as $write_name => [$write, $is_precise]) {
            foreach (self::RECEIVERS as $receiver_name => [$access, $where, $is_static]) {
                $i++;
                $body = [
                    // A shape that the writes below do not keep: `P['a']` is an array, and there is no `P[5]`
                    "        {$access} = ['a' => []];",
                    '        ' . \str_replace('P', $access, $write),
                    "        takesArray({$access});",
                ];
                if (!$is_precise) {
                    $body[] = "        \$x = {$access}[5];";
                }
                $body[] = "        {$access} = null;";
                $body[] = "        takesArray({$access});";
                $header = $where === ''
                    ? ["function f{$i}(C \$obj): void {"]
                    : ['    public ' . ($is_static ? 'static ' : '') . "function m{$i}(): void {"];
                $function_lines = \array_merge($header, $body, [$where === '' ? '}' : '    }']);
                $key = "$write_name, $receiver_name";
                if ($where === '') {
                    $start = \count($lines) + 1;
                    \array_push($lines, ...$function_lines);
                } else {
                    $methods[$where][] = [$key, $function_lines];
                    continue;
                }
                self::recordLines($key, $start, $is_precise);
            }
        }
        foreach (['class' => 'class C', 'child' => 'class D extends C'] as $where => $declaration) {
            $lines[] = $declaration . ' {';
            if ($where === 'class') {
                $lines[] = '    public ?array $p = null;';
                $lines[] = '    public static ?array $sp = null;';
            }
            foreach ($methods[$where] as [$key, $function_lines]) {
                $start = \count($lines) + 1;
                \array_push($lines, ...$function_lines);
                self::recordLines($key, $start, self::WRITES[\explode(', ', $key)[0]][1]);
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
     * @param int $start the line of the declaration of the function for the combination $key
     */
    private static function recordLines(string $key, int $start, bool $is_precise): void
    {
        // The lines of the function: declaration, shape, write, read, [offset read], `= null`, read
        $read_line = $start + 3;
        $offset_line = $is_precise ? null : $start + 4;
        $null_read_line = $start + ($is_precise ? 5 : 6);
        self::$lines[$key] = [$read_line, $offset_line, $null_read_line];
    }
}

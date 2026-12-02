<?php

declare(strict_types=1);

namespace Phan\Tests\Analysis;

use Phan\Tests\TestBase;
use RuntimeException;

/**
 * The type of each kind of argument after each form of a call of a function or method with an `(at)param-out` annotation.
 *
 * One file with a method for each combination is analyzed once (by running Phan). Each method makes the call and asks for the type of the argument
 * (`'@phan-debug-var $o'`; for a property, of a copy of it), and the issues on the line of the call are checked:
 * - a call that runs the body (`replace`): the argument has the type of the annotation; a property whose declared type does not accept it is reported;
 * - a call with `?->` on something that can be null (`may_not_run`): the argument may also keep what it had, and a variable that the call
 *   would define is possibly undefined; a property is a write that is not tracked (its declared type);
 * - a call of a generator (`deferred`): as `may_not_run`, but the call creates a variable that was not defined (null);
 * - a call of one of several methods of which one has no annotation (`fallback`): analyzed as without the annotations (what the bodies assign),
 *   not with the type of the annotation.
 */
final class ParamOutTableTest extends TestBase
{
    /** The type of the annotations of the callees (`B` is the one of the other class for 'callees with different annotations') */
    private const A = 'array{a:int}';
    private const B = 'array{b:string}';

    /** The forms of the call: [statement before the call, the call (ARG is the argument), mode, the type of the output] */
    private const FORMS = [
        'function' => ['', 'fA(ARG);', 'replace', self::A],
        'static method' => ['', 'S::sA(ARG);', 'replace', self::A],
        'instance method' => ['$obj = new S();', '$obj->iA(ARG);', 'replace', self::A],
        'nullsafe, nullable receiver' => ['$obj = \rand(0, 1) ? new S() : null;', '$obj?->iA(ARG);', 'may_not_run', self::A],
        'nullsafe, non-null receiver' => ['$obj = new S();', '$obj?->iA(ARG);', 'replace', self::A],
        'new' => ['', '$n = new N(ARG);', 'replace', self::A],
        'closure' => ["\$c = /** @param-out array{a:int} \$o */ function (&\$o): void { \$o = ['a' => 1]; };", '$c(ARG);', 'replace', self::A],
        'first-class callable' => ['$f = fA(...);', '$f(ARG);', 'replace', self::A],
        'callees with the same annotation' => ['$r = \rand(0, 1) ? new S() : new S2();', '$r->iA(ARG);', 'replace', self::A],
        'callees with different annotations' => ['$r = \rand(0, 1) ? new S() : new SB();', '$r->iA(ARG);', 'replace', self::A . '|' . self::B],
        'a callee without an annotation' => ['$r = \rand(0, 1) ? new S() : new SN();', '$r->iA(ARG);', 'fallback', self::A],
        'generator' => ['', '$g = gA(ARG);', 'deferred', self::A],
        'generator method that may be overridden' => ['$obj = new S();', '$g = $obj->gA(ARG);', 'deferred', self::A],
        'new with several classes' => ['$class = \rand(0, 1) ? N::class : N2::class;', '$n = new $class(ARG);', 'replace', self::A],
        'dynamic method name' => ["\$obj = new S();\n        \$name = \\rand(0, 1) ? 'iA' : 'iA2';", '$obj->$name(ARG);', 'replace', self::A],
    ];

    /**
     * The calls of several functions or methods that take an array by reference and give it the type string:
     * each of them checks the argument as it is passed (not with the type that another one assigns to it): [statement before the call, the call]
     */
    private const INPUT_FORMS = [
        'union of closures' => ['$f = \rand(0, 1) ? takesArrayA(...) : takesArrayB(...);', '$f(ARG);'],
        'union of objects' => ['$r = \rand(0, 1) ? new TA() : new TB();', '$r->take(ARG);'],
        'new with several classes' => ['$class = \rand(0, 1) ? TA::class : TB::class;', '$n = new $class(ARG);'],
        'dynamic method name' => ["\$r = new TA();\n        \$name = \\rand(0, 1) ? 'take' : 'take2';", '$r->$name(ARG);'],
    ];

    /** The arguments for INPUT_FORMS: [statement before the call, the argument, the expression whose type is checked, whether it is read through a copy] */
    private const INPUT_TARGETS = [
        'variable' => ['$o = [];', '$o', '$o', false],
        'array element' => ["\$a = ['k' => []];", "\$a['k']", '$a', false],
        'property' => ['', '$this->u', '$this->u', true],
        'static property' => ['', 'self::$su', 'self::$su', true],
    ];

    /** The arguments: [statement before the call, the argument, the expression whose type is checked, whether it is read through a copy] */
    private const TARGETS = [
        'undefined variable' => ['', '$o', '$o', false],
        'defined variable' => ['$o = [];', '$o', '$o', false],
        'possibly undefined variable' => ['if (\rand(0, 1)) { $o = []; }', '$o', '$o', false],
        'array element' => ["\$a = ['k' => []];", "\$a['k']", '$a', false],
        'null array element' => ["\$a = ['k' => null];", "\$a['k']", '$a', false],
        'nullable property' => ['', '$this->p', '$this->p', true],
        'non-null property' => ['', '$this->q', '$this->q', true],
        'static property' => ['', 'self::$sp', 'self::$sp', true],
        'property of another type' => ['', '$this->n', '$this->n', true],
    ];

    /** @var ?array<int,list<string>> the issues reported for the generated file, by line */
    private static $issues_by_line = null;

    /** @var array<string,array{call:int,debug:int}> the lines of the call and of the debug annotation of each combination */
    private static $cells = [];

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function combinationProvider(): array
    {
        $result = [];
        foreach (self::FORMS as $form_name => $_) {
            foreach (self::TARGETS as $target_name => $_) {
                $result["$form_name, $target_name"] = [$form_name, $target_name];
            }
        }
        return $result;
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function inputCombinationProvider(): array
    {
        $result = [];
        foreach (self::INPUT_FORMS as $form_name => $_) {
            foreach (self::INPUT_TARGETS as $target_name => $_) {
                $result["$form_name, $target_name"] = [$form_name, $target_name];
            }
        }
        return $result;
    }

    /**
     * @dataProvider inputCombinationProvider
     */
    public function testInputCheckedBeforeOutputs(string $form_name, string $target_name): void
    {
        $issues_by_line = self::getIssuesByLine();
        $cell = self::$cells["input: $form_name, $target_name"];
        $label = "($form_name, $target_name)";
        $this->assertDoesNotMatchRegularExpression('/PhanTypeMismatch/', \implode("\n", $issues_by_line[$cell['call']] ?? []), "each function checks the argument as it is passed $label");
        $this->assertSame(self::normalize($target_name === 'array element' ? 'array{k:string}' : 'string'), self::normalize(self::getDebugType($issues_by_line, $cell, $label)), "the type after the call $label");
    }

    /**
     * @param array<int,list<string>> $issues_by_line
     * @param array{call:int,debug:int} $cell
     */
    private static function getDebugType(array $issues_by_line, array $cell, string $label): string
    {
        // (Phan reports the annotation at the line of the statement before it, or at its own line)
        $debug = '';
        for ($line = $cell['call']; $line <= $cell['debug']; $line++) {
            $debug .= \implode("\n", \preg_grep('/^PhanDebugAnnotation/', $issues_by_line[$line] ?? [])) . "\n";
        }
        if (!\preg_match('/^PhanDebugAnnotation .* union type (.*)$/m', $debug, $match)) {
            throw new RuntimeException("no type for $label: $debug");
        }
        return $match[1];
    }

    /**
     * @dataProvider combinationProvider
     */
    public function testCall(string $form_name, string $target_name): void
    {
        $issues_by_line = self::getIssuesByLine();
        $cell = self::$cells["$form_name, $target_name"];
        [, , $mode, $out] = self::FORMS[$form_name];
        $label = "($form_name, $target_name)";
        $actual = self::normalize(self::getDebugType($issues_by_line, $cell, $label));
        $call_issues = \implode("\n", $issues_by_line[$cell['call']] ?? []);
        if ($mode === 'fallback') {
            // As without the annotations: not the type of the annotation (what the bodies assign, and what the argument was)
            if ($target_name !== 'property of another type') {
                $this->assertNotSame(self::normalize(self::expected('replace', $out, $target_name)), $actual, "not the type of the annotation $label");
            }
            $this->assertDoesNotMatchRegularExpression('/PhanTypeMismatchArgumentPropertyReference/', $call_issues, "the property is not checked against the annotation $label");
            return;
        }
        $this->assertSame(self::normalize(self::expected($mode, $out, $target_name)), $actual, "the type after the call $label");
        if ($target_name === 'property of another type') {
            $this->assertMatchesRegularExpression('/PhanTypeMismatchArgumentPropertyReferenceReal/', $call_issues, "the type of the annotation is checked against the declared type $label");
        } else {
            $this->assertDoesNotMatchRegularExpression('/PhanTypeMismatchArgumentPropertyReference/', $call_issues, "no property reference mismatch $label");
        }
    }

    /**
     * @return string the type that the argument is expected to have after the call (`=` at the end: possibly undefined)
     */
    private static function expected(string $mode, string $out, string $target_name): string
    {
        if ($mode === 'replace' || $mode === 'fallback') {
            switch ($target_name) {
                case 'array element':
                case 'null array element':
                    return "array{k:$out}";
                case 'property of another type':
                    return 'int';
                default:
                    return $out;
            }
        }
        // may_not_run, deferred: also what the argument was before (a variable that was not defined: possibly undefined, or null for a generator)
        $undefined = $mode === 'deferred' ? '|null' : '=';
        switch ($target_name) {
            case 'undefined variable':
                return $out . $undefined;
            case 'defined variable':
                return "$out|array{}";
            case 'possibly undefined variable':
                return "$out|array{}" . $undefined;
            case 'array element':
                return "array{k:$out|array{}}";
            case 'null array element':
                return "array{k:$out|null}";
            case 'nullable property':
            case 'static property':
                // A write that is not tracked: the declared type
                return '?array';
            case 'non-null property':
                return 'array|array{}';
            default:
                return 'int';
        }
    }

    /**
     * @return string the type without its real type, with its members sorted (and `?T` as `T|null`), and `=` at the end if it is possibly undefined
     */
    private static function normalize(string $type): string
    {
        $type = \trim((string)\preg_replace('/\(real=.*\)$/D', '', \trim($type)));
        $possibly_undefined = \str_ends_with($type, '=');
        if ($possibly_undefined) {
            $type = \substr($type, 0, -1);
        }
        $members = [];
        $depth = 0;
        $member = '';
        foreach (\str_split($type) as $c) {
            if ($c === '{' || $c === '<' || $c === '(') {
                $depth++;
            } elseif ($c === '}' || $c === '>' || $c === ')') {
                $depth--;
            } elseif ($c === '|' && $depth === 0) {
                $members[] = $member;
                $member = '';
                continue;
            }
            $member .= $c;
        }
        $members[] = $member;
        $result = [];
        foreach ($members as $member) {
            if (\str_starts_with($member, '?')) {
                $result['null'] = true;
                $member = \substr($member, 1);
            }
            $result[$member] = true;
        }
        $result = \array_keys($result);
        \sort($result);
        return \implode('|', $result) . ($possibly_undefined ? '=' : '');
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
            'namespace POT;',
            '/** @param-out array{a:int} $o */',
            'function fA(&$o): void { $o = [\'a\' => 1]; }',
            '/** @param-out array{a:int} $o */',
            'function gA(&$o): \Generator { $o = [\'a\' => 1]; yield 1; }',
            'class S {',
            '    /** @param-out array{a:int} $o */',
            '    public static function sA(&$o): void { $o = [\'a\' => 1]; }',
            '    /** @param-out array{a:int} $o */',
            '    public function iA(&$o): void { $o = [\'a\' => 1]; }',
            '    /** @param-out array{a:int} $o */',
            '    public function iA2(&$o): void { $o = [\'a\' => 1]; }',
            '    /** @param-out array{a:int} $o */',
            '    public function gA(&$o): \Generator { $o = [\'a\' => 1]; yield 1; }',
            '}',
            'class S2 {',
            '    /** @param-out array{a:int} $o */',
            '    public function iA(&$o): void { $o = [\'a\' => 1]; }',
            '}',
            'class SB {',
            '    /** @param-out array{b:string} $o */',
            '    public function iA(&$o): void { $o = [\'b\' => \'x\']; }',
            '}',
            'class SN {',
            '    /** @param mixed $o */',
            '    public function iA(&$o): void { $o = 1; }',
            '}',
            'class N {',
            '    /** @param-out array{a:int} $o */',
            '    public function __construct(&$o) { $o = [\'a\' => 1]; }',
            '}',
            'class N2 {',
            '    /** @param-out array{a:int} $o */',
            '    public function __construct(&$o) { $o = [\'a\' => 1]; }',
            '}',
            '/** @param-out string $o */',
            'function takesArrayA(array &$o): void { $o = \'a\'; }',
            '/** @param-out string $o */',
            'function takesArrayB(array &$o): void { $o = \'b\'; }',
            'class TA {',
            '    /** @param-out string $o */',
            '    public function __construct(array &$o) { $o = \'a\'; }',
            '    /** @param-out string $o */',
            '    public function take(array &$o): void { $o = \'a\'; }',
            '    /** @param-out string $o */',
            '    public function take2(array &$o): void { $o = \'b\'; }',
            '}',
            'class TB {',
            '    /** @param-out string $o */',
            '    public function __construct(array &$o) { $o = \'b\'; }',
            '    /** @param-out string $o */',
            '    public function take(array &$o): void { $o = \'b\'; }',
            '}',
            'class T {',
            '    public ?array $p = null;',
            '    public array $q = [];',
            '    public static ?array $sp = null;',
            '    public int $n = 0;',
            '    public array|string $u = [];',
            '    public static array|string $su = [];',
        ];
        $i = 0;
        foreach (self::FORMS as $form_name => [$setup, $call]) {
            foreach (self::TARGETS as $target_name => [$target_setup, $argument, $read, $read_copy]) {
                $i++;
                $lines[] = "    public function m$i(): void {";
                foreach ([$setup, $target_setup] as $statements) {
                    foreach ($statements !== '' ? \explode("\n", $statements) : [] as $statement) {
                        $lines[] = '        ' . \trim($statement);
                    }
                }
                $lines[] = '        ' . \str_replace('ARG', $argument, $call);
                $call_line = \count($lines);
                if ($read_copy) {
                    $lines[] = "        \$read = $read;";
                    $read = '$read';
                }
                $lines[] = "        '@phan-debug-var $read';";
                self::$cells["$form_name, $target_name"] = ['call' => $call_line, 'debug' => \count($lines)];
                $lines[] = '    }';
            }
        }
        foreach (self::INPUT_FORMS as $form_name => [$setup, $call]) {
            foreach (self::INPUT_TARGETS as $target_name => [$target_setup, $argument, $read, $read_copy]) {
                $i++;
                $lines[] = "    public function m$i(): void {";
                foreach ([$setup, $target_setup] as $statements) {
                    foreach ($statements !== '' ? \explode("\n", $statements) : [] as $statement) {
                        $lines[] = '        ' . \trim($statement);
                    }
                }
                $lines[] = '        ' . \str_replace('ARG', $argument, $call);
                $call_line = \count($lines);
                if ($read_copy) {
                    $lines[] = "        \$read = $read;";
                    $read = '$read';
                }
                $lines[] = "        '@phan-debug-var $read';";
                self::$cells["input: $form_name, $target_name"] = ['call' => $call_line, 'debug' => \count($lines)];
                $lines[] = '    }';
            }
        }
        $lines[] = '}';
        $directory = \sys_get_temp_dir() . '/phan_param_out_table_' . \getmypid();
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
                $issues_by_line[(int)$match[1]][] = "$match[2] $match[3]";
            }
        }
        if (!$issues_by_line) {
            // Every combination has a debug annotation, so this is a failure to run Phan or to read its output
            throw new RuntimeException("Saw no issues from Phan. stdout: $stdout\nstderr: $stderr");
        }
        return self::$issues_by_line = $issues_by_line;
    }
}

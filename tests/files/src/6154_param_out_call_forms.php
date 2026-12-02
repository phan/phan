<?php

namespace ParamOut6154;

// `@param-out T $x`: the argument passed by reference has the type T after the call (PHPStan, Psalm).

class Preg
{
    /**
     * @param array<mixed> $matches Set by method
     * @param-out array<int|string, string> $matches
     */
    public static function isMatch(string $pattern, string $subject, ?array &$matches = null): bool
    {
        // (What the body assigns is not what the caller's variable gets: the annotation is)
        return (bool)preg_match($pattern, $subject, $matches);
    }

    /**
     * @param mixed $out
     * @param-out int $out
     */
    public function countInto(string $s, &$out): void
    {
        $out = strlen($s);
    }

    /**
     * @param-out list<string> $parts
     */
    public function __construct(string $s, ?array &$parts = null)
    {
        $parts = explode(',', $s);
    }
}

/**
 * @param mixed $result
 * @param-out non-empty-string $result
 */
function fill_string(&$result): void
{
    $result = 'x';
}

function test_static(string $s): string
{
    if (Preg::isMatch('{a(b)}', $s, $match)) {
        echo $match[1];
        '@phan-debug-var $match';
        return $match[1];
    }
    // (Defined by the call, also where the call returned false)
    echo \count($match);
    '@phan-debug-var $match';
    return '';
}

function test_instance(Preg $p): void
{
    $p->countInto('abc', $n);
    '@phan-debug-var $n';
    $p?->countInto('abc', $m);
    '@phan-debug-var $m';
}

function test_function(): void
{
    $value = null;
    fill_string($value);
    '@phan-debug-var $value';
    fill_string($undefined_before);
    '@phan-debug-var $undefined_before';
}

function test_new(): void
{
    $p = new Preg('a,b', $parts);
    '@phan-debug-var $parts';
    echo \count($parts), \get_class($p);
}

function test_named_arguments(string $s): void
{
    Preg::isMatch(subject: $s, matches: $named, pattern: '/x/');
    '@phan-debug-var $named';
}

function test_closure(): void
{
    /**
     * @param mixed $x
     * @param-out float $x
     */
    $closure = function (&$x): void {
        $x = 1.5;
    };
    $closure($c);
    '@phan-debug-var $c';
}

function test_first_class_callable(string $s): void
{
    $f = fill_string(...);
    $f($fcc);
    '@phan-debug-var $fcc';
    $m = Preg::isMatch(...);
    $m('/x/', $s, $fcc_matches);
    '@phan-debug-var $fcc_matches';
}

class Holder
{
    /** @var ?array<int|string,string> */
    public $matches = null;
    /** @var mixed */
    public static $count;
    /** @var array<string,string> */
    public $labels = [];

    public function run(string $s, Preg $p): void
    {
        Preg::isMatch('/a/', $s, $this->matches);
        $matches = $this->matches;
        '@phan-debug-var $matches';
        echo \count($matches ?? []);
        $p->countInto($s, self::$count);
        $values = ['k' => 'v'];
        $p->countInto($s, $values['k']);
        '@phan-debug-var $values';
        // The type of the annotation is not compatible with the type of the property
        $p->countInto($s, $this->labels);
    }
}

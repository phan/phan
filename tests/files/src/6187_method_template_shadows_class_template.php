<?php
/** @template T */
class Box6187 {
    /** @var T */
    public $value;

    /** @param T $value */
    public function __construct($value) { $this->value = $value; }

    /**
     * @template T
     * @param T $value
     * @param mixed $out
     * @param-out T $out
     * @return T
     */
    public static function copy($value, &$out) { $out = $value; return $value; }

    /**
     * @template T
     * @param T $value
     * @param mixed $out
     * @param-out T $out
     * @return T
     */
    public function icopy($value, &$out) { $out = $value; return $value; }

    /**
     * @template U
     * @param U $x
     * @param mixed $out
     * @param-out array<int,T|U> $out
     * @return U
     */
    public function mix($x, &$out) { $out = [$this->value, $x]; return $x; }

    /**
     * @param mixed $out
     * @param-out T $out
     */
    public function get(&$out): void { $out = $this->value; }

    public function inside6187(): void {
        $r = $this->icopy('s', $o);
        '@phan-debug-var $r, $o';
    }
}

/**
 * @param Box6187<int> $bi
 * @param Box6187 $b
 */
function test6187(Box6187 $bi, Box6187 $b): void {
    // A method template type with the name of a class template type is inferred from the arguments
    $r1 = $bi->copy('x', $o1);
    '@phan-debug-var $r1, $o1';
    $r2 = $b->copy(123, $o2);
    '@phan-debug-var $r2, $o2';
    $r3 = Box6187::copy(123, $o3);
    '@phan-debug-var $r3, $o3';
    $r4 = $bi->icopy('x', $o4);
    '@phan-debug-var $r4, $o4';
    $r5 = $b->icopy(123, $o5);
    '@phan-debug-var $r5, $o5';
    // Unchanged: a method template type with another name, and a class template type
    $r6 = $bi->mix('x', $o6);
    '@phan-debug-var $r6, $o6';
    $bi->get($o7);
    '@phan-debug-var $o7';
    $b->get($o8);
    '@phan-debug-var $o8';
}

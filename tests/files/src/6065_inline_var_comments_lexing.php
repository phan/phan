<?php
// Statement-level `/** @var T $x */` doc comments: lexing and tag edge cases

function in_string(): void {
    $s = "
    /** @var string \$x */
    "; $x = 42;
    '@phan-debug-var $x';
    $h = <<<EOT
    /** @var string \$y */
    EOT; $y = 42;
    '@phan-debug-var $y';
    $n = <<<'EOT'
    /** @var string $z */
    EOT; $z = 42;
    '@phan-debug-var $z';
    /*
    /** @var string $w */
    $w = 42;
    '@phan-debug-var $w';
    echo $s, $h, $n;
}

function nameless_destructuring(): void {
    /** @var array{int,string} */
    [$a, $b] = [1, 's'];
    '@phan-debug-var $a, $b';
}

function static_and_global(): void {
    /** @var ArrayObject<int,int> $b */
    static $a = null, $b = null;
    '@phan-debug-var $a, $b';
    /** @var ArrayObject<int,int> $g2 */
    global $g1, $g2;
    '@phan-debug-var $g2';
}

function partial_types(int $flags): void {
    /** @var null | int-mask-of<Foo::*> $flags */
    $other = 5;
    /** @var int| $p1 */
    $p1 = 'x';
    /** @var Foo<Bar $p2 */
    $p2 = 'x';
    /** @var int the count of things */
    $p3 = f6065();
    /** @var (int|string) $p4 */
    $p4 = f6065();
    '@phan-debug-var $other, $p1, $p2, $p3, $p4, $flags';
}

/** @return mixed */
function f6065() { return 1; }

function multiline_shape(): void {
    /**
     * @var array{
     *   id: int,
     *   name: string
     * } $row
     */
    $row = json_decode('{}', true);
    '@phan-debug-var $row';
}

/** @param list<array{0:int,1:string}> $rows */
function several_comments_before_multiline_foreach(array $rows): void {
    /** @var positive-int $k */
    /** @var non-empty-string $v */
    foreach (
        $rows as [$k, $v]
    ) {
        '@phan-debug-var $k, $v';
    }
}

/** @param list<string> $a */
function identical_comments(array $a): void {
    /** @var list<non-empty-string> */
    $x = array_map(function (string $s): string { return $s . 'x'; }, $a);
    /** @var list<non-empty-string> */
    $y = array_map(function (string $s): string { return $s . 'y'; }, $a);
    /** @var int $c */
    $c = array_sum(array_map(function (string $s): int { return isset($c) ? 1 : strlen($s); }, $a));
    /** @var int $c */
    $d = array_map(function (string $s): int { return strlen($s); }, $a);
    '@phan-debug-var $x, $y, $c, $d';
}

// In the global scope of a file (a template that is included from a method), `@var T $this` defines `$this`.
/** @var ArrayObject<int,int> $this */
echo $this->count();

class Base6065 {
    public function instanceMethod(): void {
        // Where `$this` exists, the tag refines it like any other variable
        /** @var Child6065 $this */
        $this->childOnly();
        '@phan-debug-var $this';
    }

    public static function staticMethod(): void {
        // In a static method, the tag doesn't create `$this`
        /** @var Base6065 $this */
        var_dump($this);
    }
}

class Child6065 extends Base6065 {
    public function childOnly(): void {}
}

function no_this_in_function(): void {
    /** @var Base6065 $this */
    var_dump($this);
}

$static_closure = static function (): void {
    /** @var Base6065 $this */
    var_dump($this);
};

function g6065(): mixed { return null; }

function multiline_destructuring(): void {
    /** @var ArrayObject<int,int> $a1 */
    [
        $a1,
        $b1
    ] = g6065();
    /** @var ArrayObject<int,int> $a2 */
    list(
        $a2,
        $b2
    ) = g6065();
    /** @var ArrayObject<int,int> $a3 */
    [
        [$a3, $b3],
        $c3
    ] = g6065();
    /** @var ArrayObject<int,int> $a4 */
    [
        'k' => $a4,
        'l' => $b4,
    ] = g6065();
    '@phan-debug-var $a1, $a2, $a3, $a4';
    echo $b1, $b2, $b3, $c3, $b4;
}

function string_with_comment_opener(): void {
    $marker = '/**';
    /** @var string $x */
    $x = 42;
    '@phan-debug-var $x';
    echo $marker;
}

function existing_variable_in_static_list(): void {
    $b = null;
    /** @var string $b */
    static $a = null, $b = null;
    '@phan-debug-var $b';
    echo $a;
}

function separate_static_statements(): void {
    /** @var string $b */
    static $a = null;
    static $b = 42;
    '@phan-debug-var $b';
    echo $a;
}

function own_doc_comment_of_closure(): void {
    /** @var DateTime $item */
    $item = g6065();
    $f =
        /** @var DateTime $item */
        static function (): string { return $item->format('c'); };
    echo $f(), $item->format('c');
}

function own_doc_comment_after_static(): void {
    /** @var DateTime $item */
    $item = g6065();
    $f =
        /** @var DateTime $item */
        static /* explanation */ function (): string { return $item->format('c'); };
    $g =
        /** @var DateTime $item */
        static
        fn(): string => $item->format('c');
    $h =
        /** @var DateTime $item */
        #[Pure]
        function (): string { return $item->format('c'); };
    echo $f(), $g(), $h(), $item->format('c');
}

/** @param list<mixed> $items */
function multiline_shapes(array $items): void {
    /** @var ArrayObject<int,int> $k1 */
    [
        'key' =>
            $k1,
    ] = g6065();
    /** @var ArrayObject<int,int> $s1 */
    static $s1 =
        null;
    /** @var ArrayObject<int,int> $s3 */
    static $s2 = 1,
        $s3 =
            null;
    /** @var ArrayObject<int,int> $g4 */
    global $g3,
        $g4;
    /** @var string $f1 */
    foreach (
        $items as $f1) { $f1 = 42; echo intdiv($f1, 2); }
    /** @var ArrayObject<int,int> $r1 */
    $r1 = g6065()
        ?->foo()
        ?->bar();
    /** @var ArrayObject<int,int> $m1 */
    $m1 = match (
        true
    ) {
        default => g6065(),
    };
    /** @var ArrayObject<int,int> $h1 */
    $h1 = sprintf(<<<EOT
        %s
        EOT, 'x');
    /** @var ArrayObject<int,int> $w1 */
    while (
        $w1 = g6065()
    ) {
        '@phan-debug-var $w1';
        break;
    }
    /** @var ArrayObject<int,int> $i1 */
    if (
        $i1 = g6065()
    ) {
        '@phan-debug-var $i1';
    }
    /** @var ArrayObject<int,int> $t1 */
    try {
        $t1 = g6065();
    } finally {
    }
    /** @var ArrayObject<int,int> $sw */
    switch (
        $sw = g6065()
    ) {
        default:
            '@phan-debug-var $sw';
    }
    /** @var ArrayObject<int,int> $fo */
    for (
        $fo = g6065(); $fo; $fo = null
    ) {
        '@phan-debug-var $fo';
    }
    $e1 = g6065();
    /** @var ArrayObject<int,int> $e1 */
    echo
        $e1->count();
    '@phan-debug-var $k1, $s1, $s3, $g4, $r1, $m1, $h1, $t1';
    echo $s2, $g3;
}

function return_multiline(): int {
    $ret = g6065();
    /** @var ArrayObject<int,int> $ret */
    return
        $ret->count();
}

function unsupported_targets(): void {
    $items = [1, 2];
    /** @var int $items[0] */
    $items[0] = 1;
    $obj = new stdClass();
    /** @var ArrayObject<int,int> $obj->prop */
    $obj->prop = g6065();
    '@phan-debug-var $items, $obj';
}

function precedence_of_named_and_nameless_tags(): void {
    /**
     * @phan-var string $x
     * @var int
     */
    $x = g6065();
    /**
     * @var string $y
     * @phpstan-var int
     */
    $y = g6065();
    /**
     * @var int
     * @var string $z
     */
    $z = g6065();
    '@phan-debug-var $x, $y, $z';
}

function scalar_statement_uses_up_the_comment(): void {
    /** @var string */
    'marker'; $x = 42;
    '@phan-debug-var $x';
}

function global_alias_in_function(): void {
    /** @var ArrayObject<int,int> $gv6065 */
    global $gv6065;
    '@phan-debug-var $gv6065';
}

function global_reader_in_function(): void {
    // The annotation in global_alias_in_function() doesn't change the type of the global
    global $gv6065;
    '@phan-debug-var $gv6065';
}

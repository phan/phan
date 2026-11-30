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

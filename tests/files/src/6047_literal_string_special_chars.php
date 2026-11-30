<?php

namespace NS6047;

/**
 * @phpstan-type Pkg 'framework'|'fundamentals@framework'|'saas-infrastructure'
 * @phpstan-type Sym '~'|'`cmd`'|'a{b}'|'[x]'|'(y)'|'App\Models\User'
 * @phpstan-type Dq "a@b"|"c(d)"|"e$f"
 * @phpstan-type Shape array{op: '(', close: ')', list: list<'[a]'|'{b}'>}
 * @phpstan-type Truncated 'a'|'b'|
 * @phpstan-type Config array{name: string ,
 *     path: string ,
 *     webpack: string|null,
 * }
 * @phpstan-type OneLine array{a: string , b: int, c: 'x ,y',}
 * @phpstan-type MultiLinePkg array{pkg: 'fundamentals@framework',
 *     other: 'a@b'|'c',
 * }
 * @phpstan-type LiteralFirst 'a@b'|array{
 *     k: int,
 * }
 * @phpstan-type OtherQuote array{
 *     email: "user's@example.com",
 *     n: int,
 * }
 * @phpstan-type Commented array{
 *     type?: string, // @deprecated make this required
 * }
 */
class PkgAttr {
    /** @param Pkg $p */
    public function __construct(public string $p) {}

    /** @param Sym $s */
    public function sym($s): void {
        '@phan-debug-var $s';
    }

    /** @param Dq $d */
    public function dq($d): void {
        '@phan-debug-var $d';
    }

    /** @param Shape $shape */
    public function shape($shape): void {
        '@phan-debug-var $shape';
    }

    /** @param Config $config */
    public function config($config): void {
        '@phan-debug-var $config';
    }

    /** @param OneLine $one_line */
    public function oneLine($one_line): void {
        '@phan-debug-var $one_line';
    }

    /** @param MultiLinePkg $pkg */
    public function multiLinePkg($pkg): void {
        '@phan-debug-var $pkg';
    }

    /** @param LiteralFirst $literal_first */
    public function literalFirst($literal_first): void {
        '@phan-debug-var $literal_first';
    }

    /** @param OtherQuote $other_quote */
    public function otherQuote($other_quote): void {
        '@phan-debug-var $other_quote';
    }

    /**
     * @return 'a@b'|array{
     *     k: int,
     * }
     */
    public function returnsLiteralFirst() {
        return 'a@b';
    }

    /** @param 'x ,y' $comma */
    public function comma($comma): void {
    }

    /** @param \Closure('a(b)'):void $c */
    public function closure($c): void {
        '@phan-debug-var $c';
    }
}

/** @param 'a~b'|'c(d)'|'e[f]'|'ok' $x */
function lit(string $x): void {
    '@phan-debug-var $x';
}

/**
 * @template T of 'a@b'
 * @param T $value
 * @return T
 */
function templateOfLiteral($value) {
    return $value;
}

/**
 * @template T of (int
 * @param T $value
 * @return T
 */
function unreadableTemplateBound($value) {  // the bound is reported, and not silently dropped
    return $value;
}

/** @return array<'x@y', int> */
function keyed(): array {
    return ['x@y' => 1];
}

function test(PkgAttr $attr): void {
    echo (new PkgAttr('fundamentals@framework'))->p;
    echo (new PkgAttr('saas-infrastructure'))->p;
    echo (new PkgAttr('other'))->p;  // must still be reported
    lit('ok');
    lit('c(d)');
    lit('zz');  // must still be reported
    $attr->sym('App\Models\User');
    $attr->sym('(y)');
    $attr->sym('(z)');  // must still be reported
    $attr->comma('x ,y');
    $attr->comma('x,y');  // must still be reported
    $attr->oneLine(['a' => 'a', 'b' => 1, 'c' => 'x ,y']);
    $attr->oneLine(['a' => 'a', 'b' => 1, 'c' => 'x,y']);  // must still be reported
    $attr->multiLinePkg(['pkg' => 'fundamentals@framework', 'other' => 'a@b']);
    $attr->multiLinePkg(['pkg' => 'framework', 'other' => 'a@b']);  // must still be reported
    $attr->literalFirst(['k' => 1]);
    $attr->literalFirst('a@b');
    $attr->literalFirst('a');  // must still be reported
    $attr->otherQuote(['email' => "user's@example.com", 'n' => 1]);
    $attr->otherQuote(['email' => 'user@example.com', 'n' => 1]);  // must still be reported
    echo $attr->returnsLiteralFirst() === 'a@b' ? 'yes' : 'no';
    echo templateOfLiteral('a@b');
    echo templateOfLiteral('ab');  // must still be reported
    echo unreadableTemplateBound(1);
    $k = keyed();
    '@phan-debug-var $k';
}

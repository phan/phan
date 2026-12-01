<?php

namespace NS6091;

enum Cap { case Language; case EditLock; case Other; }
enum Color { case Red; }
interface CapI {}
final class LangCap implements CapI { public function getLanguageField(): string { return 'l'; } }
final class FieldCap implements CapI { public function getFieldName(): string { return 'f'; } }
final class OtherCap implements CapI {}

final class Schema {
    /**
     * @return ($capability is Cap::Language ? LangCap
     *          : ($capability is Cap::EditLock ? FieldCap : OtherCap))
     */
    public function getCapability(Cap $capability): CapI {
        return match ($capability) {
            Cap::Language => new LangCap(),
            Cap::EditLock => new FieldCap(),
            Cap::Other => new OtherCap(),
        };
    }
}

final class Modes {
    const A = 'a';
    const B = 'b';
    const ALSO_A = 'a';
    /** @return ($mode is self::A ? int : string) */
    public static function m(string $mode) { return $mode === self::A ? 1 : 'x'; }
}

/** @return ($c is Cap::Language|Cap::EditLock ? int : string) */
function two(Cap|Color $c) { return $c === Cap::Other || $c === Color::Red ? 'x' : 1; }
/** @return ($c is not Cap::Language ? int : string) */
function neg(Cap $c) { return $c === Cap::Language ? 'x' : 1; }
/** @return ($c is Cap::Language ? int : string) */
function def(Cap $c = Cap::Language) { return $c === Cap::Language ? 1 : 'x'; }

function test(Schema $s, Cap $var, string $str): void {
    $a = $s->getCapability(Cap::Language);
    '@phan-debug-var $a';
    echo $a->getLanguageField();
    $b = $s->getCapability(Cap::EditLock);
    '@phan-debug-var $b';
    echo $b->getFieldName();
    echo $b->getLanguageField();  // still reported
    $c = $s->getCapability(Cap::Other);
    '@phan-debug-var $c';
    $d = $s->getCapability($var);  // not known: every branch
    '@phan-debug-var $d';
    $e = two(Cap::EditLock);
    '@phan-debug-var $e';
    $f = two(Cap::Other);
    '@phan-debug-var $f';
    $g = two(Color::Red);
    '@phan-debug-var $g';
    $h = neg(Cap::Language);
    '@phan-debug-var $h';
    $i = neg(Cap::Other);
    '@phan-debug-var $i';
    $j = def();
    '@phan-debug-var $j';
    $k = def(Cap::Other);
    '@phan-debug-var $k';
    $l = Modes::m(Modes::A);
    '@phan-debug-var $l';
    $m = Modes::m(Modes::B);
    '@phan-debug-var $m';
    $n = Modes::m(Modes::ALSO_A);  // the same value as Modes::A
    '@phan-debug-var $n';
    $o = Modes::m($str);
    '@phan-debug-var $o';
}

enum Mode { case A; case B; const LABEL = 'x'; const ALIAS = self::A; }
final class Sized { const MODE = PHP_INT_SIZE === 8 ? 'a' : 'b'; }
/** @return ($x is Mode::LABEL ? int : string) */
function label(mixed $x) { return $x === Mode::LABEL ? 1 : 'x'; }
/** @return ($x is Mode::A ? int : string) */
function caseA(mixed $x) { return $x === Mode::A ? 1 : 'x'; }
/** @return ($x is Mode::ALIAS ? int : string) */
function alias(mixed $x) { return $x === Mode::ALIAS ? 1 : 'x'; }
/** @return ($x is Sized::MODE ? int : string) */
function sized(string $x) { return $x === Sized::MODE ? 1 : 'x'; }

function testConstantsOfEnums(): void {
    $a = label(Mode::LABEL);  // a constant of an enum is not an enum case
    '@phan-debug-var $a';
    $b = label(Mode::A);
    '@phan-debug-var $b';
    $c = caseA(Mode::ALIAS);  // a constant whose value is an enum case
    '@phan-debug-var $c';
    $d = caseA(Mode::B);
    '@phan-debug-var $d';
    $e = alias(Mode::A);
    '@phan-debug-var $e';
    $f = alias(Mode::B);
    '@phan-debug-var $f';
    $g = sized('a');  // the constant may be 'a' or 'b'
    '@phan-debug-var $g';
    $h = sized('c');
    '@phan-debug-var $h';
    echo $a, $b, $c, $d, $e, $f, $g, $h;
}

final class Nil { const NIL = null; }
/** @return ($x is Nil::NIL ? int : string) */
function nil(mixed $x) { return $x === null ? 1 : 'x'; }

function testNullConstant(): void {
    $a = nil(null);  // `null` is one value
    '@phan-debug-var $a';
    $b = nil(1);
    '@phan-debug-var $b';
    echo $a, $b;
}

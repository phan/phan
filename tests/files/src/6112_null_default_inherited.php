<?php
// An untyped parameter with the default null accepts null in inherited and trait methods too,
// and their bodies are analyzed with the documented type.
class Base6112 {
    /** @param array $data */
    public function m($data = null): bool { return array_key_exists('a', $data) && isset($data['b']); }
}
class ChildA6112 extends Base6112 {}
class ChildB6112 extends Base6112 {}
class GrandChild6112 extends ChildA6112 {}
trait T6112 {
    /** @param array $data */
    public function t($data = null): bool { return array_key_exists('a', $data); }
}
class UsesA6112 { use T6112; }
class UsesB6112 { use T6112; }
interface I6112 { public function i(?string $s = null): void; }
class ImplA6112 implements I6112 {
    /** @param string $s */
    public function i($s = null): void { echo strlen($s); }
}
class ImplB6112 extends ImplA6112 {}
function test6112(?array $a, GrandChild6112 $g, ChildB6112 $b, UsesA6112 $ua, UsesB6112 $ub, ImplB6112 $ib, ?string $s): void {
    $g->m($a);
    $g->m();
    $b->m(null);
    $ua->t($a);
    $ub->t();
    $ib->i($s);
    $ib->i(1);  // still reported
}

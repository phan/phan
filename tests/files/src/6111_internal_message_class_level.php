<?php
// A member that is only internal because the class it is accessed through is (at)internal is named with that class.
namespace Vendor6111;
class Base {
    public int $prop = 1;
    public const C = 1;
    public function foo(): int { return 1; }
    /** @internal */
    public function own(): int { return 1; }
}
namespace App6111;
/** @internal */
class Child extends \Vendor6111\Base {}
namespace Other6111;
function use_it(\App6111\Child $c): int {
    return $c->foo() + $c->prop + \App6111\Child::C + $c->own();
}

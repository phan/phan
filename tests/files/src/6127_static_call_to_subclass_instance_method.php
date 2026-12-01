<?php
// `Sub::method()` from an instance method of an ancestor of Sub passes $this if $this is a Sub (it throws an Error otherwise).
class OrderCore6127 {
    public function getDiscounts() {
        return Order6127::getCartRules();
    }
    public function callSub() {
        return Order6127::onlyInSub();
    }
    public function getCartRules() { return [static::class]; }
    public static function staticCaller() {
        return Order6127::onlyInSub();  // still reported: no $this
    }
}
class Order6127 extends OrderCore6127 {
    public function onlyInSub() { return 1; }
}
class Unrelated6127 {
    public function g() {
        return Order6127::onlyInSub();  // still reported: $this is never an Order6127
    }
}

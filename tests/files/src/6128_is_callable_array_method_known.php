<?php
// is_callable([$obj, 'name']) shows that the method exists like method_exists($obj, 'name'),
// and both are used for array callables.
abstract class Base6128 {
    public function run(array $l): void {
        if (is_callable(array($this, 'setDayValues'))) {
            $this->setDayValues($l);
            call_user_func([$this, 'setDayValues'], $l);
        }
        if (method_exists($this, 'init')) {
            $this->init();
            call_user_func([$this, 'init']);
            array_map([$this, 'init'], $l);
        }
        $this->setDayValues($l);  // still reported: outside of the condition
        call_user_func([$this, 'init']);  // still reported
        if (is_callable([$this, 'other'])) {
            call_user_func([$this, 'init']);  // still reported: a different method
        }
    }
    public static function check(Base6128 $other): void {
        if (is_callable([$other, 'extra'])) {
            $other->extra();
        }
        $other->extra();  // still reported
    }
}

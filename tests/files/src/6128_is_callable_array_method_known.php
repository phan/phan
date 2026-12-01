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

// With a true $syntax_only, is_callable() does not check that the method exists.
class SyntaxOnly6128 {
    public function t(bool $flag): void {
        if (is_callable([$this, 'missing'], true)) {
            $this->missing();  // should warn
        }
        if (is_callable([$this, 'missing2'], syntax_only: true)) {
            $this->missing2();  // should warn
        }
        if (is_callable([$this, 'missing3'], $flag)) {
            $this->missing3();  // should warn
        }
        if (is_callable([$this, 'checked'], false)) {
            $this->checked();
        }
        if (is_callable([$this, 'checked2'], syntax_only: false)) {
            $this->checked2();
        }
    }
}

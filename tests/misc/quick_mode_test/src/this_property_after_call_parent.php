<?php
namespace QuickThisProperty;

// Methods declared in another file than the class of `$this` (see this_property_after_call_child.php)

abstract class Base {
    protected ?array $codes = null;
    protected ?X $x = null;

    final protected function touchNothing(): void {
        echo \get_class($this);
    }

    final protected function resetX(): void {
        $this->x = null;
    }
}

trait ResetsX {
    private function resetXFromTrait(): void {
        $this->x = null;
    }

    private function touchNothingFromTrait(): void {
        echo \get_class($this);
    }
}

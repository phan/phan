<?php
namespace QuickThisProperty;

// The methods of the parent class and of the trait are declared in this_property_after_call_parent.php
final class Child extends Base {
    use ResetsX;

    /** @return string[] Not reported: touchNothing() does not assign $codes */
    public function parentMethodKept(): array {
        $this->codes = [];
        $this->touchNothing();
        return $this->codes;
    }

    public function parentMethodAssigns(): void {
        $this->x = new X();
        $this->resetX();
        takesX($this->x);  // reported: resetX() assigns null
    }

    public function nullKeptAfterParentMethod(): X {
        $this->x = null;
        $this->touchNothing();
        return $this->x;  // reported: still null
    }

    /** @return string[] Not reported: touchNothingFromTrait() does not assign $codes */
    public function traitMethodKept(): array {
        $this->codes = [];
        $this->touchNothingFromTrait();
        return $this->codes;
    }

    public function traitMethodAssigns(): void {
        $this->x = new X();
        $this->resetXFromTrait();
        takesX($this->x);  // reported: resetXFromTrait() assigns null
    }
}

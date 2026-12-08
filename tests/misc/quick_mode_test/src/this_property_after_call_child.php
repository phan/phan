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

// Methods from (at)method and (at)mixin of classes declared in this_property_after_call_parent.php

/** @return string[] */
function magicMethodForgets(Magic $m): array {
    $m->codes = [];
    $m->magicA();
    return $m->codes;  // reported: a method from (at)method has no body to look at
}

/** @return string[] */
function realMethodAfterMagicMethodsKept(Magic $m): array {
    $m->magicA();
    $m->magicB();
    $m->codes = [];
    $m->touch();
    return $m->codes;  // not reported: touch() does not assign $codes
}

/**
 * @mixin MixedIn
 */
final class WithMixin {
    private ?array $codes = null;

    /** @return string[] Not reported: the body of the method of the mixin is looked at */
    public function mixinMethodKept(): array {
        $this->codes = [];
        $this->touchFromMixin();
        return $this->codes;
    }
}

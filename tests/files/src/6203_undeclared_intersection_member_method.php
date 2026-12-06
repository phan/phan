<?php
namespace NS6203;

class Checker {
    public function isEligible(): bool { return false; }
    public static function staticCheck(): void {}
}
interface Other {
    public function other(): void;
}
function make(): Checker { return new Checker(); }

function plain(): void {
    /** @var Missing $x */
    $x = make();
    $x->isEligible();
    $x->nope();
}

function intersection(): void {
    /** @var Checker&Missing $y */
    $y = make();
    $y->isEligible();
    $y->nope();
    $y?->nope();
    $y::staticCheck();
    $y::nope();
}

function reversed(): void {
    /** @var Missing&Checker $y */
    $y = make();
    $y->isEligible();
    $y->nope();
}

function union(): void {
    /** @var Checker|Missing $z */
    $z = make();
    $z->isEligible();
    $z->nope();
}

function declaredOnly(): void {
    /** @var Checker&Other $w */
    $w = make();
    $w->isEligible();
    $w->other();
    $w->nope();
}

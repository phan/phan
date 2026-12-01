<?php
class S6090 {
    /** @var string */
    public $p = '';
    public string $q = '';
}
function change6090(array &$v): void { $v = []; }
/**
 * Suppressing the report of the call does not hide the report of the assignment in the body
 * @suppress PhanTypeMismatchArgumentPropertyReference, PhanTypeMismatchArgumentPropertyReferenceReal
 */
function suppressed6090(S6090 $s): void { change6090($s->p); change6090($s->q); }
// Not suppressed: only the call is reported
function reported6090(S6090 $s): void { change6090($s->p); change6090($s->q); }

function declare_block6090(): void {
    foreach ([0, 1] as $i) {
        declare(ticks=1) {
            if ($i === 0) { $v = 1; continue; }
            echo $v; // not reported: the first iteration does not reach this
        }
    }
    foreach ([0, 1] as $i) {
        declare(ticks=1) {
            if ($i === 0) { $w = 1; continue; }
        }
        echo $w; // not reported
    }
    foreach ([0, 1] as $i) {
        declare(ticks=1);
        echo $x; // reported: declare without a block
        $x = 1;
    }
}

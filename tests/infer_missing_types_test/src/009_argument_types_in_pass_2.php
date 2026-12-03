<?php

// In --analyze-twice, the body of a function is analyzed again in pass 2 with the types of the arguments of a call,
// even if pass 1 analyzed it with the same types (the issues of pass 1 are discarded, and the types it uses may have changed).

function call_foo9($x) {
    // Only reported with the type of the argument (int)
    return $x->foo9();
}
call_foo9(42);

class Box9 {
    public $item;
}

function use_box9($box): void {
    // $box->item is ArrayObject, which is only known after fill_box9() was analyzed (after the call in caller9())
    $box->item->missingMethod9();
}

function caller9(): void {
    use_box9(new Box9());
}

function fill_box9(Box9 $b): void {
    $b->item = new ArrayObject();
}

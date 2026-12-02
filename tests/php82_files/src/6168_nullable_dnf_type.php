<?php
// A nullable DNF type (A&B)|null accepts null and objects that are both A and B.
interface Ownable6168 {}
class Model6168 {}
class Book6168 extends Model6168 implements Ownable6168 {}
class OnlyModel6168 extends Model6168 {}

function user_can_6168(string $p, (Model6168&Ownable6168)|null $ownable = null): void { echo $p, get_class($ownable ?? new Book6168()); }
function strict_6168(Model6168&Ownable6168 $o): void { echo get_class($o); }

function arguments_6168(?Book6168 $parent, Book6168 $book, OnlyModel6168 $only_model): void {
    user_can_6168('x', $parent);
    user_can_6168('x', $book);
    user_can_6168('x', null);
    user_can_6168('x', $only_model);  // still reported: not Ownable6168
    strict_6168($parent);  // still reported: nullable
    strict_6168($book);
}

function returns_6168(?Book6168 $parent, bool $flag): (Model6168&Ownable6168)|null {
    if ($flag) {
        return null;
    }
    return $parent;
}

function returns_bad_6168(OnlyModel6168 $only_model): (Model6168&Ownable6168)|null {
    return $only_model;  // still reported
}

class Holder6168 {
    public (Model6168&Ownable6168)|null $owner = null;
    public function set(?Book6168 $book, OnlyModel6168 $only_model): void {
        $this->owner = null;
        $this->owner = $book;
        $this->owner = $only_model;  // still reported
    }
}

function narrowing_6168((Model6168&Ownable6168)|null $x): void {
    '@phan-debug-var $x';
    if ($x !== null) {
        '@phan-debug-var $x';
        strict_6168($x);
    }
    if ($x) {
        strict_6168($x);
    }
    user_can_6168('x', $x);
    strict_6168($x);  // still reported: nullable
    echo get_class($x?->asOwnable());  // still reported: undeclared method
}

/** @param ?(Model6168&Ownable6168) $x */
function phpdoc_6168($x): void {
    '@phan-debug-var $x';
    user_can_6168('x', $x);
}

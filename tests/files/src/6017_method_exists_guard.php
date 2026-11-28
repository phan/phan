<?php
class Base6017 extends Exception {}
final class Final6017 {}
function guarded6017(Base6017 $e, Base6017 $f, bool $c, Final6017 $final): void {
    $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;
    var_dump($response);
    if (method_exists($e, 'other')) {
        $e->other();
        // Only that method, and only of that variable
        $e->another();
        $f->other();
    }
    if (method_exists($e, 'a') && $e->a()) {
        echo 1;
    }
    if (!method_exists($e, 'b') || !$e->b()) {
        echo 2;
    }
    // The name of a method is not case sensitive
    if (method_exists($e, 'Mixed')) {
        $e->mixed();
        $e::mixed();
    }
    if (method_exists($final, 'added')) {
        $final->added();
    }
    // Not known in all of the code that follows
    if ($c && method_exists($e, 'g')) {
        echo 3;
    }
    $e->g();
    if (method_exists($e, 'h') || $c) {
        $e->h();
    }
    while (method_exists($e, 'k')) {
        $e->k();
        break;
    }
    $e->k();
    // Not after the variable is assigned another value
    if (method_exists($e, 'c')) {
        $e = $f;
        $e->c();
    }
    if (!method_exists($e, 'third')) {
        return;
    }
    $e->third();
}
class This6017 {
    public function test(): void {
        if (method_exists($this, 'optional')) {
            $this->optional();
        }
        $this->optional();
    }
}

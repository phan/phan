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
class Offsets6017 extends ArrayObject {}
function replace6017(?Offsets6017 &$x): void {
    $x = null;
}
function replaced6017(Offsets6017 $e, Offsets6017 $f, bool $c): void {
    // Not after the variable may have been assigned another value
    if (method_exists($e, 'a')) {
        if ($c) {
            $e = $f;
        }
        $e->a();
    }
    if (method_exists($e, 'b')) {
        [$e] = [$f];
        $e->b();
    }
    if (method_exists($e, 'c')) {
        ['k' => $e] = ['k' => $f];
        $e->c();
    }
    if (method_exists($e, 'd')) {
        replace6017($e);
        $e->d();
    }
    if (method_exists($e, 'e')) {
        try {
            $e->e();
        } catch (Exception $e) {
            $e->e();
        }
    }
    // The same object
    if (method_exists($f, 'g')) {
        $f['key'] = 1;
        $f->g();
        if ($c) {
            echo 1;
        } else {
            echo 2;
        }
        $f->g();
    }
}

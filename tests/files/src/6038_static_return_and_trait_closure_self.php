<?php

interface I6038 {
    public function f(): I6038;
    public function g(): self;
    public function h(): ?I6038;
}

class C6038 implements I6038 {
    public function f(): static { return $this; }
    public function g(): static { return $this; }
    public function h(): ?static { return $this; }
}

class P6038 {
    public function h(): P6038 { return $this; }
    public function i(): self { return $this; }
    public function j(): static { return $this; }
}

class D6038 extends P6038 {
    public function h(): static { return $this; }
    public function i(): static { return $this; }
    public function j(): D6038 { return $this; }  // should warn: static cannot be overridden by a class name
}

interface J6038 {
    public function k(): stdClass;
}

class E6038 implements J6038 {
    public function k(): static { return $this; }  // should warn: static is not a subtype of stdClass
}

trait HasMeta6038 {
    protected function bootHasMeta(): void {
        $fn = function (self $model): void { var_dump($model); };
        $fn2 = fn (self $m): self => $m;
        $fn3 = function (?self $m): static { return $m ?? $this; };
        $fn4 = fn (self $m): self => 1;  // should warn
        var_dump($fn, $fn2, $fn3, $fn4);
    }
}

class UsesHasMeta6038 {
    use HasMeta6038;
    public function f(): void {
        $fn = function (self $model): self { return $model; };
        var_dump($fn);
    }
}

$g6038 = function (self $x): void { var_dump($x); };  // should warn: no class scope

// A closure created in a trait and called outside of any class: `self` is not looked up in the caller's scope
function callClosure6038($c) {
    $r = $c();
    return $r->n();
}
trait MakesClosure6038 {
    public function go() { return callClosure6038(fn(): self => $this); }
    public function n(): int { return 1; }
}
class UsesMakesClosure6038 { use MakesClosure6038; }

// Members that only the class using the trait declares
function callClosureMember6038($c) {
    $r = $c();
    echo $r->propC;
    return $r->onlyC();
}
abstract class Base6038 {
    public $propB = 1;
    public function onlyB(): int { return 1; }
}
/** @phpstan-require-extends Base6038 */
trait Factory6038 {
    public function inTrait(): int {
        $s = fn(): static => $this;
        $x = $s();
        '@phan-debug-var $x';
        echo $x->propB;
        callClosureMember6038($s);
        callClosureMember6038(fn(): self => $this);
        return $x->onlyB();
    }
}
class UsesFactory6038 extends Base6038 {
    use Factory6038;
    public $propC = 1;
    public function onlyC(): int { return 1; }
}

// Calls in a class that is not the trait: the class of the caller is not the class using the trait
class Unrelated6038 {
    public static function take($c) {
        $r = $c();
        '@phan-debug-var $r';
        return $r->n6038();
    }
}
trait PassesClosure6038 {
    public function pass(): void {
        Unrelated6038::take(fn(): self => $this);
        $s = fn(): ?static => $this;
        $t = fn(): ?self => $this;
        callClosureMember6038($s);
        callClosureMember6038($t);
        $u = $s();
        '@phan-debug-var $u';
        var_dump($u);
    }
    public function n6038(): int { return 1; }
}
class UsesPassesClosure6038 {
    use PassesClosure6038;
    public $propC = 1;
    public function onlyC(): int { return 1; }
}

// A callable that is either a trait closure returning self or a closure returning int: the result is unknown, not int
class UnrelatedEither6038 {
    public static function take($c) {
        $r = $c();
        '@phan-debug-var $r';
        return $r->n6038();
    }
}
trait PassesEitherClosure6038 {
    public function pass(bool $cond): void {
        UnrelatedEither6038::take($cond ? fn(): self => $this : fn(): int => 1);
    }
    public function n6038(): int { return 1; }
}
class UsesPassesEitherClosure6038 {
    use PassesEitherClosure6038;
}

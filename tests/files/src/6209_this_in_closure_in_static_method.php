<?php
class B6209 {
    public $name = "x";
    public function call(Closure $c) { return $c->call($this); }
    public function method() { return 1; }
}

function takesObject6209(object $o) { return $o; }

class A6209 {
    // A non-static closure or arrow function in a static method can be bound later: no warning
    public static function closureInStatic(B6209 $b) {
        return $b->call(function () {
            var_dump($this);
            takesObject6209($this);
            echo $this->method();
            return $this->name;
        });
    }
    public static function arrowInStatic(B6209 $b) {
        return $b->call(fn() => [$this->name, $this, $this->method(), takesObject6209($this)]);
    }
    public static function nestedInStatic() {
        return function () {
            return fn() => $this->name;
        };
    }

    // A static-syntax call to an instance method in such a closure: still a warning
    public static function staticCallInClosure() {
        return function () {
            self::ownMethod();
        };
    }
    public function ownMethod() {
    }

    // A static closure or arrow function never has $this: still a warning
    public static function staticClosureInStatic() {
        return static function () { return $this->name; };
    }
    public static function staticArrowInStatic() {
        return static fn() => $this->name;
    }

    // $this in the static method itself: still a warning
    public static function directInStatic() {
        return $this->name;
    }
}

// Outside of a class: unchanged (still a warning)
function closureInFunction6209() {
    return function () { return $this->name; };
}
function arrowInFunction6209() {
    return fn() => $this->name;
}
$c1 = function () { return $this->name; };
$c2 = fn() => $this->name;

var_dump(A6209::closureInStatic(new B6209()));
var_dump(A6209::arrowInStatic(new B6209()));

class ObjectType6209 {
    public static function make(): \Closure {
        // $this is an object of an unknown class there: a scalar return type or parameter is still a mismatch
        return fn(): int => $this;
    }
    public static function make2(): \Closure {
        return function (): int {
            return strlen($this);
        };
    }
}

class Writes6209 {
    public static function make(): \Closure {
        // Writes and isset()/empty()/?? of a property of $this are not reported either
        return function (): bool {
            $this->name = 'y';
            $this->list[] = 1;
            $this->name .= 'z';
            unset($this->name);
            return isset($this->name) || empty($this->list) || ($this->name ?? null);
        };
    }
    public static function direct(): bool {
        return isset($this->name);  // still reported: not in a closure
    }
}

class Conditions6209 {
    public static function make(): \Closure {
        // $this in a condition is not reported either (and is not narrowed)
        return function (): int {
            if ($this instanceof Writes6209) {
                return 1;
            }
            return $this instanceof Conditions6209 && $this->name === 'x' ? 2 : 3;
        };
    }
    public static function direct(): bool {
        return $this instanceof Conditions6209;  // still reported: not in a closure
    }
}

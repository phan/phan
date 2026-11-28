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
class Driver6017 {}
class Other6017 {}
class Receivers6017 {
    private Driver6017 $driver;
    public function __construct() {
        $this->driver = new Driver6017();
    }
    private function swap(): void {
        $this->driver = new Driver6017();
    }
    private function log(): void {
        echo 'log';
    }
    public function properties(Driver6017 $new, Receivers6017 $other): void {
        // A property of $this
        if (method_exists($this->driver, 'capabilities')) {
            $this->log();
            $this->driver->capabilities();
            // Only that method, and only of that property of $this
            $this->driver->another();
            $other->driver->capabilities();
        }
        // Not after the property is assigned, here or by a method that is called
        if (method_exists($this->driver, 'b')) {
            $this->driver = $new;
            $this->driver->b();
        }
        if (method_exists($this->driver, 'c')) {
            $this->swap();
            $this->driver->c();
        }
    }
    public function classes(): void {
        // The class: also for the object and for static
        if (method_exists(self::class, 'm1')) {
            self::m1();
            static::m1();
            $this->m1();
            Other6017::m1();
        }
        // A subclass can have the method: not for self
        if (method_exists(static::class, 'm2')) {
            static::m2();
            $this->m2();
            self::m2();
        }
        if (method_exists($this, 'm3')) {
            static::m3();
            self::m3();
        }
        if (method_exists(Other6017::class, 'm4')) {
            Other6017::m4();
            \Other6017::m4();
            self::m4();
        }
        $result = method_exists(self::class, 'm5') && (new ReflectionMethod(self::class, 'm5'))->isStatic() ? self::m5(1) : null;
        var_dump($result);
        self::m1();
    }
    public static function early(): void {
        if (!method_exists(static::class, 'm6')) {
            return;
        }
        static::m6();
    }
}
/** @param class-string<Other6017> $class */
function offsets6017(string $class): void {
    // The name of another class after a write to an offset of the string
    if (method_exists($class, 'optional')) {
        $class[0] = 'B';
        $class::optional();
    }
}
function assigned6017(Other6017 $o, bool $c): void {
    // Not after a statement with the check in it; the variable with its result is a guard
    $has = method_exists($o, 'm1') && $c;
    $o->m1();
    echo $has ? $o->m1() : '';
}
function replaceDriver6017(?Offsets6017 &$driver): void {
    $driver = null;
}
class Properties6017 {
    private ?Offsets6017 $driver = null;
    /** @var class-string<Other6017> */
    private string $name = Other6017::class;
    private function swap(): void {
        $this->driver = new Offsets6017();
    }
    public function narrowed(): void {
        // A property that is also narrowed, and a method that assigns it
        if ($this->driver !== null && method_exists($this->driver, 'a')) {
            $this->swap();
            $this->driver->a();
        }
    }
    public function replaced(Offsets6017 $new): void {
        if (method_exists($this->driver, 'b')) {
            [$this->driver] = [$new];
            $this->driver->b();
        }
        if (method_exists($this->driver, 'c')) {
            replaceDriver6017($this->driver);
            $this->driver->c();
        }
        if (method_exists($this->name, 'd')) {
            $this->name[0] = 'B';
            $this->name::d();
        }
        // The same object
        if (method_exists($this->driver, 'e')) {
            $this->driver['key'] = 1;
            $this->driver->e();
        }
    }
}
class Conditions6017 {
    /** @var class-string<Other6017> */
    private string $name = Other6017::class;
    /** @param class-string<Other6017> $class */
    public function read(string $class): void {
        // A condition about an offset is not a write to it
        if (method_exists($class, 'a')) {
            if ($class[0]) {
                $class::a();
            }
        }
        if (method_exists($this->name, 'b')) {
            if (isset($this->name[0])) {
                $this->name::b();
            }
        }
    }
}
function saved6017(Other6017 $e, Other6017 $f, Other6017 $g): void {
    // The result in a variable is not a guard after the object is replaced
    $has = method_exists($e, 'a');
    $e = $f;
    if ($has) {
        $e->a();
    }
    $has = method_exists($g, 'b');
    [$g] = [$f];
    if ($has) {
        $g->b();
    }
}

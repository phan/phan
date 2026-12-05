<?php
namespace NS6201;

// A value is only used when each method that a call in it may be of has a declared return type,
// and not when it has a nullsafe call (the result would depend on which method bodies were analyzed before).
interface MockObject { public function expects(int $m): int; }
class Foo {}
class A {
    /**
     * @template T of object
     * @param class-string<T> $c
     * @return MockObject&T
     */
    public function make(string $c) { throw new \Exception(); }
}
class B {
    /** @param string $c */
    public function make($c) { return (new A())->make($c); }
}
class P { public function className() { return Foo::class; } }
abstract class TestCase {
    /**
     * @template T of object
     * @param class-string<T> $c
     * @return MockObject&T
     */
    protected function createMock(string $c) { throw new \Exception(); }
}
class T extends TestCase {
    /** @var Foo */ private $u;
    /** @var Foo */ private $n;
    /** @var Foo */ private $ok;
    public function testBefore(): void {
        $this->u->expects(1);
        $this->n->expects(1);
        $this->ok->expects(1);
    }
    /** @return A|B */ private function factory() { return new A(); }
    private function provider(): P { return new P(); }
    private function a(): A { return new A(); }
    protected function setUp(): void {
        $this->u = $this->factory()->make(Foo::class);
        $this->n = $this->createMock($this->provider()?->className());
        $this->ok = $this->a()->make(Foo::class);
    }
}

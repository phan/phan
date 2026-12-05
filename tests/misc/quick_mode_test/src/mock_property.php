<?php

namespace QuickMock;

interface InvocationMocker {
    public function method(string $name): InvocationMocker;
}

interface MockObject {
    public function expects(int $count): InvocationMocker;
}

abstract class TestCase {
    /**
     * @template T of object
     * @param class-string<T> $type
     * @return MockObject&T
     */
    protected function createMock(string $type): MockObject {
        throw new \Exception("not implemented for $type");
    }

    protected function setUp(): void {}
}

class Foo {
    public function bar(): int { return 1; }
}

class Bar {
    public function baz(): int { return 2; }
}

class Baz {
    public function expects(int $count): int { return $count; }
}

/** @template T */
class Box {
    public function get(): int { return 1; }
}

class FooTest extends TestCase {
    /** @var Foo */
    private $foo;
    /** @var Bar */
    private $bar;
    /** @var Foo */
    private $local;
    /** @var Foo|Baz */
    private $union;
    /** @var Box<int> */
    private $box;
    /** @var Foo */
    private $untyped;
    /** @var Foo */
    private $typed;

    // Declared before setUp(): the result must not depend on the order of the methods
    public function testBefore(): void {
        $this->foo->expects(1)->method('bar');
        $this->foo->expects(1)->notAMethod();  // InvocationMocker::notAMethod: the return type of expects() is used
        $this->foo->missing();  // neither Foo nor MockObject has it
        $this->bar->expects(1);  // only `new Bar()` is assigned to $this->bar
        $this->local->expects(1);  // the value assigned through a local variable is not inferred
        $this->union->expects(1)->method('bar');  // Baz::expects() resolves the call: its type is only int
        $this->box->expects(1)->method('get');  // MockObject&Box<int>
        $this->untyped->expects(1);  // the return type of buildMock() is inferred from its body: not used
        $this->typed->expects(1)->method('bar');
    }

    protected function setUp(): void {
        $this->foo = $this->createMock(Foo::class);
        $this->bar = new Bar();
        $mock = $this->createMock(Foo::class);
        $this->local = $mock;
        $this->union = $this->createMock(Foo::class);
        $this->box = $this->makeBox();
        $this->untyped = $this->buildMock();
        $this->typed = $this->buildTypedMock();
    }

    /** @return MockObject&Box<int> */
    private function makeBox(): MockObject {
        throw new \Exception("not implemented");
    }

    private function buildMock() {
        return $this->createMock(Foo::class);
    }

    /** @return MockObject&Foo */
    private function buildTypedMock(): MockObject {
        return $this->createMock(Foo::class);
    }

    public function testAfter(): void {
        $this->foo->expects(1)->method('bar');
        echo $this->foo->bar();
        $this->untyped->expects(1);  // also after the body of buildMock() was analyzed
    }

    public function testNarrowed(): void {
        if ($this->foo instanceof Foo) {
            $this->foo->expects(1)->method('bar');  // narrowed, still the declared type
        }
    }

    public function testLocalNew(): void {
        $this->foo = new Foo();
        $this->foo->expects(1);  // the type assigned in this method is used
    }
}

abstract class BaseTest extends TestCase {
    /** @var Foo */
    private $foo;

    protected function setUp(): void {
        $this->foo = $this->createMock(Foo::class);
    }
}

class ChildTest extends BaseTest {
    /** @var Foo */
    private $foo;

    public function testChild(): void {
        $this->foo->expects(1);  // only the methods declared in the class are scanned (this is another property)
    }
}

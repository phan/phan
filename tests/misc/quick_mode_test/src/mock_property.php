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

class FooTest extends TestCase {
    /** @var Foo */
    private $foo;
    /** @var Bar */
    private $bar;
    /** @var Foo */
    private $local;

    // Declared before setUp(): the result must not depend on the order of the methods
    public function testBefore(): void {
        $this->foo->expects(1)->method('bar');
        $this->foo->expects(1)->notAMethod();  // InvocationMocker::notAMethod: the return type of expects() is used
        $this->foo->missing();  // neither Foo nor MockObject has it
        $this->bar->expects(1);  // only `new Bar()` is assigned to $this->bar
        $this->local->expects(1);  // the value assigned through a local variable is not inferred
    }

    protected function setUp(): void {
        $this->foo = $this->createMock(Foo::class);
        $this->bar = new Bar();
        $mock = $this->createMock(Foo::class);
        $this->local = $mock;
    }

    public function testAfter(): void {
        $this->foo->expects(1)->method('bar');
        echo $this->foo->bar();
    }
}

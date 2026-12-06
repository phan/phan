<?php
namespace NS6202;

// A mock assigned to $this->prop is found for a call on $this->prop also when the assignment is in a method of a parent class,
// when the arguments of the call read properties with declared types, and when it is assigned through a local variable.
interface MockObject { public function expects(int $m): MockObject; public function method(string $n): MockObject; }
/** @template T */
final class MockBuilder {
    /** @return T&MockObject */
    public function getMock(): MockObject { throw new \Exception(); }
    /** @return $this */
    public function setConstructorArgs(array $a): static { return $this; }
}
abstract class TestCase {
    /**
     * @template T of object
     * @param class-string<T> $c
     * @return MockObject&T
     */
    protected function createMock(string $c): MockObject { throw new \Exception(); }
    /**
     * @template T of object
     * @param class-string<T> $c
     * @return MockBuilder<T>
     */
    protected function getMockBuilder(string $c): MockBuilder { throw new \Exception(); }
}
class Foo { public function bar(): int { return 1; } }
class Task {}

abstract class BaseTest extends TestCase {
    protected Foo $inherited;
    protected Foo $grand;
    protected Foo $sibling;
    private Foo $private;
    protected function setUp(): void {
        $this->inherited = $this->createMock(Foo::class);
        $this->private = $this->createMock(Foo::class);
    }
}
abstract class MiddleTest extends BaseTest {
    protected function setUp(): void {
        parent::setUp();
        $this->grand = $this->createMock(Foo::class);
    }
}
class OtherTest extends BaseTest {
    protected function setUp(): void {
        $this->sibling = $this->createMock(Foo::class);
    }
}
class ChildTest extends MiddleTest {
    private Foo $private;
    public function testInherited(): void {
        $this->inherited->expects(1)->method('bar');
        $this->grand->expects(1);
        $this->inherited->missing();  // neither Foo nor MockObject has it
        $this->sibling->expects(1);  // assigned in OtherTest, not in an ancestor
        $this->private->expects(1);  // the private property of BaseTest is another property
    }
}

class ArgsTest extends TestCase {
    private Task $task;
    /** @var Task */
    private $doc_task;
    private $untyped_task;
    /** @var class-string<Foo> */
    private string $class_name = Foo::class;
    private TestCase $factory;
    private Foo $args;
    private Foo $doc_args;
    private Foo $untyped_args;
    private Foo $class_arg;
    private Foo $receiver;
    protected function setUp(): void {
        $this->task = new Task();
        $this->args = $this->getMockBuilder(Foo::class)->setConstructorArgs([$this->task])->getMock();
        $this->doc_args = $this->getMockBuilder(Foo::class)->setConstructorArgs([$this->doc_task])->getMock();
        $this->untyped_args = $this->getMockBuilder(Foo::class)->setConstructorArgs([$this->untyped_task])->getMock();
        $this->class_arg = $this->createMock($this->class_name);
        $this->receiver = $this->factory->createMock(Foo::class);
    }
    public function testArgs(): void {
        $this->args->expects(1);
        $this->doc_args->expects(1);
        $this->untyped_args->expects(1);  // the type of an untyped property depends on what was analyzed
        $this->class_arg->expects(1);
        $this->args->missing();
        $this->receiver->expects(1);  // a property read other than in an argument
    }
}

class LocalTest extends TestCase {
    private Foo $local;
    private Foo $nested;
    private Foo $twice;
    private Foo $before;
    private Foo $branch;
    private Foo $by_ref;
    private Foo $closure;
    private Foo $passed;
    protected function setUp(): void {
        $mock = $this->createMock(Foo::class);
        $mock->method('bar');
        $this->local = $mock;
        if (\rand()) {
            $nested = $this->getMockBuilder(Foo::class)->getMock();
            $this->nested = $nested;
        }
        $twice = $this->createMock(Foo::class);
        $twice = new Foo();
        $this->twice = $twice;
        $this->before = $before;
        $before = $this->createMock(Foo::class);
        if (\rand()) {
            $branch = $this->createMock(Foo::class);
        } else {
            $this->branch = $branch;
        }
        $by_ref = $this->createMock(Foo::class);
        $f = function () use (&$by_ref): void { $by_ref = new Foo(); };
        $f();
        $this->by_ref = $by_ref;
        $closure = $this->createMock(Foo::class);
        $g = function () use ($closure): void { $this->closure = $closure; };
        $g();
        $passed = $this->createMock(Foo::class);
        self::replace($passed);
        $this->passed = $passed;
    }
    private static function replace(mixed &$value): void { $value = new Foo(); }
    public function testLocal(): void {
        $this->local->expects(1)->method('bar');
        $this->nested->expects(1);
        $this->local->missing();
        $this->twice->expects(1);
        $this->before->expects(1);
        $this->branch->expects(1);
        $this->by_ref->expects(1);
        $this->closure->expects(1);  // the closure is not the method assigning the variable
        $this->passed->expects(1);  // passed by reference
    }
}
class ScopeTest extends TestCase {
    /** @var Foo */
    private $param;
    /** @var Foo */
    private $helper;
    public function initialize(Foo &$mock, Foo &$other): void {
        $mock = $this->createMock(Foo::class);
        $other = new Foo();  // may be the same variable as $mock
        $this->param = $mock;
    }
    public function setUp(): void {
        if (!\function_exists('NS6202\helper6202')) {
            function helper6202(): void { $mock = 1; echo $mock; }
        }
        $mock = $this->createMock(Foo::class);
        $this->helper = $mock;
    }
    public function testScope(): void {
        $this->param->expects(1);  // a parameter is not a local variable
        $this->helper->expects(1);  // the variable of the function declared in setUp() is another variable
    }
}

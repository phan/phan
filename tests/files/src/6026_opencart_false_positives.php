<?php

// 1. A `: void` method whose (at)return disagrees: the doc-block mismatch is reported, but there is no missing return value.
class Action6026 {}
class Controller6026 {
    /** @return ?Action6026 */
    public function index(): void {}

    /** @return ?Action6026 */
    public function stop(): never {
        throw new RuntimeException('stop');
    }

    /** @return int */
    public function create(): static {}  // still reported, with the real return type

    public function count(): int {}  // still reported
}

// 2. Iterating by reference with an empty body is not a no-op: the elements become references.
function spread_args6026(array $args): array {
    foreach ($args as $key => &$value);
    return array_values($args);
}
function empty_foreach6026(array $args): void {
    foreach ($args as $key => $value);  // still reported
}

// 3. A nested dim assignment on a variable of unknown type does not change the type of the other keys.
function get_products6026() {
    return $GLOBALS['products6026'];
}
function format_products6026(): void {
    foreach (get_products6026() as $product) {
        if ($product['option']) {
            foreach ($product['option'] as $key => $option) {
                $value = $option['type'] != 'file' ? $option['value'] : '';
                $product['option'][$key]['value'] = (strlen($value) > 20 ? substr($value, 0, 20) . '..' : $value);
            }
        }
        if ($product['subscription']) {
            if ($product['subscription']['duration']) {
                echo sprintf('%s', $product['subscription']['duration']);
            }
        }
        $product['name'] = 'name';
        echo intdiv($product['name'], 2);  // still reported: the key that was assigned keeps its type
    }
}
/** @param ?array{a:int} $x */
function nullable_shape6026($x, $y): void {
    if (rand(0, 1)) {
        $x = $y;
    }
    echo $x['b'];  // still reported: the array may be null
}

// 4. The same class-like declared in different branches of one if/elseif/else statement is only declared once.
interface Dependency6026 {}
if (\interface_exists(Dependency6026::class)) {
    trait Helper6026 { public function a(): int { return 1; } }
    class Base6026 {}
    interface Contract6026 {}
} elseif (\class_exists('Other6026')) {
    trait Helper6026 { public function a(): float { return 1.0; } }
    class Base6026 {}
    interface Contract6026 {}
} else {
    trait Helper6026 { public function a(): string { return ''; } }
    class Base6026 {}
    interface Contract6026 {}
}
class User6026 extends Base6026 implements Contract6026 { use Helper6026; }
function use_base6026(Base6026 $b): Base6026 { return $b; }

// still reported: the same branch, sequential declarations, and separate if statements
if (\interface_exists(Dependency6026::class)) {
    class SameBranch6026 {}
    class SameBranch6026 {}
}
class Sequential6026 {}
class Sequential6026 {}
if (\interface_exists(Dependency6026::class)) {
    class SeparateIf6026 {}
}
if (\class_exists('Other6026')) {
    class SeparateIf6026 {}
}

// 5. Callers of a generator don't see the (at)return types that cannot be a Generator.
interface Product6026 {}
class Repository6026 {
    /** @return Generator|array|Product6026 */
    public function all() {
        yield [1];
    }

    /** @return Product6026 */
    public function only() {
        yield 1;
    }

    /** @return array|Product6026 */
    public function notGenerator() {
        return [];
    }

    public function run(): void {
        foreach ($this->all() as $p) {
            echo count($p);
        }
        foreach ($this->only() as $p) {
            echo $p;
        }
        foreach ($this->notGenerator() as $p) {  // still reported: no yield
            echo $p;
        }
    }
}

// 4. (continued) still reported: a third declaration outside of the if/else, and an if/else in a loop (both branches can run)
if (\interface_exists(Dependency6026::class)) {
    class Third6026 {}
    trait ThirdTrait6026 {}
} else {
    class Third6026 {}
    trait ThirdTrait6026 {}
}
class Third6026 {}
trait ThirdTrait6026 {}
class ThirdUser6026 extends Third6026 { use ThirdTrait6026; }
foreach ([true, false] as $flag6026) {
    if ($flag6026) {
        class InLoop6026 {}
    } else {
        class InLoop6026 {}
    }
}

// 5. (continued) a conditional (at)return of a generator
class ConditionalRepository6026 {
    /** @return ($flag is true ? Generator : Product6026) */
    public function items(bool $flag) {
        yield 1;
    }

    /** @return ($flag is true ? array : Product6026) */
    public function notGenerator(bool $flag) {
        return $flag ? [] : [1];
    }

    public function run(): void {
        foreach ($this->items(false) as $p) {
            echo $p;
        }
        foreach ($this->notGenerator(false) as $p) {  // still reported: no yield
            echo $p;
        }
    }
}

// 5. (continued) a template type in the (at)return of a generator is kept (not replaced by Generator)
/**
 * @template T of Generator
 * @param T $source
 * @return T
 */
function pass_through6026($source) {
    yield from $source;
}

// 5. (continued) a generator of a generic class, with the class template type substituted
/** @template T */
class GenericRepository6026 {
    /** @var list<T> */
    private $items = [];

    /** @return Generator<int,T>|array|Product6026 */
    public function all() {
        yield from $this->items;
    }
}
/** @param GenericRepository6026<string> $repository */
function use_generic_repository6026(GenericRepository6026 $repository): void {
    foreach ($repository->all() as $p) {
        echo strlen($p);
    }
}

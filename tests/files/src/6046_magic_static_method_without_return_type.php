<?php
// `@method static name()` without a return type is a static method with an unknown return type
// in a class that has a static `__callStatic` (e.g. a Laravel facade), and an instance method returning static otherwise.
abstract class Facade6046 {
    /** @param list<mixed> $args */
    public static function __callStatic(string $method, array $args): mixed {
        return null;
    }
}

/**
 * @method static array all()
 * @method static get(string $name)
 * @method static static make()
 * @method static fluent()
 */
class Settings6046 extends Facade6046 {}

class SubSettings6046 extends Settings6046 {}

trait CallsStatic6046 {
    /** @param list<mixed> $args */
    public static function __callStatic(string $method, array $args): mixed {
        return null;
    }
}

/**
 * @method static put(string $key, mixed $value)
 */
class Cache6046 {
    use CallsStatic6046;
}

/**
 * @method static get(string $name)
 */
class OwnCallStatic6046 {
    /** @param list<mixed> $args */
    public static function __callStatic(string $method, array $args): mixed {
        return null;
    }
    /** @param list<mixed> $args */
    public function __call(string $method, array $args): mixed {
        return null;
    }
}

/**
 * Unchanged: there is no __callStatic
 * @method static withPlain()
 */
class Plain6046 {
    /** @param list<mixed> $args */
    public function __call(string $method, array $args): mixed {
        return null;
    }
}

function test6046(Settings6046 $settings, Plain6046 $plain, OwnCallStatic6046 $own): void {
    echo strlen(Settings6046::get('timezone'));
    echo strlen($settings->get('timezone'));
    echo strlen(Settings6046::fluent());
    echo strlen(SubSettings6046::get('timezone'));
    echo strlen(Cache6046::put('key', 1));
    echo strlen(OwnCallStatic6046::get('key'));
    echo strlen($own->get('key'));
    // Still reported
    echo intdiv(Settings6046::make(), 2);
    echo intdiv(Settings6046::all(), 2);
    Settings6046::get();
    echo intdiv($plain->withPlain(), 2);
    Plain6046::withPlain();
}

/**
 * A final facade: the unknown return type is not inferred to be void
 * @method static get(string $name)
 */
final class FinalSettings6046 extends Facade6046 {}

function test_final_6046(): string {
    $value = FinalSettings6046::get('timezone');
    return strlen($value) > 0 ? 'set' : 'empty';
}

/**
 * Declared on a trait without __callStatic, used by a class with a static __callStatic
 * @method static fetch(string $name)
 */
trait DeclaresFetch6046 {}

class UsesDeclaresFetch6046 {
    use DeclaresFetch6046;
    /** @param list<mixed> $args */
    public static function __callStatic(string $method, array $args): mixed {
        return null;
    }
}

/**
 * Declared on a parent class without __callStatic
 * @method static lookup(string $name)
 */
class ParentWithoutCallStatic6046 {}

class ChildWithCallStatic6046 extends ParentWithoutCallStatic6046 {
    /** @param list<mixed> $args */
    public static function __callStatic(string $method, array $args): mixed {
        return null;
    }
}

function test_inherited_6046(ParentWithoutCallStatic6046 $parent): void {
    echo strlen(UsesDeclaresFetch6046::fetch('key'));
    echo strlen(ChildWithCallStatic6046::lookup('key'));
    // Still reported: the parent class keeps the reading of phpDocumentor
    echo intdiv($parent->lookup('key'), 2);
    ParentWithoutCallStatic6046::lookup('key');
}

/**
 * Overriding such a method with a real static or instance method is valid
 * @method static fluent()
 * @method static other()
 * @method static int explicitStatic()
 */
class OverriddenFacade6046 {
    /** @param list<mixed> $args */
    public static function __callStatic(string $method, array $args): mixed {
        return null;
    }
}

class OverridesFacade6046 extends OverriddenFacade6046 {
    public function fluent(): static {
        return $this;
    }
    public static function other(): int {
        return 1;
    }
    // Still reported: the annotation has a return type, so it is static
    public function explicitStatic(): int {
        return 1;
    }
}

/**
 * Still reported: without __callStatic, this is an instance method returning static
 * @method static fluent()
 */
class NoCallStaticParent6046 {}

class OverridesNoCallStaticParent6046 extends NoCallStaticParent6046 {
    public static function fluent(): int {
        return 1;
    }
}

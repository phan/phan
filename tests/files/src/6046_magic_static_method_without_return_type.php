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

<?php
// The class of a static call and the function of a call are resolved with their namespace and `use` imports.
namespace {
    class Foo6146 {
        public static function mutate(&$x): void { $x = 1; }
    }
    function by_value6146($x): void {}
}

namespace NS6146 {
    final class Foo6146 {
        public static function mutate($x): void {}
    }
    function make(): \stdClass { return new \stdClass(); }

    class Runner {
        public function fullyQualified(int $x): void {
            if ($x === 1) {
                $v = 1;
            }
            \Foo6146::mutate($x);
            if ($x === 1) {
                echo $v;  // should warn: the global Foo6146::mutate() takes $x by reference
            }
        }

        public function namespaced(int $x): void {
            if ($x === 1) {
                $v = 1;
            }
            Foo6146::mutate($x);
            if ($x === 1) {
                echo $v;  // NS6146\Foo6146::mutate() takes $x by value
            }
        }

        public function relative(int $x): void {
            if ($x === 1) {
                $v = 1;
            }
            namespace\Foo6146::mutate($x);
            if ($x === 1) {
                echo $v;  // NS6146\Foo6146::mutate() takes $x by value
            }
        }
    }

    function redundant6146(): void {
        if (make()) {  // should warn: make() is always truthy (a function of the namespace is not a special case)
            echo 1;
        }
    }
}

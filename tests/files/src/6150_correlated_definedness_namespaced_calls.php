<?php
// A variable passed to any method is not tracked, whatever class the name of a static call resolves to.
namespace {
    class Foo6150 {
        public static function mutate(&$x): void { $x = 1; }
    }
    function by_value6150($x): void {}
}

namespace NS6150 {
    final class Foo6150 {
        public static function mutate($x): void {}
    }
    function make(): \stdClass { return new \stdClass(); }

    class Runner {
        public function fullyQualified(int $x): void {
            if ($x === 1) {
                $v = 1;
            }
            \Foo6150::mutate($x);
            if ($x === 1) {
                echo $v;  // should warn: the global Foo6150::mutate() takes $x by reference
            }
        }

        public function namespaced(int $x): void {
            if ($x === 1) {
                $v = 1;
            }
            Foo6150::mutate($x);
            if ($x === 1) {
                echo $v;  // still reported: a method (NS6150\Foo6150::mutate() takes $x by value, but methods are not trusted)
            }
        }

        public function relative(int $x): void {
            if ($x === 1) {
                $v = 1;
            }
            namespace\Foo6150::mutate($x);
            if ($x === 1) {
                echo $v;  // still reported: a method (NS6150\Foo6150::mutate() takes $x by value, but methods are not trusted)
            }
        }
    }

    function redundant6150(): void {
        if (make()) {  // should warn: make() is always truthy (a function of the namespace is not a special case)
            echo 1;
        }
    }
}

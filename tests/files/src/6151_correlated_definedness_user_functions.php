<?php
// A variable passed to a user-defined function or a method is not tracked, even when the declaration that Phan sees takes it
// by value: another declaration may be the one that is called at run time.
namespace {
    if (rand(0, 1)) {
        final class Mutator6151 {
            public static function mutate($x): void {}
        }
    } else {
        final class Mutator6151 {
            public static function mutate(&$x): void { $x = 1; }
        }
    }

    class Caller6151 {
        public function call(int $x): void {
            if ($x === 1) {
                $v = 1;
            }
            Mutator6151::mutate($x);
            if ($x === 1) {
                echo $v;  // should warn: the other declaration of the class takes $x by reference
            }
        }
    }

    function mutate6151(&$kind): void { $kind = 'a'; }
}

namespace N6151 {
    if (false) {
        function mutate6151($kind): void {}
    }

    function g(string $kind): void {
        if ($kind === 'a') {
            $v = 1;
        }
        mutate6151($kind);
        if ($kind === 'a') {
            echo $v;  // should warn: N6151\mutate6151() is never declared, the global function takes $kind by reference
        }
    }

    function internal(string $kind): void {
        if ($kind === 'a') {
            $v = 1;
        }
        echo strlen($kind);
        if ($kind === 'a') {
            echo $v;  // defined: the internal function strlen() takes $kind by value
        }
    }
}

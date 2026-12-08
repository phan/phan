<?php
// Classes with the same name that are declared on one line in different namespaces: the methods of the class of the receiver are looked at
namespace QuickSameLineA { final class C { public ?string $p = null; public function touch(): void { $this->p = null; } } } namespace QuickSameLineB { final class C { public ?string $p = null; public function touch(): void { echo 1; } } }

namespace QuickSameLine {
    function takesString(string $s): void {
    }

    function reset(\QuickSameLineA\C $c): void {
        if ($c->p === null) {
            return;
        }
        $c->touch();
        takesString($c->p);  // reported: touch() assigns null
    }

    function kept(\QuickSameLineB\C $c): void {
        if ($c->p === null) {
            return;
        }
        $c->touch();
        takesString($c->p);  // not reported: touch() does not assign $p
    }
}

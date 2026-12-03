<?php
namespace App\Sub;

use Acme\Lib\Arch\Pending;

// The members that an internal class of another package has through `@mixin` are internal only if they are themselves
// (or the class of the mixin is), and belong to the package of the mixin.
function mixin(Pending $pending): int {
    return $pending->toHave() + $pending->value + $pending->match()  // not reported
        + $pending->innerExpect()  // not reported: an internal method of the project
        + $pending->innerMatch()  // reported: an internal method of acme/tools
        + $pending->own();  // reported: a method of the internal class
}

function create(): Pending {
    return new Pending();  // reported: the constructor of the internal class
}

class ExtendsPending extends Pending {  // reported: the internal class
}

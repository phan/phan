<?php
namespace App;

// A class of the project that an internal class of another package has as its `@mixin`.
class Expect {
    /** @var int */
    public $value = 1;

    public function toHave(): int {
        return 1;
    }

    /** @internal */
    public function innerExpect(): int {
        return 2;
    }
}

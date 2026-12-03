<?php
namespace Acme\Lib\Extra;

class Matcher {
    public function match(): int {
        return 4;
    }

    /** @internal */
    public function innerMatch(): int {
        return 5;
    }
}

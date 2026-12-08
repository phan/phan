<?php

function test348(string $s): void {
    // empty() of a nested offset of a string is safe: no PhanTypeMismatchDimFetch
    if (empty($s['x']['k'])) {
        echo "empty\n";
    }
}
test348('abc');

<?php

namespace NS337;

// Every condition of a match arm is used: it is compared with the subject
function describe(mixed $v): string
{
    return match (true) {
        is_string($v), is_int($v) => (string)$v,
        default => '',
    };
}

// In the condition list of a `for`, only the last value is used
function loop(mixed $x): void
{
    for ($i = 0; is_string($x), $i < 3; $i++) {
        echo $i;
    }
}

echo describe(1);
loop('a');

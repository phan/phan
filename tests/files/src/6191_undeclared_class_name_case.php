<?php
// A call of a function must not make a class with the name of the function, spelled as the function is.
function undeclaredcase6191(string $s): string {
    return $s;
}

function test6191(): array {
    $s = undeclaredcase6191('x');
    $h = md5($s);
    return [UndeclaredCase6191::extract([], $h), Md5::extract([], $h)];
}

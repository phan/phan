<?php

// A foreach key or value that is not a reference is a copy: counting it down in an inner while loop
// does not change the elements that the foreach visits.
function close_tags_339(array $open_tags): string {
    $trusted = '';
    foreach ($open_tags as $tagname => $opentimes) {
        while ($opentimes > 0) {
            $trusted .= '</' . $tagname . '>';
            $opentimes--;
        }
    }
    return $trusted;
}

function destructured_339(array $pairs): int {
    $total = 0;
    foreach ($pairs as [$name, $count]) {
        while ($count > 0) {
            $total += \strlen($name);
            $count--;
        }
    }
    return $total;
}

// These must still be reported.
function by_reference_339(array $counts): array {
    foreach ($counts as &$count) {
        while ($count > 0) {
            $count--;
        }
    }
    unset($count);
    return $counts;
}

function by_reference_destructured_339(array $pairs): array {
    foreach ($pairs as [&$count, $name]) {
        while ($count > 0) {
            echo $name;
            $count--;
        }
    }
    unset($count);
    return $pairs;
}

function nested_foreach_339(array $a, array $b): void {
    foreach ($a as $v) {
        foreach ($b as $v) {
            echo $v;
        }
    }
}

function while_in_for_339(int $n): void {
    for ($i = 0; $i < $n; $i++) {
        while ($i < 5) {
            $i++;
        }
    }
}

function for_in_for_339(int $n): void {
    for ($i = 0; $i < $n; $i++) {
        for ($i = 0; $i < 3; $i++) {
            echo $i;
        }
    }
}

function for_in_foreach_339(array $a): void {
    foreach ($a as $v) {
        for ($v = 0; $v < 3; $v++) {
            echo $v;
        }
    }
}

function while_in_while_339(int $i): void {
    while ($i > 0) {
        while ($i > 5) {
            $i--;
        }
        $i--;
    }
}

// The outer foreach shadows the for loop's $i, so the while loop is not reported against the for loop.
function shadowed_339(array $a): void {
    for ($i = 0; $i < 3; $i++) {
        foreach ($a as $i) {
            while ($i > 0) {
                $i--;
            }
        }
    }
}

echo close_tags_339(['b' => 2]), destructured_339([['x', 2]]);
var_export(by_reference_339([2]));
var_export(by_reference_destructured_339([[2, 'x']]));
nested_foreach_339([1], [2]);
while_in_for_339(3);
for_in_for_339(3);
for_in_foreach_339([1]);
while_in_while_339(3);
shadowed_339([1]);
// The foreach only reads $i339 in its target, so the while loop consumes the counter of the for loop
function read_in_target339(): array {
    $dest339 = [];
    for ($i339 = 3; $i339 > 0; $i339--) {
        foreach ([7] as $dest339[$i339]) {
            while ($i339 > 0) {
                $i339--;
            }
        }
    }
    return $dest339;
}
var_dump(read_in_target339());
// The foreach only reads $j339 to find the name of the variable that it assigns
function read_in_name339(): void {
    for ($j339 = 3; $j339 > 0; $j339--) {
        foreach ([7] as ${'dest' . $j339}) {
            while ($j339 > 0) {
                $j339--;
            }
        }
    }
}
read_in_name339();
// The key is a copy, also when a reference target reads it as an index
function key_read_by_reference_target339(array $pairs339): array {
    $out339 = [];
    foreach ($pairs339 as $n339 => &$out339[$n339]) {
        while ($n339 > 0) {
            $n339--;
        }
    }
    return $out339;
}
var_dump(key_read_by_reference_target339([1]));

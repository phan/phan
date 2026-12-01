<?php
function regex_lookbehind_6114(string $s): array {
    if (preg_match_all('/(?<=[\s(]|^)[!-]e:(?P<search>[0-9,]*)/', $s, $m)) {
        echo intdiv($m['search'], 2);  // should warn: array<int,string>
        echo $m[2];  // should warn: there is no group 2
        return $m['search'];
    }
    return [];
}
function regex_negative_lookbehind_6114(string $s): string {
    if (preg_match('/(?<!x)(?<word>[a-z]+)[(](?:a)(?i:(b))(?#c(d)/', $s, $m)) {
        echo $m[2];
        echo $m[3];  // should warn
        echo $m['x'];  // should warn
        return $m['word'];
    }
    return '';
}

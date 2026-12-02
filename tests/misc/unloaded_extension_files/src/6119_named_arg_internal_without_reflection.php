<?php
// Requires that the PHP extension yaml is not loaded
// yaml_parse() is in Phan's signature map; without the yaml extension in the PHP that runs the tests,
// the parameter names come from the signature map.
function named_args_6119(string $s): mixed {
    $a = yaml_parse($s, callbacks: []);
    $b = yaml_parse(input: $s, pos: 1);
    $c = yaml_parse($s, postion: 1);  // should warn
    $d = yaml_parse($s, pos: 'x');  // should warn
    return [$a, $b, $c, $d];
}
function missing_named_args_6119(string $s): array {
    $a = yaml_parse(callbacks: []);  // should warn: $input is required
    $b = yaml_parse(input: $s);  // $pos, $ndocs and $callbacks are optional
    $c = array_map(fn(string $x): mixed => yaml_parse(pos: 1), [$s]);  // should warn
    $d = yaml_parse(pos: 0, input: $s, callbacks: []);
    return [$a, $b, $c, $d];
}
function callback_named_args_6119(): array {
    $a = call_user_func('yaml_parse', callbacks: []);  // should warn: $input is required
    $b = call_user_func('yaml_parse', input: 'a', pos: 0);
    return [$a, $b];
}

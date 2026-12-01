<?php
// yaml_parse() is in Phan's signature map, but the yaml extension is not loaded in the PHP that runs the tests,
// so the parameter names come from the signature map.
function named_args_6119(string $s): mixed {
    $a = yaml_parse($s, callbacks: []);
    $b = yaml_parse(input: $s, pos: 1);
    $c = yaml_parse($s, postion: 1);  // should warn
    $d = yaml_parse($s, pos: 'x');  // should warn
    return [$a, $b, $c, $d];
}

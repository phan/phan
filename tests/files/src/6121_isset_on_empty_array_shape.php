<?php
/**
 * @param list<array{c_id:int,c_name:string}> $rows
 * @return list<string>
 */
function loop_prev_6121(array $rows): array {
    $out = [];
    $prev = [];
    foreach ($rows as $row) {
        if (!empty($prev['c_id']) && $row['c_id'] !== $prev['c_id']) {
            $out[] = $prev['c_name'];
        }
        if (isset($prev['c_id'])) {
            $out[] = $prev['c_name'];
        }
        if (array_key_exists('c_id', $prev)) {
            $out[] = $prev['c_name'];
        }
        $prev = $row;
    }
    return $out;
}
function non_empty_shape_6121(): void {
    $q = ['a' => 1];
    if (isset($q['b'])) {
        echo $q['c'];  // should warn: $q is a shape without c
    }
    $e = [];
    echo $e['x'];  // should warn: empty array
}

<?php
// After dim checks on mixed, the empty array of a falsey check is merged into an array shape with only optional fields.
// Merging the falsey and truthy branches still gives mixed again.
function test6190DimThenEmpty(mixed $p) {
    if (!empty($p['k'])) { echo 1; }
    if (!empty($p)) { echo 2; }
    '@phan-debug-var $p';
    echo $p['a'];
}

function test6190Conditions(mixed $p) {
    if (!empty($p['k'])) { echo 1; }
    if (!empty($p) && $p['task_limit'] && array_key_exists('nb_active_tasks', $p)) { echo 2; }
    '@phan-debug-var $p';
    echo $p['a'];
}

// Negative control: an explicit early return keeps the value non-empty.
function test6190EarlyReturn(mixed $p) {
    if (!empty($p['k'])) { echo 1; }
    if (!$p) {
        return;
    }
    '@phan-debug-var $p';
    echo $p['a'];
}

// Negative control: 0.0 is missing, so this is not mixed.
function test6190MissingFloat(mixed $p) {
    if (!empty($p['k'])) { echo 1; }
    if (!$p) {
        if (is_float($p)) {
            return;
        }
    }
    '@phan-debug-var $p';
}

// Negative control: the empty array was replaced by an array with a required field.
function test6190RequiredField(mixed $p) {
    if (!$p) {
        if (is_array($p)) {
            $p = ['k' => 1];
        }
    }
    '@phan-debug-var $p';
    return $p;
}

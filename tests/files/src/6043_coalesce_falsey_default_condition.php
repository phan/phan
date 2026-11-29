<?php
class Holder6043 { public ?string $p = null; }

/** @param array{a: string, b?: ?string} $data */
function useData6043(array $data): string {
    if ($data['b'] ?? null) {
        '@phan-debug-var $data';
        return $data['b'];
    }
    return $data['a'];
}

/** @param array{a: string, b?: ?string} $data */
function negated6043(array $data): string {
    if (!($data['b'] ?? false)) {
        return '';
    }
    return $data['b'];
}

function vars6043(?string $x, Holder6043 $o): string {
    if ($x ?? '') {
        echo strlen($x);
    }
    if ($o->p ?? 0) {
        echo strlen($o->p);
    }
    if ($x ?? []) {
        echo strlen($x);
    }
    if (!($o->p ?? null)) {
        return '';
    }
    return $o->p;
}

// Still warns: the default is not known to be falsey
/** @param array{a: string, b?: ?string} $data */
function truthyDefault6043(array $data, string $d): string {
    if ($data['b'] ?? 'x') {
        return $data['b'];
    }
    if ($data['b'] ?? $d) {
        return $data['b'];
    }
    return $data['a'];
}

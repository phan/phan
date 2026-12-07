<?php
namespace NS6223;

const GET_EXTENDED = 2;

interface IMemcached {
    public function getMultiByKey($server_key, $keys, $flags = null);
}

class Cache implements IMemcached {
    public function getMultiByKey($server_key, $keys, $flags = 0) {
        // $flags is inferred as ?mixed from the interface: not reported
        if ($flags & GET_EXTENDED) {
            return null;
        }
        return [$server_key, $keys];
    }
}

/**
 * @param ?mixed $a
 * @param array $arr
 * @param \stdClass $obj
 * @param ?array $narr
 */
function test($a, $arr, $obj, $narr) {
    // Not reported: ?mixed is the same set of values as mixed
    $r = [$a & 2, 2 | $a, $a ^ 2, $a << 1, 1 >> $a];
    $b = $a;
    $b &= 2;
    $c = 2;
    $c |= $a;
    $d = $a;
    $d <<= 1;
    $e = 8;
    $e >>= $a;
    // Still reported
    $r[] = $arr & 2;
    $r[] = 2 | $obj;
    $r[] = $narr ^ 2;
    $r[] = $arr << 1;
    $f = $obj;
    $f &= 2;
    $g = 1;
    $g <<= $arr;
    $r[] = null & 2;
    return [$r, $b, $c, $d, $e, $f, $g];
}

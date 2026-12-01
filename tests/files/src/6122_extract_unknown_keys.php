<?php
// extract() of an array whose keys Phan doesn't know may define variables of any name in that scope.
class ExtractUnknownKeys6122 {
    public function plainArray(array $params) {
        echo $before;  // still undeclared: read before extract()
        extract($params);
        return $dateFrom;
    }

    /** @param array<string,int> $params */
    public function genericArray(array $params) {
        if (!isset($params['x'])) {
            $y = 'x';
        }
        extract($params);
        echo $y;  // may have been defined by extract()
        $this->takesArray($dateFrom);  // the type of an extracted variable is the array's value type
        return $dateFrom;
    }

    public function untyped($params) {
        extract($params, EXTR_PREFIX_ALL, 'p');
        return $p_dateFrom;
    }

    public function ifExists(array $params) {
        extract($params, EXTR_IF_EXISTS);  // only overwrites existing variables
        return $dateFrom;
    }

    /** @param array{a:int} $params */
    public function knownShape(array $params) {
        extract($params);
        return $a + $dateFrom;  // keys are known: $dateFrom is undeclared
    }

    public function inBranch(array $params) {
        if (rand(0, 1)) {
            extract($params);
        }
        $g = function () {
            return $dateFrom;  // other scope: undeclared
        };
        return $dateFrom . $g();
    }

    public function otherMethod() {
        return $dateFrom;
    }

    /** @param array<int,string> $values */
    public function takesArray(array $values): void {
        var_dump($values);
    }
}
function extract_unknown_keys_6122(?array $params) {
    extract($params);
    return $dateFrom;
}

function consume_6122(string $value = ''): void {
    echo $value;
}

/** @param array<string,mixed> $params */
function extract_reads_6122(array $params, bool $flag): void {
    if ($flag) {
        $row = ['id' => 1];
    }
    extract($params);
    echo $row['id'];              // a dim read of a variable that extract() may have defined
    consume_6122(value: $dateFrom);  // a named argument
    $text .= 'x';                 // a compound assignment
    $list[] = 1;
    echo count(compact('other'));
    $f = function () use ($used) {
        return $used;
    };
    $f();
    foreach ([1, 2] as $_) {
        echo $carried;
        $carried = 1;
    }
}

/** @param list<string> $list */
function extract_int_keys_6122(array $list): void {
    extract($list);
    echo $missing;  // still reported: integer keys don't create variables without a prefix
    extract($list, EXTR_PREFIX_ALL, 'n');
    echo $n_0;
    echo $other;  // still reported
}

/** @param array<string,int> $params */
function extract_unset_6122(array $params, bool $flag): void {
    extract($params);
    unset($x);
    echo $x;  // still reported: unset
    if ($flag) {
        $x = 1;
    }
    echo $x;  // possibly undeclared
    unset($y);
    extract($params);
    echo $y;  // extract() may define it again
}

/** @param array<string,int> $params */
function extract_prefix_6122(array $params, string $prefix, int $flags): void {
    extract($params, EXTR_PREFIX_ALL, 'p');
    echo $p_a;
    echo $dateFrom;  // still reported: only names starting with p_
    extract($params, EXTR_PREFIX_IF_EXISTS, 'q');
    echo $other;  // still reported
    extract(prefix: 'r', array: $params, flags: EXTR_PREFIX_ALL);
    echo $r_a;
    echo $s_a;  // still reported
    extract($params, EXTR_PREFIX_ALL, $prefix);
    echo $anything;  // the prefix is not known
}

/** @param array<string,int> $params */
function extract_unknown_flags_6122(array $params, int $flags): void {
    extract($params, $flags, 'p');
    echo $anything;
}

/** @param array<string,int> $params */
function extract_prefix_same_6122(array $params): void {
    extract($params, EXTR_PREFIX_SAME, 'p');
    echo $anything;
    extract($params, EXTR_PREFIX_INVALID, 'p');
    echo $anything2;
}

function extract_shape_prefix_6122(): void {
    extract(['a' => 1, 5 => 2], EXTR_PREFIX_ALL, 'p');
    echo $p_a, $p_5;
    echo $pa;  // still reported: PHP adds an underscore
}

/** @param array<string,int> $params */
function extract_conditional_unset_6122(array $params, bool $flag): void {
    extract($params);
    if ($flag) {
        unset($x);
    }
    echo $x;  // possibly undeclared: unset on one branch
    unset($y);
    extract($params);
    echo $y;  // extract() may define it again
    unset($z);
    if ($flag) {
        extract($params);
    }
    echo $z;  // possibly undeclared: defined again on one branch
}

/** @param array<string,int> $params the operands of compound assignments have the type of extracted variables */
function extract_assign_op_6122(array $params): void {
    extract($params);
    $a |= 1; $b &= 1; $c ^= 1; $d += 1; $e -= 1; $f *= 2; $g /= 2; $h %= 2; $i **= 2; $j .= 'x'; $k ??= 1; $l <<= 1; $m >>= 1;
    $n[] = 1; $o['k'] = 1; $p['k'] .= 'x'; $q['k'] += 1;
    echo $a, $b, $c, $d, $e, $f, $g, $h, $i, $j, $k, $l, $m, count($n), count($o), $p['k'], $q['k'];
}
/** @param array<string,mixed> $params */
function extract_assign_op_mixed_6122(array $params): void {
    extract($params);
    $a |= 1; $d += 1; $j .= 'x';
    echo $a, $d, $j;
}
/** @param list<int> $params */
function extract_assign_op_int_keys_6122(array $params): void {
    extract($params);
    $a |= 1;  // still reported
    echo $a;
}

function receive_6122(int $value = 0, int $side = 0): void {
    echo $value, $side;
}

/** @param array<string,int> $params */
function extract_in_later_named_argument_6122(array $params): void {
    receive_6122(value: $missing, side: extract($params));  // still reported: read before the extract()
    receive_6122(value: $dateFrom);
}

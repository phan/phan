<?php
// 1. A write to a nested array element with a key that is not a literal (or on a property of $this)
// keeps the other keys of the containers that may have existed before.
class Buckets6029 {
    /** @var array<string, array<string, mixed>> */
    private array $buckets = [];
    /** @var array{a:array{b:int,c:int}} */
    private array $shape = ['a' => ['b' => 1, 'c' => 2]];
    /** @var array<string,array{x:int,y:int}> */
    private array $rows = [];

    public function add(string $k): void {
        if (!isset($this->buckets[$k])) { return; }
        $this->buckets[$k]['inflows']['a']['amount'] += 1.0;
        $this->buckets[$k]['inflows']['a']['count']++;  // no warning
    }

    public function stillReported(string $k): void {
        $this->shape['a']['b'] = 3;
        echo $this->shape['a']['c'];
        echo $this->shape['a']['zz'];  // should warn
        $this->rows[$k]['x'] = 1;
        echo $this->rows[$k]['y'];
        echo $this->rows[$k]['zz'];  // should warn
    }
}

function locations6029(array $buckets, string $key, string $l): array {
    $buckets[$key]['children'][$l]['taxable_amount'] = round($buckets[$key]['children'][$l]['taxable_amount'] + 1, 2);
    $buckets[$key]['children'][$l]['tax_amount'] = round($buckets[$key]['children'][$l]['tax_amount'] + 1, 2);  // no warning
    return $buckets;
}

function mixedContainer6029(mixed $v, string $k): void {
    $v[$k]['a'] = 1;
    echo $v[$k]['b'];  // no warning
}

/** @param array<string,array{x:int,y:int}> $m */
function newContainers6029(array $m, string $k): void {
    $a = [];
    $a['x']['y'] = 1;
    echo $a['x']['z'];  // should warn: $a['x'] is new
    $b = [];
    $b[$k]['y'] = 1;
    echo $b[$k]['z'];  // should warn: $b[$k] is new
    $c = ['x' => ['y' => 1, 'w' => 2]];
    $c['x']['y'] = 2;
    echo $c['x']['w'];
    echo $c['x']['z'];  // should warn
    $m[$k]['x'] = 1;
    echo $m[$k]['y'];
    echo $m[$k]['zz'];  // should warn
}

// 2. A type inferred for a property in an `if` without `else` does not leak into the code after it.
/**
 * @property int $id
 * @property string $object_type
 */
class Magic6029 {
    public function __get(string $k): mixed { return null; }
    public function check(): void {
        if ($this->id && in_array($this->object_type, ['A', 'B'])) { echo 1; }
        if ($this->id && $this->object_type === 'C') { echo 2; }
        if ($this->id && in_array($this->object_type, ['D', 'E'])) { echo 3; }  // no warning
    }
}

class Real6029 {
    public int $id = 0;
    public string $t = '';
    public ?string $n = null;
    public static string $s = '';

    public function three(): void {
        if ($this->id && in_array($this->t, ['A', 'AA'])) { echo 1; }
        if ($this->id && in_array($this->t, ['C', 'CC'])) { echo 2; }  // no warning
        if ($this->id && in_array($this->t, ['D', 'DD'])) { echo 3; }  // no warning
    }

    public function elseifChain(): void {
        if ($this->id && in_array($this->t, ['A', 'AA'])) {
            echo 1;
        } elseif ($this->id && in_array($this->t, ['B', 'BB'])) {
            echo 2;
        }
        if ($this->id && in_array($this->t, ['C', 'CC'])) { echo 3; }  // no warning
    }

    public function staticProperty(): void {
        if (in_array(self::$s, ['A', 'AA'])) { echo 1; }
        if (in_array(self::$s, ['C', 'CC'])) { echo 2; }  // no warning
        if (in_array(self::$s, ['D', 'DD'])) { echo 3; }  // no warning
    }

    public function stillNarrowed(): void {
        if (in_array($this->t, ['A', 'AA'])) {
            if (in_array($this->t, ['C', 'CC'])) { echo 1; }  // should warn
        }
        if (in_array($this->t, ['A', 'AA'])) {
            echo 2;
        } elseif (in_array($this->t, ['B', 'BB'])) {
            echo 3;
        } else {
            return;
        }
        if (in_array($this->t, ['C', 'CC'])) { echo 4; }  // should warn: 'A'|'AA'|'B'|'BB'
    }

    public function narrowedOnAllPaths(): void {
        if (!is_string($this->n)) { return; }
        if ($this->id && in_array($this->n, ['C', 'CC'])) { echo 1; }
        echo intdiv($this->n, 2);  // should warn: string
    }
}

class SideEffect6029 {
    public static string $s = '';
    public static function setB(bool $c): void {
        if ($c) {
            self::$s = 'B';
        }
    }
    public static function test(bool $c): void {
        if (in_array(self::$s, ['A'], true)) {
            echo "a";
        }
        // The narrowing to 'A' only holds inside the if: the call must not leave 'A'|'B' as the type.
        self::setB($c);
        $w = self::$s;
        '@phan-debug-var $w';
    }
}

class SideEffectOptional6029 {
    public static string $s = '';
    public static int $n = 0;
    public static function setB(bool $c): void {
        if ($c) {
            self::$s = 'B';
        }
    }
    public static function test(bool $c): void {
        if (self::$s === 'A') {
            echo "a";
        }
        // Assigning another static property must not make the call below forget the declared type of $s.
        self::$n = 5;
        self::setB($c);
        $w = self::$s;
        '@phan-debug-var $w';
    }
}

<?php
// An assignment to an offset of an untyped property that holds an ArrayAccess object calls offsetSet():
// it does not add array types to the property.

class Box6182 implements ArrayAccess {
    private array $v = [];
    public function offsetExists($o): bool { return isset($this->v[$o]); }
    public function offsetGet($o): mixed { return $this->v[$o]; }
    public function offsetSet($o, $value): void { $this->v[$o] = $value; }
    public function offsetUnset($o): void { unset($this->v[$o]); }
}

class Svc6182 { public function run(): int { return 1; } }

class Test6182 {
    protected $container;
    protected static $static_container;
    protected $items;
    protected $unknown;
    protected $maybe_array;
    protected $nullable;

    public function setUp(bool $b, ?Box6182 $n): void {
        $this->container = new Box6182();
        $this->container['flash'] = function ($c) { return 1; };
        $this->container['svc'] = new Svc6182();
        self::$static_container = new Box6182();
        self::$static_container['svc'] = new Svc6182();
        // These do become arrays
        $this->items = [];
        $this->items['a'] = 1;
        $this->unknown['k'] = 2;
        $this->maybe_array = $b ? new Box6182() : [];
        $this->maybe_array['svc'] = new Svc6182();
        $this->nullable = $n;
        $this->nullable['x'] = 'value';
    }

    public function other(): void {
        $this->container['other'] = new Svc6182();
    }

    public function test(): void {
        $this->container['db']->table('x');
        $c = $this->container;
        '@phan-debug-var $c';
        $s = self::$static_container;
        '@phan-debug-var $s';
        $i = $this->items;
        '@phan-debug-var $i';
        $u = $this->unknown;
        '@phan-debug-var $u';
        $m = $this->maybe_array;
        '@phan-debug-var $m';
        $n = $this->nullable;
        '@phan-debug-var $n';
        var_dump($c, $s, $i, $u, $m, $n);
    }
}

class Holder6182 {
    public $container;
    public function init(bool $b): void {
        $this->container = $b ? new Box6182() : [];
    }
}

function narrowed6182(Holder6182 $h): void {
    if ($h->container instanceof Box6182) {
        // The property of another object, narrowed to the object: no array types are added either
        $h->container['svc'] = new Svc6182();
    }
}

function read6182(Holder6182 $h): void {
    $c = $h->container;
    '@phan-debug-var $c';
    var_dump($c);
}

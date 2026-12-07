<?php

// `++`/`--` on an untyped property whose type is not yet known gives an int, not float|int.
class Counter6213 {
    private $n;
    public function inc(): void { $this->n++; }
    public function run(): void {
        $this->n = 0;
        $this->inc();
        if ($this->n % 10 == 0) { echo "x"; }
    }
}

class PreIncDec6213 {
    private $n;
    public function inc(): void { ++$this->n; }
    public function dec(): void { $this->n--; }
    public function run(): int {
        $this->n = 0;
        $this->inc();
        $this->dec();
        return $this->n % 10;
    }
}

// Still reported: the property can be a float.
class FloatCounter6213 {
    private $n;
    public function inc(): void { $this->n++; }
    public function setHalf(): void { $this->n = 1.5; }
    public function run(): int {
        $this->n = 0;
        $this->inc();
        return $this->n % 10;
    }
}

// Still reported: the property is a float.
class FloatOnly6213 {
    private $n = 1.5;
    public function inc(): void { $this->n++; }
    public function run(): int {
        return $this->n % 10;
    }
}

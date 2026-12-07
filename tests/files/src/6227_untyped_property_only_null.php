<?php

namespace NS6227;

class Conn {
    public function fetch(string $k): ?string {
        return $k;
    }
}

class Limiter {
    public $conn;
    private $path;
    /** @var ?Conn */
    public $documented;
    public ?Conn $typed = null;

    public function __construct(bool $connect) {
        $this->path = null;
        if ($connect) {
            $this->open();
        } else {
            $this->conn = null;
        }
        $this->documented = null;
    }

    public function begin($name): void {
        $this->path = $name;
    }

    public function read(): ?string {
        // Not proven to be null: open() is analyzed later, and begin() assigns a value of an unknown type.
        echo "saved at {$this->path}";
        return $this->conn->fetch('a');
    }

    public function open(): void {
        $this->conn = new Conn();
    }

    public function proven(): ?string {
        $this->conn = null;
        // Proven to be null in this scope.
        return $this->conn->fetch('a');
    }

    public function declared(): ?string {
        $this->typed = null;
        return $this->typed->fetch('a');
    }
}

class Box {
    public $value;
}

function test_local(): void {
    $box = new Box();
    $box->value = null;
    // Proven to be null in this scope.
    $box->value->fetch();
}

class Getter {
    private $foo;

    /** @return null */
    public function __get(string $name) {
        return null;
    }
}

function test_getter(Getter $g): void {
    // The documented type of the result of __get()
    $g->foo->fetch();
}

class DocumentedParent {
    /** @var null */
    protected $p;
}

class DocumentedChild extends DocumentedParent {
    /** @inheritDoc */
    public $p;

    public function m(): void {
        // The documented type of the property that this one overrides
        $this->p->fetch();
    }
}

class LimiterChild extends Limiter {
    public function readInherited(): ?string {
        // Not proven to be null: see Limiter::read()
        return $this->conn->fetch('a');
    }
}

class UntypedParent {
    protected $p;

    public function __construct() {
        $this->p = null;
    }

    public function set($v): void {
        $this->p = $v;
    }
}

class UntypedChild extends UntypedParent {
    public $p;

    public function m(): void {
        // Not proven to be null: the property that this one overrides is assigned a value of an unknown type.
        $this->p->fetch();
    }
}

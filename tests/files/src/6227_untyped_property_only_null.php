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

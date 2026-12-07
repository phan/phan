<?php
namespace NS6218;

trait HasTimeout {
    public function getConnectTimeout(): float {
        return property_exists($this, 'connectTimeout') ? $this->connectTimeout : 10.0;
    }

    public function getRequestTimeout(): float {
        if (property_exists($this, 'requestTimeout')) {
            return $this->requestTimeout;
        }
        return $this->requestTimeout;  // still reported: outside the guard
    }
}

class C {
    use HasTimeout;

    public function early(): mixed {
        if (!property_exists($this, 'early')) {
            return null;
        }
        return $this->early;
    }

    public function withAnd(): bool {
        return property_exists($this, 'flag') && $this->flag;
    }

    public function otherName(): mixed {
        if (property_exists($this, 'a')) {
            return $this->b;  // still reported: another property
        }
        return null;
    }

    public function unguarded(): mixed {
        return $this->noGuard;  // still reported: no guard
    }

    public function typedVariable(C $c): mixed {
        if (property_exists($c, 'extra')) {
            return $c->extra;
        }
        return $c->extra;  // still reported: outside the guard
    }

    public function negated(): mixed {
        if (!property_exists($this, 'neg')) {
            return $this->neg;  // still reported: the property does not exist here
        }
        return null;
    }

    public function viaSelf(): mixed {
        if (property_exists(self::class, 'viaSelf')) {
            return $this->viaSelf;
        }
        return null;
    }
}

class Review6218 {
    public function f(): int {
        if (property_exists($this, 'foo')) {
            echo $this->FOO;  // still reported: property names are case-sensitive
        }
        if (property_exists($this, 'x')) {
            [$this->x] = [1];  // still reported: an assignment
        }
        if (property_exists($this, 'matches')) {
            preg_match('/x/', 'x', $this->matches);  // not reported, and the type written by reference is kept
            return strlen($this->matches);
        }
        return 0;
    }
}

<?php
// After the branches of a falsey check on a mixed property are merged, the property is mixed again, as a variable is (see 6181),
// and not non-empty-mixed next to each falsey value. Inside the branches, the property is narrowed as before.
// ('@phan-debug-var' does not take a property: the property is copied to $x)
// @phan-file-suppress PhanUnusedVariable
namespace NS6245;

/** @return mixed */
function value() {
    return null;
}

class Holder {
    public $v;
}

class C {
    public $v;
    public $w;
    public static $s;
    public ?string $typed = null;

    // `if ($this->v ?? false)` without else
    public function coalesce(): void {
        $this->v = value();
        if ($this->v ?? false) {
            $x = $this->v;
            '@phan-debug-var $x';
        }
        $x = $this->v;
        '@phan-debug-var $x';
        echo $this->v['key'];
    }

    // With else: each branch is narrowed
    public function coalesceWithElse(): void {
        $this->v = value();
        if ($this->v ?? null) {
            $x = $this->v;
            '@phan-debug-var $x';
        } else {
            $x = $this->v;
            '@phan-debug-var $x';
        }
        $x = $this->v;
        '@phan-debug-var $x';
    }

    public function negation(): void {
        $this->v = value();
        if (!$this->v) {
            $x = $this->v;
            '@phan-debug-var $x';
        }
        $x = $this->v;
        '@phan-debug-var $x';
    }

    public function emptyCheck(): void {
        $this->v = value();
        if (empty($this->v)) {
            echo "empty\n";
        }
        $x = $this->v;
        '@phan-debug-var $x';
    }

    // Without an assignment in the method: the property without a declared type is mixed
    public function notAssigned(): void {
        if ($this->v ?? false) {
            echo "set\n";
        }
        $x = $this->v;
        '@phan-debug-var $x';
    }

    // The assignment of another property after the merge combines the types of the branches in one array shape
    public function otherPropertyAssigned(): void {
        $this->v = value();
        if ($this->v ?? false) {
            echo "set\n";
        }
        $this->w = 1;
        $x = $this->v;
        '@phan-debug-var $x';
    }

    // Unchanged: only the truthy part is left after an early return
    public function earlyReturn(): void {
        $this->v = value();
        if (!$this->v) {
            return;
        }
        $x = $this->v;
        '@phan-debug-var $x';
    }

    // Unchanged: null is not every falsey value, the property stays nullable
    public function assignNull(): void {
        $this->v = value();
        if (!$this->v) {
            $this->v = null;
        }
        $x = $this->v;
        '@phan-debug-var $x';
        echo $this->v['key'];
    }

    // Unchanged: a declared type that is not mixed
    public function declaredType(): void {
        if ($this->typed ?? false) {
            $x = $this->typed;
            '@phan-debug-var $x';
        }
        $x = $this->typed;
        '@phan-debug-var $x';
    }

    // A property of another object and a static property
    public function otherObject(Holder $h): void {
        $h->v = value();
        if ($h->v ?? false) {
            echo "set\n";
        }
        $x = $h->v;
        '@phan-debug-var $x';
    }

    public function staticProperty(): void {
        self::$s = value();
        if (self::$s ?? false) {
            echo "set\n";
        }
        $x = self::$s;
        '@phan-debug-var $x';
    }
}

// Unchanged: a variable
function variable(): void {
    $v = value();
    if ($v ?? false) {
        $x = $v;
        '@phan-debug-var $x';
    }
    $x = $v;
    '@phan-debug-var $x';
}

// A branch that assigns a nullable array: the property keeps ?array next to mixed, as a variable does
function maybeArray(): ?array {
    return rand(0, 1) ? [] : null;
}

class NullableBranch {
    public $v;

    public function ifElse(bool $c): void {
        if ($c) {
            $this->v = maybeArray();
        } else {
            $this->v = value();
            if (!$this->v) {
                echo "falsey\n";
            }
        }
        $x = $this->v;
        '@phan-debug-var $x';
        echo $this->v['key'];
    }

    // The falsey check first, then the nullable array on one branch
    public function checkFirst(bool $c): void {
        $this->v = value();
        if (!$this->v) {
            echo "falsey\n";
        }
        if ($c) {
            $this->v = maybeArray();
        }
        $x = $this->v;
        '@phan-debug-var $x';
        echo $this->v['key'];
    }
}

function nullableBranchVariable(bool $c): void {
    if ($c) {
        $v = maybeArray();
    } else {
        $v = value();
        if (!$v) {
            echo "falsey\n";
        }
    }
    $x = $v;
    '@phan-debug-var $x';
    echo $v['key'];
}

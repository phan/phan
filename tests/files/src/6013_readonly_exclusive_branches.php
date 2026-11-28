<?php

// A readonly property that is assigned in a branch that returns or throws, and in a case of a switch statement,
// is not assigned again by an assignment after it. Still reported: an assignment that is reached after another one.

namespace NS6013;
final class G {
    public readonly ?string $a;
    public readonly ?int $b;
    public function __construct(?string $x, bool $flag) {
        if ($x === null) {
            $this->a = 'default';
            $this->b = null;
            return;
        }
        $this->a = $x;
        if ($flag) {
            $this->b = 1;
        } else {
            $this->b = 2;
        }
    }
}
final class Twice {
    public readonly int $a;
    public readonly int $b;
    public readonly int $c;
    public function __construct(bool $f) {
        $this->a = 1;
        $this->a = 2;
        if ($f) { $this->b = 1; }
        $this->b = 2;
        if ($f) { $this->c = 1; throw new \Exception(); }
        $this->c = 2;
    }
}
final class More {
    public readonly int $a;
    public readonly int $b;
    public readonly int $c;
    public readonly int $d;
    public function __construct(int $k, array $items) {
        switch ($k) {
            case 1:
                $this->a = 1;
                return;
            case 2:
                $this->a = 2;
                break;
            default:
                $this->a = 0;
        }
        try {
            if ($k > 5) { $this->b = 1; return; }
            $this->c = 1;
        } catch (\Exception $e) {
            $this->c = 2;
            throw $e;
        } finally {
            $this->b = 2;
        }
        $this->c = 3;
        foreach ($items as $item) {
            if ($item) { $this->d = 1; return; }
            $this->d = 2;
        }
    }
}
final class S {
    public readonly int $a;
    public function __construct(int $k) {
        switch ($k) {
            case 1:
                $this->a = 1;
                break;
            case 2:
                $this->a = 2;
                break;
            default:
                $this->a = 0;
        }
    }
}
final class Fall {
    public readonly int $a;
    public readonly int $b;
    public function __construct(int $k) {
        switch ($k) {
            case 1:
                $this->a = 1;
            case 2:
                $this->a = 2;
                break;
            default:
                $this->b = 0;
            case 3:
                $this->b = 3;
        }
    }
}

// What is thrown in a branch can be caught by a try statement around it: the assignment after it is reported.
// An assignment in the condition of an if statement is not in its branch. A method that never returns ends a branch.
final class TryCatchThrow {
    public readonly int $a;
    public readonly int $b;
    public readonly int $c;
    public readonly int $d;
    public readonly int $e;
    public function __construct(bool $cond, bool $flag) {
        try {
            if ($cond) {
                $this->a = 1;
                throw new \RuntimeException();
            }
        } catch (\RuntimeException $e) {
            $this->a = 2; // reported
        }
        try {
            if ($cond) { $this->b = 1; throw new \Exception(); }
        } catch (\Exception $e) {
        }
        $this->b = 2; // reported
        if (($this->c = 1) && $flag) { return; }
        $this->c = 2; // reported
        if ($cond) { $this->d = 1; $this->abort(); }
        $this->d = 2; // not reported: abort() never returns
        if ($flag) {
            try { $this->e = 1; } catch (\Exception $e) {}
            return;
        }
        $this->e = 2; // not reported: the try statement is in the branch
    }
    private function abort(): never { throw new \Exception(); }
}

// A finally block runs after a catch block that returns. A return in a closure does not leave the method.
// An assignment in the label of a case runs while the cases are compared.
final class Second {
    public readonly int $a;
    public function __construct() {
        try {
            throw new \Exception();
        } catch (\Exception $e) {
            $this->a = 1;
            return;
        } finally {
            $this->a = 2; // reported
        }
    }
}
final class Third {
    public readonly int $b;
    public readonly int $c;
    public function __construct(bool $flag, int $k) {
        (function () use ($flag): void { if ($flag) { $this->b = 1; return; } })();
        $this->b = 2; // reported
        switch ($k) {
            case ($this->c = 1):
                break;
            default:
                $this->c = 2; // reported
        }
    }
}

// The label of a case after a default that comes first is compared before the statements of the default run.
final class DefaultFirst {
    public readonly int $a;
    public function __construct(int $k) {
        switch ($k) {
            default:
                $this->a = 1; // the assignment in the label below ran before it, and is the one that is reported
                return;
            case ($this->a = 2):
                break;
        }
    }
}

<?php
namespace QuickThisProperty;

// What a call of a method on `$this` (or on an object in a variable) does to what was inferred about the properties
// is found from the bodies of the methods, which quick mode doesn't keep: the result is the same as without quick mode.
// (See also this_property_after_call_child.php, for methods declared in another file)

class X {
}

function takesX(X $x): void {
}

final class Codes {
    private ?array $codes = null;
    private ?string $label = null;
    private ?X $x = null;

    private function isExpired(): bool {
        return $this->label === 'expired';
    }

    private function assignX(): void {
        $this->x = new X();
    }

    private function maybeResetX(bool $reset): void {
        if ($reset) {
            $this->x = null;
        }
    }

    private function resetXIndirectly(): void {
        $this->maybeResetX(true);
    }

    private function generateAndResetX(): \Generator {
        $this->x = null;
        yield 1;
    }

    public function __call(string $name, array $args): mixed {
        return null;
    }

    /** @return string[] Not reported: isExpired() does not assign $codes */
    public function emptyArrayKept(): array {
        $this->codes = [];
        if ($this->isExpired()) {
            $this->codes[] = 'expired';
        }
        return $this->codes;
    }

    public function emptyStringKept(): string {
        $this->label = '';
        $this->isExpired();
        return $this->label;
    }

    public function nullKept(): X {
        $this->x = null;
        $this->isExpired();
        return $this->x;  // reported: still null
    }

    public function assignedByCall(): void {
        $this->x = null;
        $this->assignX();
        $x = $this->x;
        '@phan-debug-var $x';
    }

    public function mayAssignNull(bool $reset): void {
        if ($this->x === null) {
            return;
        }
        $this->maybeResetX($reset);
        takesX($this->x);  // reported: maybeResetX() may assign null
    }

    public function transitive(): void {
        if ($this->x === null) {
            return;
        }
        $this->resetXIndirectly();
        takesX($this->x);  // reported: resetXIndirectly() calls maybeResetX()
    }

    public function generator(): void {
        if ($this->x === null) {
            return;
        }
        $this->generateAndResetX();
        takesX($this->x);  // not reported: calling a generator method runs none of its body
    }

    /** @return string[] */
    public function undeclaredMethod(): array {
        $this->codes = [];
        $this->undeclared();
        return $this->codes;  // reported: __call() runs for a method that is not declared, and is not looked at
    }

    public function methodExists(): void {
        if ($this->x !== null && method_exists($this->x, 'run')) {
            $this->assignX();
            $this->x->run();  // reported: assignX() assigns $x
        }
    }
}

class Overridable {
    protected ?array $codes = null;
    protected ?X $x = null;

    protected function hook(): void {
        echo \get_class($this);
    }

    /** @return string[] */
    public function emptyArrayForgotten(): array {
        $this->codes = [];
        $this->hook();
        return $this->codes;  // reported: an override of hook() may set what was found to be missing
    }

    public function nonNullKept(): void {
        if ($this->x === null) {
            return;
        }
        $this->hook();
        takesX($this->x);  // not reported
    }
}

class Other {
    public ?X $p = null;

    public function touch(): void {
        echo \get_class($this);
    }

    public function reset(): void {
        $this->p = null;
    }
}

function variableReceiverKept(Other $o): void {
    if ($o->p === null) {
        return;
    }
    $o->touch();
    takesX($o->p);  // not reported: touch() does not assign $p
}

function variableReceiverReset(Other $o): void {
    if ($o->p === null) {
        return;
    }
    $o->reset();
    takesX($o->p);  // reported: reset() assigns null
}

function anonymousClassReceiver(): void {
    $o = new class {
        public ?X $p = null;
        public function reset(): void {
            $this->p = null;
        }
    };
    $o->p = new X();
    $o->reset();
    takesX($o->p);  // reported: reset() assigns null
}

<?php

namespace NS6246;

// A boolean variable assigned from a condition (`$ok = $x instanceof Foo`) and captured by value
// by a closure or arrow function narrows the variables of that condition when it is tested there,
// as it does in the function where it was assigned. Only the operands of the top-level && that read
// nothing but variables also captured by value (no property, no method call) are applied: the closure
// has the values they had when the condition was evaluated. (6034 has the cases where none of them is captured)

interface Source { public function find(array $items): array; }
interface WindowedSource { public function findWindow(array $items, int $offset): array; }
interface MenuSource { public function findMenu(array $items): array; }
interface MetaSource { public function withMeta(array $items): array; }

final class Reader
{
    public function __construct(private readonly Source $source, private Source $current) {}

    private function measure(\Closure $read): array
    {
        return $read();
    }

    // $id is not captured: `$source instanceof WindowedSource` is still applied
    public function arrow(?int $id): \Closure
    {
        $source = $this->source;
        $windowed = $id !== null && $source instanceof WindowedSource;
        return fn(): array => $windowed ? $source->findWindow([], 0) : $source->find([]);
    }

    public function arrowInCallArgument(bool $menuOnly, ?int $id, bool $withMeta): array
    {
        $items = [1];
        $source = $this->source;
        if ($withMeta && $source instanceof MetaSource) {
            $items = $this->measure(fn(): array => $source->withMeta($items));
        }
        $windowed = $id !== null && $items !== [] && $source instanceof WindowedSource;
        return $this->measure(
            fn(): array =>
            $menuOnly && $source instanceof MenuSource
                ? $source->findMenu($items)
                : ($windowed
                    ? $source->findWindow($items, 0)
                    : $source->find($items)),
        );
    }

    public function closure(?int $id): \Closure
    {
        $source = $this->source;
        $windowed = $id !== null && $source instanceof WindowedSource;
        return function () use ($windowed, $source): array {
            return $windowed ? $source->findWindow([], 0) : $source->find([]);
        };
    }

    public function closureCapturingAll(?int $id): \Closure
    {
        $source = $this->source;
        $windowed = $id !== null && $source instanceof WindowedSource;
        return function () use ($source, $id, $windowed): array {
            if ($windowed) {
                '@phan-debug-var $id, $source';
                return $source->findWindow([], $id);
            }
            return [];
        };
    }

    public function staticAndNested(?int $id): \Closure
    {
        $source = $this->source;
        $windowed = $id !== null && $source instanceof WindowedSource;
        return static fn(): \Closure => fn(): array => $windowed ? $source->findWindow([], 0) : $source->find([]);
    }

    public function nestedClosures(?int $id): \Closure
    {
        $source = $this->source;
        $windowed = $id !== null && $source instanceof WindowedSource;
        return function () use ($windowed, $source): \Closure {
            return function () use ($windowed, $source): array {
                return $windowed ? $source->findWindow([], 0) : $source->find([]);
            };
        };
    }

    // The cases below do not narrow $source: each call to findWindow() is reported.

    // The closure's $source is not the captured one
    public function notCaptured(?int $id, Source $other): \Closure
    {
        $source = $this->source;
        $windowed = $id !== null && $source instanceof WindowedSource;
        return function () use ($windowed, $other): array {
            $source = $other;
            return $windowed ? $source->findWindow([], 0) : $source->find([]);
        };
    }

    public function parameterShadows(?int $id): \Closure
    {
        $source = $this->source;
        $windowed = $id !== null && $source instanceof WindowedSource;
        return fn(Source $source): array => $windowed ? $source->findWindow([], 0) : $source->find([]);
    }

    // The outer function may assign another object to $source before the closure is called
    public function capturedByReference(?int $id): \Closure
    {
        $source = $this->source;
        $windowed = $id !== null && $source instanceof WindowedSource;
        return function () use ($windowed, &$source): array {
            return $windowed ? $source->findWindow([], 0) : $source->find([]);
        };
    }

    public function conditionVariableByReference(?int $id): \Closure
    {
        $source = $this->source;
        $windowed = $id !== null && $source instanceof WindowedSource;
        return function () use (&$windowed, $source): array {
            return $windowed ? $source->findWindow([], 0) : $source->find([]);
        };
    }

    public function reassignedInClosure(?int $id, Source $other): \Closure
    {
        $source = $this->source;
        $windowed = $id !== null && $source instanceof WindowedSource;
        return function () use ($windowed, $source, $other): array {
            $items = $source->find([]);
            $source = $other;
            return $windowed ? $source->findWindow($items, 0) : $source->find($items);
        };
    }

    // The property may be assigned another object before the closure is called
    public function property(): \Closure
    {
        $windowed = $this->current instanceof WindowedSource;
        return fn(): array => $windowed ? $this->current->findWindow([], 0) : $this->current->find([]);
    }
}

final class Box
{
    public ?string $file = null;

    /** @phan-assert-if-true !null $this->file */
    public function hasFile(): bool
    {
        return $this->file !== null;
    }
}

// The method narrows a property, which may be modified before the closure is called: only is_string($name) is applied
function methodAssertion(Box $box, ?string $name): \Closure
{
    $ok = $box->hasFile() && is_string($name);
    return fn(): int => $ok ? strlen($box->file) + strlen($name) : 0;
}

// A dropped operand assigns $v: the operand to its left is not applied either, it is about the value replaced
function assignmentInDroppedOperand(int|string $v, int $n): \Closure
{
    $ok = is_string($v) && ($v = $n);
    return function () use ($ok, $v): int {
        if ($ok) {
            '@phan-debug-var $v';
        }
        return (int)$v;
    };
}

function assignmentInDroppedOperandNullable(?string $s, ?string $t): \Closure
{
    $ok = is_string($s) && ($s = $t) === null;
    return fn(): int => $ok ? strlen($s) : 0;
}

final class Holder
{
    public int|string|null $value = null;
}

// An operand to the right of the assignment is applied: it is about the value assigned
function assignmentThenTest(Holder $holder): \Closure
{
    $ok = ($value = $holder->value) !== null && is_string($value);
    return function () use ($ok, $value): int {
        if ($ok) {
            '@phan-debug-var $value';
            return strlen($value);
        }
        return 0;
    };
}

// In the closure, __FUNCTION__ and __METHOD__ name the closure
function magicFunction(string $name): \Closure
{
    $ok = in_array($name, [__FUNCTION__], true);
    return function () use ($ok, $name): string {
        if ($ok) {
            '@phan-debug-var $name';
        }
        return $name;
    };
}

final class Named
{
    public function magicMethod(string $name): \Closure
    {
        $ok = in_array($name, [__METHOD__], true);
        return function () use ($ok, $name): string {
            if ($ok) {
                '@phan-debug-var $name';
            }
            return $name;
        };
    }
}

// compact() reads the variables of the scope it is called in: only is_string($s) is applied
function scopeReadingCall(?string $s): \Closure
{
    $v = 'a';
    $ok = in_array('a', compact('v'), true) && is_string($s);
    return fn(): int => $ok ? strlen($s) : 0;
}

// The dropped operand assigns another variable: is_string($x) is applied
function unrelatedAssignment(?string $x, Holder $holder): \Closure
{
    $ok = is_string($x) && ($y = $holder->value) !== null;
    echo $y ?? '';
    return fn(): int => $ok ? strlen($x) : 0;
}

// The list assigns $x: is_string($x) is not applied
function listAssignment(?string $x, Holder $holder): \Closure
{
    $ok = is_string($x) && ([$x] = [$holder->value]);
    return function () use ($ok, $x): int {
        if ($ok) {
            '@phan-debug-var $x';
        }
        return (int)$x;
    };
}

// The offset assignment changes $a: is_string($a['k']) is not applied
function offsetAssignment(array $a, Holder $holder): \Closure
{
    $ok = is_string($a['k']) && ($a['k'] = $holder->value);
    return function () use ($ok, $a): int {
        if ($ok) {
            '@phan-debug-var $a';
        }
        return count($a);
    };
}

// A nested closure in a dropped operand assigns its own $x: is_string($x) is applied
function nestedClosureLocal(?string $x, array $list): \Closure
{
    $ok = is_string($x) && array_filter($list, static function (int $i): bool {
        $x = $i;
        return $x > 0;
    }) !== [];
    return fn(): int => $ok ? strlen($x) : 0;
}

// The nested closure captures $x by reference and assigns it: is_string($x) is not applied
function nestedClosureByReference(?string $x): \Closure
{
    $ok = is_string($x) && (static function () use (&$x): bool {
        $x = null;
        return true;
    })();
    return function () use ($ok, $x): int {
        if ($ok) {
            '@phan-debug-var $x';
        }
        return (int)$x;
    };
}

namespace NS6246\Alias;

use function compact as snapshot;

// An imported alias of compact() reads the variables of the scope it is called in: only is_string($s) is applied
function aliasedScopeReadingCall(?string $s): \Closure
{
    $v = 'a';
    $ok = in_array('a', snapshot('v'), true) && is_string($s);
    return fn(): int => $ok ? strlen($s) : 0;
}

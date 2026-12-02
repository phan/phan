<?php
// A variable assigned under some conditions on another variable is defined where those conditions are known to hold.

function use6140(...$args): void {}

function webhook6140(string $event, array $payload): void {
    if ($event === 'push') {
        $branch = $payload['ref'];
        $commit = $payload['after'];
    }
    if ($event === 'pull_request') {
        $action = $payload['action'];
        $branch = $payload['head'];
    }
    if (!in_array($event, ['push', 'pull_request'])) {
        return;
    }
    use6140($branch);  // defined: $event is 'push' or 'pull_request'
    if (!$branch || ($event === 'pull_request' && $action !== 'closed')) {
        return;
    }
    if ($event === 'push' || $action !== 'closed') {
        use6140(1);
    }
    $matched = match (true) {
        $event === 'push' => $branch,
        $action === 'closed' => null,
        default => 'x',
    };
    if ($event === 'push') {
        use6140($commit, $matched);
    }
    use6140($commit);  // should warn: $event may be 'pull_request'
    use6140($action);  // should warn: $event may be 'push'
}

function same_condition6140(int $pull_request_id, bool $enabled, ?string $name, string $kind): void {
    if ($pull_request_id !== 0) {
        $pr_branch = "pr-$pull_request_id";
    }
    if ($enabled) {
        $password = 'x';
    }
    if ($name !== null) {
        $upper = strtoupper($name);
    }
    if ($kind === 'a') {
        $a = 1;
    } elseif ($kind === 'b') {
        $b = 2;
    } else {
        $c = 3;
    }
    foreach ([1, 2] as $i) {
        if ($enabled) {
            use6140($password, $i);
        }
    }
    if ($pull_request_id !== 0) {
        use6140($pr_branch);
    }
    $label = $enabled ? "auth $password" : null;
    if ($name) {
        use6140($upper);
    }
    if ($kind === 'a') {
        use6140($a);
    }
    if ($kind !== 'a' && $kind !== 'b') {
        use6140($c);  // (not proven: the type of $kind can't exclude 'a' and 'b')
    }
    use6140($label);
    if ($kind === 'b') {
        use6140($c);  // should warn
    }
    if ($enabled === false) {
        use6140($password);  // should warn
    }
}

// Negative cases: the narrowing must not be applied when it would be unsound.

function reassigned6140(string $event): void {
    if ($event === 'push') {
        $commit = 'c';
    }
    $event = strtolower($event);
    if ($event === 'push') {
        use6140($commit);  // should warn: $event was reassigned
    }
}

function reassigned_in_branch6140(string $event, bool $flag): void {
    if ($event === 'push') {
        $commit = 'c';
    }
    if ($flag) {
        $event = 'push';
    }
    if ($event === 'push') {
        use6140($commit);  // should warn: $event may have been reassigned
    }
}

class Holder6140 {
    public string $event = '';
    public function getEvent(): string { return $this->event; }

    public function property(): void {
        if ($this->event === 'push') {
            $commit = 'c';
        }
        $this->event = 'push';
        if ($this->event === 'push') {
            use6140($commit);  // should warn: properties are not tracked
        }
    }

    public function call(): void {
        if ($this->getEvent() === 'push') {
            $commit = 'c';
        }
        if ($this->getEvent() === 'push') {
            use6140($commit);  // should warn: the call may return something else
        }
    }
}

function modify6140(string &$s): void { $s = 'push'; }

function by_reference6140(string $event): void {
    if ($event === 'push') {
        $commit = 'c';
    }
    modify6140($event);
    if ($event === 'push') {
        use6140($commit);  // should warn: modified by reference
    }
}

function reference_alias6140(string $event): void {
    $alias = &$event;
    if ($event === 'push') {
        $commit = 'c';
    }
    $alias = 'push';
    if ($event === 'push') {
        use6140($commit);  // should warn: modified through a reference
    }
}

function closure_reference6140(string $event): void {
    if ($event === 'push') {
        $commit = 'c';
    }
    $f = function () use (&$event): void { $event = 'push'; };
    foreach ([1] as $_) {
        $f();
        if ($event === 'push') {
            use6140($commit);  // should warn: the loop may modify $event through the closure
        }
    }
}

function loop6140(string $event, array $items): void {
    if ($event === 'push') {
        $commit = 'c';
    }
    foreach ($items as $item) {
        if ($event === 'push') {
            use6140($commit);  // should warn: a previous iteration may have set $event
        }
        $event = $item;
    }
}

function loop_unset6140(string $event, array $items): void {
    if ($event === 'push') {
        $commit = 'c';
    }
    foreach ($items as $_) {
        if ($event === 'push') {
            use6140($commit);  // should warn: a previous iteration may have unset $commit
        }
        unset($commit);
    }
}

function loop_condition6140(array $items): void {
    $i = 0;
    while ($i < 3) {
        if ($i === 0) {
            $first = 'f';
        }
        $i++;
        if ($i === 0) {
            use6140($first);  // impossible, but not proven by the condition on the old value
        }
        if ($i === 1) {
            use6140($first);  // should warn
        }
    }
}

function wrong_operator6140(?string $a, ?string $b): void {
    if ($a && $b) {
        $both = 1;
    }
    if ($a || $b) {
        $either = 1;
    }
    if ($a) {
        use6140($both);  // should warn: && was not known to hold
    }
    if ($a && $b) {
        use6140($both);
    }
    if ($a) {
        use6140($either);  // defined: `$a || $b` was true
    }
    if ($b === null) {
        use6140($either);  // should warn: $a may be falsey
    }
}

function negated_or6140(?string $a, ?string $b): void {
    if (!($a || $b)) {
        $neither = 1;
    }
    if (!$a && !$b) {
        use6140($neither);  // (not proven: the undefined case is `$a || $b`, which is not recorded)
    }
    if (!$a) {
        use6140($neither);  // should warn: $b may be truthy
    }
}

function non_exhaustive6140(string $kind): void {
    if ($kind === 'a') {
        $value = 1;
    } elseif ($kind === 'b') {
        $value = 2;
    }
    if ($kind === 'a' || $kind === 'b') {
        use6140($value);
    }
    if ($kind !== 'c') {
        use6140($value);  // should warn: $kind may be 'd'
    }
    use6140($value);  // should warn
}

function loose6140(string $kind): void {
    if ($kind == 'a') {
        $value = 1;
    }
    if ($kind === 'a') {
        use6140($value);  // defined: `$kind == 'a'` was true
    }
    if ($kind == 'a') {
        $other = 1;
    } else {
        $other2 = 1;
    }
    if ($kind === '0a') {
        use6140($other2);  // should warn: `$kind == 'a'` being true does not mean that `$kind === 'a'`
    }
}

function assignment_in_condition6140(string $kind): void {
    if (($kind = strtolower($kind)) === 'a') {
        $value = 1;
    }
    if ($kind === 'a') {
        use6140($value);  // still reported: the parameter $kind is assigned, so it is not tracked
    }
    if ($kind === 'a' && ($kind = 'b')) {
        $other = 1;
    }
    if ($kind === 'a') {
        use6140($other);  // should warn: $kind was reassigned in the condition
    }
}

function may_throw6140(): void {}

function try6140(string $kind): void {
    if ($kind === 'a') {
        $value = 1;
    }
    try {
        $kind = 'a';
        may_throw6140();
    } catch (Exception) {
        if ($kind === 'a') {
            use6140($value);  // should warn: $kind may have been set in the try block
        }
    }
    if ($kind === 'a') {
        use6140($value);  // should warn
    }
}

function nested_closure_variables6140(string $kind): void {
    if ($kind === 'a') {
        $value = 1;
    }
    $f = static function (string $kind): void {
        if ($kind === 'a') {
            use6140($value);  // should warn: this is another $value
        }
    };
    $f('a');
}

// Values that change without an assignment of the variable in the function body

function internal_reference6140(string $kind): void {
    if ($kind === 'a') {
        $value = 1;
    }
    settype($kind, 'string');
    if ($kind === 'a') {
        use6140($value);  // should warn: settype() takes $kind by reference
    }
}

function unknown_method6140(string $kind, $object): void {
    if ($kind === 'a') {
        $value = 1;
    }
    $object->unknownMethod($kind);
    if ($kind === 'a') {
        use6140($value);  // should warn: the method may take $kind by reference
    }
}

function reference_parameter6140(string &$kind): void {
    if ($kind === 'a') {
        $value = 1;
    }
    may_throw6140();
    if ($kind === 'a') {
        use6140($value);  // should warn: the caller's variable may be modified by the call
    }
}

function global_variable6140(): void {
    global $kind6140;
    if ($kind6140 === 'a') {
        $value = 1;
    }
    $GLOBALS['kind6140'] = 'a';
    if ($kind6140 === 'a') {
        use6140($value);  // should warn: a global variable
    }
}

function static_variable6140(bool $recurse): void {
    static $kind = null;
    if ($kind === 'a') {
        $value = 1;
    }
    if ($recurse) {
        static_variable6140(false);
    }
    if ($kind === 'a') {
        use6140($value);  // should warn: the recursive call may modify the static variable
    }
}

function foreach_reference6140(array $kinds): void {
    foreach ($kinds as &$kind) {
    }
    if ($kind === 'a') {
        $value = 1;
    }
    $kinds[0] = 'a';
    if ($kind === 'a') {
        use6140($value);  // should warn: $kind refers to an element of $kinds
    }
}

function list_reference6140(array $kinds): void {
    [&$kind] = $kinds;
    if ($kind === 'a') {
        $value = 1;
    }
    $kinds[0] = 'a';
    if ($kind === 'a') {
        use6140($value);  // should warn: $kind refers to an element of $kinds
    }
}

function closure_body_reference6140(string $kind): void {
    $f = function () use (&$kind): void {
        if ($kind === 'a') {
            $value = 1;
        }
        may_throw6140();
        if ($kind === 'a') {
            use6140($value);  // should warn: $kind is a reference to a variable of the function
        }
    };
    $f();
}

function variable_variable6140(string $kind, string $name): void {
    if ($kind === 'a') {
        $value = 1;
    }
    $$name = 'a';
    if ($kind === 'a') {
        use6140($value);  // should warn
    }
}

function extract6140(string $kind, array $vars): void {
    if ($kind === 'a') {
        $value = 1;
    }
    extract($vars);
    if ($kind === 'a') {
        use6140($value);  // should warn
    }
}

function eval6140(string $kind): void {
    if ($kind === 'a') {
        $value = 1;
    }
    eval('$kind = "a";');
    if ($kind === 'a') {
        use6140($value);  // should warn
    }
}

function include6140(string $kind, string $path): void {
    if ($kind === 'a') {
        $value = 1;
    }
    include $path;
    if ($kind === 'a') {
        use6140($value);  // should warn
    }
}

function goto6140(string $kind): void {
    if ($kind === 'a') {
        $value = 1;
    }
    again:
    if ($kind === 'a') {
        use6140($value);  // should warn: a backward goto is a loop
    }
    if ($kind !== 'a') {
        $kind = 'a';
        goto again;
    }
}

function &reference_generator6140(string $kind): Generator {
    if ($kind === 'a') {
        $value = 1;
    }
    yield $kind;
    if ($kind === 'a') {
        use6140($value);  // should warn: the consumer may have modified $kind through the reference
    }
}

function finally6140(string $kind): void {
    if ($kind === 'a') {
        $value = 1;
    }
    try {
        $kind = 'a';
        may_throw6140();
    } finally {
        if ($kind === 'a') {
            use6140($value);  // should warn
        }
    }
}

function side_effect_in_condition6140(string $kind): void {
    if ($kind === 'a') {
        $value = 1;
    }
    if ($kind !== 'a' && settype($kind, 'string')) {
        return;
    }
    if ($kind === 'a') {
        use6140($value);  // should warn: settype() may have modified $kind
    }
}

class Methods6140 {
    public function plain(string $kind): void {}
    public function byReference(string &$kind): void { $kind = 'a'; }
    public function __call(string $name, array $args): void {}
    public static function staticPlain(string $kind): void {}

    public function passedToMethods(string $kind): void {
        if ($kind === 'a') {
            $value = 1;
        }
        $this->plain($kind);
        self::staticPlain($kind);
        if ($kind === 'a') {
            use6140($value);  // still reported: a subclass may override these methods with a reference parameter
        }
    }

    public function passedByReference(string $kind): void {
        if ($kind === 'a') {
            $value = 1;
        }
        $this->byReference($kind);
        if ($kind === 'a') {
            use6140($value);  // should warn
        }
    }

    public function passedToMagicMethod(string $kind): void {
        if ($kind === 'a') {
            $value = 1;
        }
        $this->undeclared($kind);
        if ($kind === 'a') {
            use6140($value);  // should warn: __call() is not the method that is called
        }
    }
}

class PrivateMethods6140 {
    private function plain(string $kind): void {}
    final public function finalPlain(string $kind): void {}
    private static function staticPlain(string $kind): void {}

    public function passedToMethods(string $kind): void {
        if ($kind === 'a') {
            $value = 1;
        }
        $this->plain($kind);
        $this->finalPlain($kind);
        self::staticPlain($kind);
        if ($kind === 'a') {
            use6140($value);  // still reported: only internal functions are known not to take $kind by reference
        }
    }

    public static function lateStaticBinding(string $kind): void {
        if ($kind === 'a') {
            $value = 1;
        }
        static::staticPlain($kind);
        if ($kind === 'a') {
            use6140($value);  // should warn: static:: may call a method of a subclass that takes $kind by reference
        }
    }
}

// Only parameters that are never modified and local variables assigned once, before any use, are tracked.

function local_assigned_once6140(array $payload): void {
    $kind = (string)$payload['kind'];
    if ($kind === 'a') {
        $value = 1;
    }
    if ($kind === 'a') {
        use6140($value);  // defined
    }
}

function local_assigned_twice6140(array $payload): void {
    $kind = (string)$payload['kind'];
    if ($kind === 'a') {
        $value = 1;
    }
    $kind = strtolower($kind);
    if ($kind === 'a') {
        use6140($value);  // should warn
    }
}

function local_assigned_in_branch6140(array $payload, bool $flag): void {
    if ($flag) {
        $kind = 'a';
    } else {
        $kind = 'b';
    }
    if ($kind === 'a') {
        $value = 1;
    }
    if ($kind === 'a') {
        use6140($value);  // still reported: $kind is not assigned by a statement of the function body itself
    }
}

function increment6140(int $x): void {
    if (in_array($x, [1, 2])) {
        $value = 10;
    }
    $x++;
    if ($x === 1) {
        use6140($value);  // should warn
    }
}

function pre_increment_float6140(float $n): void {
    ++$n;
    if ($n) {
        $x = 1;
    }
    ++$n;
    if ($n === 1.0) {
        use6140($x);  // should warn
    }
}

function passed_to_closure6140(string $kind, Closure $f): void {
    if ($kind === 'a') {
        $value = 1;
    }
    $f($kind);
    if ($kind === 'a') {
        use6140($value);  // should warn: the closure may take $kind by reference
    }
}

// The condition of a boolean variable (`$ok = $v instanceof Foo`) still narrows as before

class Foo6140 {}
function take_foo6140(Foo6140 $f): void {}
function work6140(): void {}

function boolean_after_try6140(?Foo6140 $v): void {
    $ok = $v instanceof Foo6140;
    try {
        work6140();
    } catch (Exception) {
    }
    if ($ok) {
        take_foo6140($v);
    }
}

function boolean_after_loop6140(?Foo6140 $x, bool $stop): void {
    $ok = $x instanceof Foo6140;
    if ($stop) {
        foreach ([1] as $_) {
            $ok = false;
        }
        return;
    }
    if ($ok) {
        take_foo6140($x);
    }
}

$v6140 = rand(0, 1) ? new Foo6140() : null;
$ok6140 = $v6140 instanceof Foo6140;
if ($ok6140) {
    echo 'yes';
}
if ($ok6140) {
    take_foo6140($v6140);
}

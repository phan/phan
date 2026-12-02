<?php
// Regression tests: what a merge that adds an "unassigned" alternative must forget, parameters passed by reference,
// `namespace\false`, and the lookups of the scan of a function, which must not emit issues.

function catch_only6145(bool $flag): void {
    try {
        echo 1;
    } catch (Exception $e) {
        if ($flag) {
            $v = 1;
        }
    }
    if ($flag) {
        echo $v;  // should warn: the try may complete without running the catch
    }
}

function reference_parameter_assigned_once6145(string &$kind, string $initial, callable $cb): void {
    $kind = $initial;
    if ($kind === 'a') {
        $v = 1;
    }
    $cb();
    if ($kind === 'a') {
        echo $v;  // should warn: $kind is a parameter passed by reference (the callback may modify it)
    }
}

function variadic_parameter_assigned6145(string ...$kinds): void {
    $kinds = ['a'];
    if ($kinds === ['a']) {
        $v = 1;
    }
    if ($kinds) {
        echo $v;  // should warn
    }
}

function namespace_false6145(string|bool $kind): void {
    if ($kind === namespace\false) {
        $value = 1;
    }
    if ($kind === false) {
        echo $value;  // should warn: namespace\false is not false
    }
}

// Unknown functions, classes, methods and constants in a function: the issues are the same as without the tracking.

function undeclared_in_version_guard6145(bool $flag): void {
    if ($flag) {
        echo 1;
    }
    if (PHP_VERSION_ID < 70000) {
        missing6145($flag);
        MissingClass6145::method($flag);
        $flag->missingMethod($flag);
        new MissingClass6145($flag);
        echo MISSING_CONSTANT_6145;
    }
}

function undeclared_lookups6145(bool $flag, object $o): void {
    if ($flag) {
        $v = 1;
    }
    missing6145($flag);
    MissingClass6145::method($flag);
    $o->missingMethod($flag);
    if ($flag) {
        echo $v;  // should warn: the calls may take $flag by reference
    }
}

class Known6145 {
    public function run(bool $flag): void {
        if ($flag) {
            $v = 1;
        }
        self::missingStatic($flag);
        parent::missingParent($flag);
        $this->missing($flag);
        if ($flag) {
            echo $v;  // should warn
        }
    }
}

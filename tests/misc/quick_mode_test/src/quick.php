<?php
/**
 * A variable that a loop changes: the types of the variable in the function are inferred from the node of the function,
 * which quick mode doesn't keep, for the else branch of `if ($is_first)` (where `$is_first` is `true` before the loop).
 * @param list<int> $values
 */
function quick_mode_bounds(array $values): ?int
{
    $min = null;
    $is_first = true;
    foreach ($values as $value) {
        if ($is_first) {
            $min = $value;
            $is_first = false;
        } else {
            $min = \min($min, $value);
        }
    }
    if ($is_first) {
        return null;
    }
    return $min;
}

/**
 * Plugins that analyze the nodes of functions can't report issues in quick mode,
 * and their suppressions are not unused.
 * @suppress PhanPluginNeverReturnFunction
 */
function quick_mode_throws(): void
{
    throw new RuntimeException('x');
}

/**
 * Still reported: a suppression of an issue that quick mode would emit.
 * @suppress PhanTypeMismatchReturn
 */
function quick_mode_unused_suppression(): int
{
    return 1;
}

/** Still reported: an error-prone truthy check */
function quick_mode_truthy(int|string|null $value): void
{
    if ($value) {
        echo "truthy\n";
    }
}

/** Not reported: $x is defined where $flag is true (this needs the node of the function, which --quick doesn't keep) */
function quick_mode_correlated_definedness(bool $flag): void
{
    if ($flag) {
        $x = 1;
    }
    if ($flag) {
        echo $x;
    }
    $f = function (string $kind): void {
        if ($kind === 'a') {
            $y = 1;
        }
        if ($kind === 'a') {
            echo $y;
        }
        echo $y;  // reported
    };
    $f('a');
}

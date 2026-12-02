<?php
// A variable that is possibly undefined is reported once, at the first read: in the code that `in_array($var, $array)` guards,
// it is defined, whether or not the type of the elements of $array is known.
// (Before, it was reported again at each read below when the elements were of an unknown type, e.g. from a property declared as `array`)
namespace NS6137;

/** @param list<string> $haystack */
function typedHaystack(array $sorts, array $haystack): void {
    foreach ($sorts as $sort) {
        $pos = strrpos($sort, '_');
        if ($pos !== false) {
            $name = substr($sort, 0, $pos);
        }
        if ($pos === false) {
            return;
        } elseif (!in_array($name, $haystack)) {  // reported
            return;
        } else {
            echo $name;
        }
    }
}

/** @param list<mixed> $haystack */
function mixedHaystack(array $sorts, array $haystack): void {
    foreach ($sorts as $sort) {
        $pos = strrpos($sort, '_');
        if ($pos !== false) {
            $name = substr($sort, 0, $pos);
        }
        if ($pos === false) {
            return;
        } elseif (!in_array($name, $haystack)) {  // reported
            return;
        } else {
            echo $name;  // not reported again
        }
    }
}

function untypedHaystack(array $sorts, $haystack): void {
    foreach ($sorts as $sort) {
        if (rand(0, 1)) {
            $name = $sort;
        }
        if (in_array($name, $haystack)) {  // reported
            echo $name;  // not reported again
        }
        echo $name;  // reported: not guarded by in_array()
    }
}

<?php
namespace NS;
if (defined('unknown_constant') &&
    unknown_constant &&
    (unknown_constant)->prop &&  // not reported: since PHP 8.1, a constant can be an object
    UNKNOWN_CONSTANT) {
    echo unknown_constant;  // does not warn
} else {
    echo "unknown constant is ", unknown_constant, "\n";
}
echo "unknown constant is ", unknown_constant, "\n";

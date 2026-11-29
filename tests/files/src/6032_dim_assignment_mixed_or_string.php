<?php
// A value that may be mixed (and so may be an array) is not reported for a string key,
// even if it may also be a string. A value that is only a string is still reported.
class Sections6032 {
    public array $sections = [];

    public function setUp(): void {
        $this->sections['product-table']['properties']['data-quote-group'] = 'required';
    }

    public function walk(): void {
        foreach ($this->sections as $element) {
            if (isset($element['elements'])) {
                $this->children($element['elements']);
            }
        }
    }

    public function children($children): void {
        foreach ($children as $child) {
            if (isset($child['is_empty']) && $child['is_empty'] === true) {
                continue;
            }
            $child['content'] ??= '';  // no warning
        }
    }
}

/** @param mixed|string $m */
function mixedOrString6032($m, string $s, ?string $n): void {
    $m['k'] = 'x';  // no warning
    $s['k'] ??= '';  // should warn
    $n['k'] = 'x';  // should warn
    $t = 'abc';
    $t['k'] = 'x';  // should warn
}

/**
 * @param mixed|string $m
 * @param ?mixed|string $nm
 * @param ?mixed|string $nm2
 */
function appendMixedOrString6032($m, $nm, $nm2, string $s): void {
    $m[] = 'x';  // no warning
    $nm['k'] = 'x';  // should warn: the mixed part is nullable, so the string part is checked
    $nm2[] = 'x';  // should warn
    $s[] = 'x';  // should warn
}

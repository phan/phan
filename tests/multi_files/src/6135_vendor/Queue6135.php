<?php
// A generic class without a constructor in exclude_analysis_directory_list (its issues are not reported):
// PhanGenericConstructorTypes is not reported at the `new` in the analyzed files 6135_a.php and 6135_b.php either, in both orders of analysis.
/**
 * @template T
 */
class Queue6135 {
    public function insert(mixed $value): void {}
}

/**
 * @template T
 */
class Sized6135 {
    // (Not reported here, either: this file is excluded from analysis)
    public function __construct(int $size = 0) {}
}

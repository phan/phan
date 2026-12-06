<?php
// A generic class without a constructor in the analyzed code: PhanGenericConstructorTypes is reported at each `new`
// in 6135_a.php and 6135_b.php, in both orders of analysis (unlike Queue6135, which is in exclude_analysis_directory_list).
/**
 * @template T
 */
class Local6135 {
    public function insert(mixed $value): void {}
}

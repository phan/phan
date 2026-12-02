<?php
// A generic class without a constructor in exclude_analysis_directory_list (its issues are not reported):
// PhanGenericConstructorTypes is reported at each `new` in the analyzed files 6135_a.php and 6135_b.php, in both orders of analysis.
/**
 * @template T
 */
class Queue6135 {
    public function insert(mixed $value): void {}
}

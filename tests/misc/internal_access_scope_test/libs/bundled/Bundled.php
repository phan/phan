<?php
namespace Bundled;

// Code in a directory of `exclude_analysis_directory_list` that is not the vendor directory
// is code of somebody else: this is another package than the project.
// (Its root namespace is another one than the project's: within the same root namespace, `@internal` elements can be used.)
class Bundled {
    /** @internal */
    public static function inner(): int {
        return 6;
    }
}

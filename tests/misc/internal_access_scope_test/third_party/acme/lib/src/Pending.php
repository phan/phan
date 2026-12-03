<?php
namespace Acme\Lib\Arch;

/**
 * An internal class of a package with `@mixin` of a class of the project and of a class of another package.
 * @internal
 * @mixin \App\Expect
 * @mixin \Acme\Lib\Extra\Matcher
 */
class Pending {
    public function own(): int {
        return 3;
    }

    /** @param list<mixed> $args */
    public function __call(string $name, array $args): mixed {
        return null;
    }

    public function __get(string $name): mixed {
        return null;
    }
}

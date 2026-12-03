<?php
// The members that an (at)internal class has through `@mixin` are internal only if they are (at)internal themselves,
// and they are internal to the namespace of the mixin (internal_access_scope 'namespace').

namespace NS6177\Expect {
    class Expectation {
        /** @var int */
        public $value = 1;

        public function toHave(): int {
            return 1;
        }

        /** @internal */
        public function innerExpect(): int {
            return 2;
        }
    }

    /** @internal */
    class Secret {
        public function reveal(): int {
            return 3;
        }
    }

    function sameNamespaceAsMixin(\NS6177\Arch\Pending $pending): int {
        return $pending->toHave() + $pending->value + $pending->innerExpect() + $pending->reveal();  // not reported
    }
}

namespace NS6177\Arch {
    /**
     * @internal
     * @mixin \NS6177\Expect\Expectation
     * @mixin \NS6177\Expect\Secret
     */
    class Pending {
        public function own(): int {
            return 4;
        }

        /** @param list<mixed> $args */
        public function __call(string $name, array $args): mixed {
            return null;
        }

        public function __get(string $name): mixed {
            return null;
        }
    }
}

namespace NS6177\Other {
    use NS6177\Arch\Pending;

    function otherNamespace(Pending $pending): int {
        return $pending->toHave() + $pending->value  // not reported
            + $pending->innerExpect()  // reported
            + $pending->reveal()  // not reported: the method of an internal mixin class is not internal itself
            + $pending->own();  // reported
    }

    function create(): Pending {
        return new Pending();  // reported
    }

    class ExtendsPending extends Pending {  // reported
    }
}

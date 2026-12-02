<?php
// `ClassName::$prop` has the same type inferred in the scope as `self::$prop` (after assignments, by-reference arguments and conditions):
// the key is the property that is declared, so `self::`, the class name, a `use` alias and a subclass that inherits it share it.
namespace NS6143 {
    function takesArray(array $a): int { return count($a); }
    function mayReset(): void { Reg::$items = null; }

    class Reg {
        public static ?Reg $instance = null;
        public static ?array $items = null;
        public function run(): void {}

        public static function singleton(): Reg {
            if (Reg::$instance === null) {
                Reg::$instance = new Reg();
            }
            return Reg::$instance;
        }
        public static function mixed(): Reg {
            if (self::$instance === null) {
                Reg::$instance = new Reg();
            }
            return self::$instance;
        }
        public static function reset(): void { self::$items = null; }
        public static function afterResetByClassName(): int {
            Reg::$items = [];
            Reg::reset();
            // Not reported, the same as after `self::$items = []; self::reset();`: the type recorded for reset() is added (`array{}|null`)
            return takesArray(Reg::$items);
        }
    }
    class Other {
        public static ?array $items = null;
    }
    class Child extends Reg {}
    class Redeclares extends Reg {
        public static ?array $items = null;
    }

    function assign(): int {
        Reg::$items = [];
        return takesArray(Reg::$items);
    }
    function narrowed(): int {
        if (!Reg::$items) {
            return 0;
        }
        return takesArray(Reg::$items);
    }
    function narrowedNotNull(): void {
        if (Reg::$instance !== null) {
            Reg::$instance->run();
        }
        if (isset(Reg::$items)) {
            takesArray(Reg::$items);
        }
        if (is_array(Reg::$items)) {
            takesArray(Reg::$items);
        }
        if (Reg::$instance instanceof Reg) {
            Reg::$instance->run();
        }
    }
    function byReference(string $s): int {
        preg_match('/x/', $s, Reg::$items);
        return takesArray(Reg::$items);
    }
    function dimWrite(): int {
        Reg::$items['a'] = 1;
        return takesArray(Reg::$items);
    }
    function destructuring(): int {
        [Reg::$items] = [[1]];
        return takesArray(Reg::$items);
    }
    function inheritedThroughSubclass(): int {
        Child::$items = [];
        return takesArray(Reg::$items);  // the same property
    }

    // Negative cases
    function assignedNull(): int {
        Reg::$items = [];
        Reg::$items = null;
        return takesArray(Reg::$items);  // reported
    }
    function onlyInBranch(bool $c): int {
        if ($c) {
            Reg::$items = [];
        }
        // Not reported, the same as for `self::$items`: the type of the branch is added to the declared type (`array{}|?array`)
        return takesArray(Reg::$items);
    }
    function inLoop(array $values): int {
        foreach ($values as $_) {
            takesArray(Reg::$items);  // reported: assigned after it
            Reg::$items = [];
        }
        return 0;
    }
    function afterCall(): int {
        Reg::$items = [];
        mayReset();
        return takesArray(Reg::$items);  // reported: a call of a function that is not internal may assign it
    }
    function otherClass(): int {
        Reg::$items = [];
        return takesArray(Other::$items);  // reported: another property
    }
    function redeclared(): int {
        Reg::$items = [];
        return takesArray(Redeclares::$items);  // reported: another property
    }
    function dynamicClass(string $class): int {
        Reg::$items = [];
        $class::$items = null;
        return takesArray(Reg::$items);  // reported: $class may be Reg
    }
}

namespace NS6143\Aliased {
    use NS6143\Reg as Registry;
    use function NS6143\takesArray;

    function viaAlias(): int {
        Registry::$items = [];
        return takesArray(\NS6143\Reg::$items);
    }
}

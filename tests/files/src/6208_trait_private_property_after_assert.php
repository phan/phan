<?php

namespace NS6208;

class Base {
    /** @var ?object */
    private $helper;
}

trait DeclaresHelper {
    /** @var ?object */
    private $helper;

    private function read(): ?object {
        assert($this instanceof Base);
        // The trait's own private property is accessed here, not Base's
        return $this->helper;
    }

    private function write(object $o): bool {
        assert($this instanceof Base);
        $this->helper = $o;
        $this->helper ??= $o;
        return isset($this->helper);
    }
}

trait DoesNotDeclareHelper {
    private function read2(): ?object {
        assert($this instanceof Base);
        return $this->helper;  // should warn: Base->helper is private
    }

    private function write2(object $o): void {
        assert($this instanceof Base);
        $this->helper = $o;  // should warn: Base->helper is private
    }
}

class Child extends Base {
    use DeclaresHelper;
    use DoesNotDeclareHelper;
}

class Unrelated {
    private function read3(): ?object {
        assert($this instanceof Base);
        return $this->helper;  // should warn: Base->helper is private
    }
}

// Narrowed to one of two classes that each have a private property of that name
class OtherBase {
    /** @var ?object */
    private $helper;
}
trait UsedByBoth {
    /** @var ?object */
    private $helper;

    private function set(object $o): ?object {
        assert($this instanceof Base || $this instanceof OtherBase);
        $this->helper = $o;
        return $this->helper;
    }
}
class UsesBase extends Base {
    use UsedByBoth;
}
class UsesOtherBase extends OtherBase {
    use UsedByBoth;
}

// The private property of the class in scope is the one that is written, whatever the other classes declare
class ReadonlyBase {
    public function __construct(private readonly object $helper) {
    }
}
trait UsedWithReadonlyBase {
    private ?object $helper = null;

    private function set(object $o): void {
        assert($this instanceof ReadonlyBase);
        $this->helper = $o;
    }
}
class UsesReadonlyBase extends ReadonlyBase {
    use UsedWithReadonlyBase;
}

class IntBase {
    private int $helper = 0;
}
class PublicInt {
    public int $helper = 0;
}
class OwnPrivateObject extends IntBase {
    private object $helper;

    public function set(object $o): void {
        assert($this instanceof IntBase || $this instanceof PublicInt);
        $this->helper = $o;
    }
}

// The private property comes from a trait that the class or trait in scope uses
trait HasPrivateHelper {
    /** @var ?object */
    private $helper;
}
class UsesTraitInClass extends Base {
    use HasPrivateHelper;

    public function set(object $o): ?object {
        assert($this instanceof Base);
        $this->helper = $o;
        return $this->helper;
    }
}
trait UsesTraitInTrait {
    use HasPrivateHelper;

    private function get(): ?object {
        assert($this instanceof Base);
        return $this->helper;
    }
}
class UsesOuterTrait extends Base {
    use UsesTraitInTrait;
}

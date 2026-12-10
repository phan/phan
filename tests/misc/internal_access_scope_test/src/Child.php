<?php
namespace App;

// A class of the project that extends a class of another package.
class Child extends \Acme\Lib\Base {
}

/**
 * An internal class of the project that extends a class of another package.
 * @internal
 */
class InternalChild extends \Acme\Lib\Base {
}

// The internal method of the other package is not a part of the project, also not in the namespace of the class that inherits it: reported.
function sameNamespace(Child $child): int {
    return $child->innerOfBase();
}

// A class of the project that uses a trait of another package.
class WithParts {
    use \Acme\Lib\Parts {
        innerPart as public exposedPart;
    }
}

// The internal members of the trait are not a part of the project either: reported.
function traitMembers(WithParts $object): int {
    return $object->part + $object->exposedPart();
}

// The same in a class that inherits the method, like `$this->addToAssertionCount()` in a PHPUnit test: reported.
class ChildTest extends Child {
    public function testInner(): int {
        return $this->innerOfBase();
    }
}

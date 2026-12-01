<?php
// Assignments to a property through a parameter passed by reference (PhanTypeMismatchPropertyByRef):
// a condition narrowing the parameter assigns nothing, an incompatible assignment is reported once per call,
// and nothing more is reported when the call already reports that the parameter's type is incompatible with the property.
namespace NS6085;

class Tree {
    /** @var object */
    public $top;

    public function __construct(array $tree) {
        $this->top = new \stdClass();
        self::check($this->top);     // reported by the call (PhanTypeMismatchArgumentPropertyReferenceReal), only once
        $this->narrowOnly($this->top);  // nothing is assigned
        $this->assignMany($this->top);  // should warn once, for the first incompatible assignment
        $this->assignDim($this->top);   // should warn once, showing the assigned offset
        echo count($tree);
    }

    public static function check(array &$element): void {
        if (empty($element['children'])) {
            return;
        }
        $element['children'] = [];
    }

    /** @param mixed &$element */
    public function narrowOnly(&$element): void {
        if (!is_object($element) || empty($element->children)) {
            return;
        }
        echo \count((array)$element->children);
    }

    /** @param mixed &$element */
    public function assignMany(&$element): void {
        if (rand()) {
            $element = 'first';
        } else {
            $element = 2;
        }
        $element = [3];
    }

    /** @param mixed &$element */
    public function assignDim(&$element): void {
        if (!is_array($element)) {
            $element = [];
        }
        $element['children'] = [];
    }
}

class Compatible {
    /** @var string */
    public $name = '';

    public function run(): void {
        $this->setName($this->name);  // compatible assignment: nothing to report
        $this->setWrong($this->name);  // should warn: an int is assigned
    }

    /** @param string &$name */
    public function setName(&$name): void {
        if ($name === '') {
            $name = 'default';
        }
    }

    public function setWrong(&$name): void {
        $name = 42;
    }
}

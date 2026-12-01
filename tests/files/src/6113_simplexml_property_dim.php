<?php
// Reading a child element as a property or an offset of a SimpleXMLElement has an unknown type (no false positives).
class Other6113 {
    public function t(SimpleXMLElement $x): string {
        $b = $x->child;
        '@phan-debug-var $b';
        $c = $x[0];
        '@phan-debug-var $c';
        return $x->child->getName() . $x[0]->getName() . $x?->child?->getName();
    }
}
class Element6113 extends SimpleXMLElement {
    public function u(SimpleXMLElement $other): string {
        return $other->child->getName() . $this->child->getName() . $this[0]->getName();
    }
}

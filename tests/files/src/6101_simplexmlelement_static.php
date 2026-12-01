<?php
// SimpleXMLElement methods return an instance of the class of the object they are called on.
class Element6101 extends \SimpleXMLElement {
    public function asArray(): array {
        $result = [];
        foreach ($this->children() as $name => $child) {
            $result[$name] = $child->asArray();
        }
        foreach ($this as $child) {
            $child->asArray();
        }
        $this->addChild('x')->asArray();
        $this->attributes()?->asArray();
        foreach ($this->xpath('//a') ?: [] as $n) {
            $n->asArray();
        }
        $this->getChildren()?->asArray();
        $this->children()->nope();  // still reported
        return $result;
    }
}
function test6101(SimpleXMLElement $x): void {
    $c = $x->children();
    '@phan-debug-var $c';
    $c->asArray();  // still reported: a plain SimpleXMLElement
}

<?php

class A347 {
}

class B347 {
}

class Holder347 {
    // No declared type: the types below are only what was inferred from the default and from other assignments.
    private $items = [];
    private $item;
    private static $shared = 0;
    public $count = 0;

    /** @var ?A347 */
    private $documented;
    private ?A347 $typed = null;

    public function add($more): void {
        if (!is_array($more)) {
            $more = [$more];
        }
        // Not reported: the default value [] does not make this property an empty array.
        $this->items = array_merge($this->items, $more);
    }

    public function load(int $kind): void {
        switch ($kind) {
            case 1:
                $this->item = rand(0, 1) ? new A347() : null;
                break;
            case 2:
                // Not reported: the assignment in the other case is not a declaration.
                $this->item = rand(0, 1) ? new B347() : null;
                break;
        }
        // Not reported: static property, compound assignment.
        self::$shared = rand(0, 1) ? 'x' : 2.5;
        $this->count += rand(0, 1) ? 1 : 1.5;
    }

    public function declared(): void {
        // Still reported: the property has a documented or a real type.
        $this->documented = rand(0, 1) ? new B347() : null;
        $this->typed = rand(0, 1) ? new B347() : null;
    }

    public function read(): array {
        return [$this->items, $this->item, self::$shared, $this->count, $this->documented, $this->typed];
    }
}

function test347(Holder347 $h, stdClass $d): void {
    // Not reported: another receiver, and a dynamic property.
    $h->count = rand(0, 1) ? 'x' : 2;
    $d->value = 1;
    $d->value = rand(0, 1) ? 'x' : null;
    $h->add(1);
    $h->load(1);
    $h->declared();
    var_export([$h->read(), $d->value]);
}
test347(new Holder347(), new stdClass());

<?php
declare(strict_types=1);
// The value assigned to a property with hooks (or to a virtual property) is not used as the type of the property
// in the rest of the function: a set hook can store something else, and a get hook can return something else.
// The declared type is used, for `$this->prop` and for `$obj->prop`. In a hook of the property, `$this->prop` is the backing value.
namespace NS6139Hooks;

class Input {}
class Stored { public function stored(): void {} }

class Hooked {
    public Input|Stored $value {
        set(Input|Stored $value) {
            $this->value = $value instanceof Input ? new Stored() : $value;
            $this->value->stored();  // the backing value: a Stored
        }
    }
    public string $name {
        get => strtoupper($this->name);
    }
    public int $virtual {
        get => 42;
        set(int $v) {}
    }
    public function setOwn(): void {
        $this->value = new Input();
        takesStored($this->value);  // not reported: the type is Input|Stored (declared), not Input (the set hook stores a Stored)
    }
}

function takesStored(Stored $s): void {}
function takesLiteral(string $s): void {}

function viaVariable(Hooked $h): void {
    $h->value = new Input();
    takesStored($h->value);  // not reported: the type is Input|Stored (declared), not Input
    $h->name = 'x';
    takesLiteral($h->name);
    $h->virtual = 1;
    echo $h->virtual;
}

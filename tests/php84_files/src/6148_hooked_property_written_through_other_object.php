<?php
namespace NS6148;

class Input {}
class Stored {}
function takesStored(Stored $s): void {}
function takesInput(Input $i): void {}

class E {
    // Inside its own hook, `$this->prop = ...` writes the backing value: that is the value that is stored
    public Stored|Input $prop {
        set(Stored|Input $v) {
            $this->prop = new Stored();
            takesStored($this->prop);  // not reported
        }
    }
    // Another object of the class: the assignment calls the set hook, which may store another value
    public Stored|Input $q {
        set(Stored|Input $v) {
            $other = new E();
            $other->q = new Input();
            takesInput($other->q);  // not reported: the declared type Stored|Input
            $this->q = new Stored();
        }
    }
}

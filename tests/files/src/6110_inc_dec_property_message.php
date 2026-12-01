<?php
// Issue messages show `++$this->prop` and `$this->prop--` as written.
class Counter6110 {
    /** @var positive-int */
    public $count = 1;
    /** @var negative-int */
    public $neg = -1;
    public function f(): void {
        --$this->count;
        $this->neg++;
    }
}

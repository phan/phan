<?php

namespace App\Models;

use App\Concerns\HasNativeTally;

/**
 * A model whose doc comment declares properties that are also native properties (of a parent class, a trait, or the class itself)
 *
 * @property int $count
 * @property int $visible
 * @property int $own
 * @property int $tally
 * @property int $votes
 */
class Counter extends CounterBase
{
    use HasNativeTally;

    private int $own = 0;

    public function writeInside(): void
    {
        // Native properties that are accessible here: PHP writes them (a TypeError), still reported
        $this->count = 'bad';
        $this->visible = 'bad';
        $this->own = 'bad';
        $this->tally = 'bad';
        // An attribute: Model::__set() converts it, not reported
        $this->votes = '3';
    }
}

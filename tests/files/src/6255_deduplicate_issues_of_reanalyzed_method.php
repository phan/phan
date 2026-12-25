<?php

class C6255 {
    public $p = [ 'a' => 1 ];

    public function show( $unusedArgToForceReanalysis ) {
        echo strlen( $this->p );
    }

    public function add() {
        $this->p['b'] = 'x';
    }
}

$c = new C6255;
$c->show( 1 );

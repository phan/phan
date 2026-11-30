<?php

class Schema6039 {
    /** @param array<int,\Stringable>|\Closure $c */
    public function components(array|\Closure $c): static { var_dump($c); return $this; }
    /** @param array<int,\Stringable>|callable $c */
    public function comp2($c): static { var_dump($c); return $this; }
}
function v6039(): \Countable { return new ArrayObject(); }
function s6039(): \Stringable { throw new Exception(); }
// A Closure-only parameter does not accept array callables, so these are only type mismatches
(new Schema6039)->components([s6039(), s6039(), v6039()]);
(new Schema6039)->components([s6039(), v6039()]);
// A callable parameter is still checked as a callable array
(new Schema6039)->comp2([s6039(), s6039(), v6039()]);

class FormView6039 {
    public $vars = ['value' => null, 'attr' => []];
    /** @var array{value:null} */
    public $doc = ['value' => null];
    public array $typed = ['value' => null];
    public $count = ['n' => 1];
    // Phan sees every write to a private property, so its default is still a closed shape
    private $priv = ['value' => null];
    public function readPrivate(): void {
        echo $this->priv['data'];  // should warn
    }
}

function f6039(FormView6039 $a): void {
    $p = $a->vars['data'];
    echo $p->x;
    $n = $a->count['n'];
    '@phan-debug-var $n';
    var_dump($n);
    echo $a->typed['data'];
    echo $a->doc['data'];  // should warn: the (at)var describes a closed shape
    echo strlen($a->count['n']);  // should warn: the type of the known field is kept
}

<?php
function call6195($c) {
    $r = $c();
    '@phan-debug-var $r';
    return $r;
}
trait T6195 {
    public function listOfInt() {
        return call6195(/** @return list<int> */ function (): array { return [1]; });
    }
    public function shape() {
        return call6195(/** @return array{a:int} */ function (): array { return ['a' => 1]; });
    }
    public function listOfSelf() {
        return call6195(/** @return list<self> */ function (): array { return [$this]; });
    }
}
class C6195 { use T6195; }

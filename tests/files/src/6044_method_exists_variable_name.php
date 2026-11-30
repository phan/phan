<?php
interface Checker6044 {}
class Names6044 { const M = 'viaConstant'; }

function checkIt6044(Checker6044 $c): void {
    $m = 'checkScope';
    if (!method_exists($c, $m)) {
        return;
    }
    $c->$m();
    $c->checkScope();
}

function checkConst6044(Checker6044 $c): void {
    if (method_exists($c, Names6044::M)) {
        $c->viaConstant();
    }
}

// Still warns: the name is not a single literal
function checkMulti6044(Checker6044 $c, bool $b): void {
    $m = $b ? 'one' : 'two';
    if (method_exists($c, $m)) {
        $c->one();
    }
}

function checkUnknown6044(Checker6044 $c, string $m): void {
    if (method_exists($c, $m)) {
        $c->other();
    }
}

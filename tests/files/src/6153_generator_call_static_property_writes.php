<?php
namespace NS6153;

function takesArray(array $a): void {}

class Registry {
    public static ?array $items = null;
}

// Calling a generator function only creates the generator: its body (which assigns Registry::$items) runs later
function resetLater(): \Generator {
    Registry::$items = null;
    yield 1;
}
function resetNow(): void {
    Registry::$items = null;
}

function createGenerator(): void {
    Registry::$items = [];
    $g = resetLater();
    takesArray(Registry::$items);  // not reported
    foreach ($g as $_) {
    }
}

function callFunction(): void {
    Registry::$items = [];
    resetNow();
    takesArray(Registry::$items);  // reported: the function assigns null
}

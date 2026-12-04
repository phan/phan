<?php
namespace NS6193;

class Node6193 {
    public function render(): string { return ''; }
}

function register(callable $cb): void { $cb('a'); }

function appendInClosure(): string {
    $captured = [];
    register(function (string $cmd) use (&$captured): void {
        $captured[] = $cmd;
    });
    '@phan-debug-var $captured';
    return $captured[0];
}

function objectInClosure(): string {
    $node = null;
    $f = function () use (&$node): void {
        $node = new Node6193();
    };
    $f();
    '@phan-debug-var $node';
    return $node->render();
}

function scalarInClosure(): void {
    $count = 0;
    $f = function () use (&$count): void {
        $count++;
    };
    $f();
    '@phan-debug-var $count';
    $label = 0;
    $g = function () use (&$label): void {
        $label = 'x';
    };
    $g();
    '@phan-debug-var $label';
}

function byValueIsUnchanged(): string {
    $values = [];
    $f = function () use ($values): void {
        $values[] = 'x';
        echo \count($values);
    };
    $f();
    '@phan-debug-var $values';
    return $values[0];  // still warns: the closure has its own copy
}

function stillWarns(): void {
    $text = 'abc';
    $f = function () use (&$text): void {
        $text = 'def';
    };
    $f();
    '@phan-debug-var $text';
    $text->render();  // string or string: never an object
}

function readOnlyIsUnchanged(): string {
    $data = ['name' => 'x'];
    $f = function () use (&$data): void {
        echo \count($data), $data['name'];
    };
    $f();
    '@phan-debug-var $data';
    return $data['missing'];  // still warns: the closure only reads $data
}

function unsetDetachesTheReference(): void {
    $text = 'abc';
    $f = function () use (&$text): void {
        unset($text);
        $text = new Node6193();
    };
    $f();
    '@phan-debug-var $text';
    $text->render();  // still warns: the closure's $text is a new local variable after unset()
}

function rebindingDetachesTheReference(): void {
    $text = 'abc';
    $f = function () use (&$text): void {
        $replacement = new Node6193();
        $text =& $replacement;
    };
    $f();
    '@phan-debug-var $text';
    $text->render();  // still warns: the closure's $text refers to $replacement
}

class Box6193 { public int $value = 0; }

function shapeIsKept(Box6193 $box): string {
    $row = ['obj' => $box, 'label' => 'x'];
    $f = function () use (&$row): void {
        $row['obj']->value = 1;
    };
    $f();
    '@phan-debug-var $row';
    return $row['label'];  // a string: the fields of the shape are not merged
}

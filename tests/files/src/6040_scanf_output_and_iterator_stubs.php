<?php

function parseLine6040(string $line, $fh): ?int {
    $a = null; $b = null; $c = null;
    $n = sscanf($line, '%s %d', $a, $b);
    fscanf($fh, '%s', $c);
    '@phan-debug-var $a, $c';
    return is_int($n) ? $n : null;
}

// An output variable is only replaced when its conversion succeeds, so it keeps the type it had before
function partialScan6040(string $line): void {
    $obj = new stdClass();
    $s = null;
    sscanf($line, '%s %d %d', $s, $obj, $new);
    '@phan-debug-var $s, $obj, $new';
}

class R6040 extends RecursiveFilterIterator {
    public function accept(): bool { return true; }
    public function getChildren(): ?RecursiveFilterIterator { return null; }
}

class I6040 implements RecursiveIterator {
    public function current(): mixed { return null; }
    public function key(): mixed { return null; }
    public function next(): void {}
    public function rewind(): void {}
    public function valid(): bool { return false; }
    public function hasChildren(): bool { return false; }
    public function getChildren(): ?RecursiveIterator { return null; }
}

var_dump(uploadprogress_get_info('k'));
var_dump(uploadprogress_get_info());  // should warn

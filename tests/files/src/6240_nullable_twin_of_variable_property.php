<?php

// A union of a nullable type and the same type without the nullable marker (`?T|T`) is `?T` for a property of a variable
// (`$e->label`) and of a property (`$this->node->label`) as for a property of `$this`, where the types of branches are merged.
namespace NS6240;

class Conn {}

class Node
{
    public ?string $label = null;
    public ?Conn $conn = null;
}

function takesString(string $s): void {}
function takesConn(Conn $c): void {}

class Walker
{
    private Node $node;

    public function __construct()
    {
        $this->node = new Node();
    }

    // The write through $f may be a write of $this->node->label
    public function nested(Node $f, string $s, bool $b): void
    {
        $this->node = new Node();
        $this->node->label = $s;
        if ($b) {
            $f->label = null;
        }
        takesString($this->node->label);  // reported
    }
}

// The write through $f may be a write of $e->label
function variableReceiver(Node $e, Node $f, string $s, bool $b): void
{
    $e->label = $s;
    if ($b) {
        $f->label = null;
    }
    takesString($e->label);  // reported
}

function ternary(Node $e, Node $f, string $s, bool $b): void
{
    $e->label = $s;
    $b ? $f->label = null : 0;
    takesString($e->label);  // reported
}

/** @param list<?string> $values */
function foreachNullable(Node $e, Node $f, string $s, array $values): void
{
    $e->label = $s;
    foreach ($values as $f->label) {
    }
    takesString($e->label);  // reported
}

/** @param list<string> $values */
function foreachString(Node $e, Node $f, string $s, array $values): void
{
    $e->label = $s;
    foreach ($values as $f->label) {
    }
    takesString($e->label);
}

function objectType(Node $e, Node $f, bool $b): void
{
    $e->conn = new Conn();
    if ($b) {
        $f->conn = null;
    }
    takesConn($e->conn);  // reported
}

function bothBranchesString(Node $e, Node $f, string $s, bool $b): void
{
    $e->label = $s;
    if ($b) {
        $f->label = 'x';
    }
    takesString($e->label);
}

// `T|null` is left as it is (it is not `?T|T`): not reported in the default mode
function receiverAssignedNull(Node $e, string $s, bool $b): void
{
    $e->label = $s;
    if ($b) {
        $e->label = null;
    }
    takesString($e->label);
}

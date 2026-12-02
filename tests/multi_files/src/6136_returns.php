<?php
// With allow_overriding_vague_return_types, the types returned by a function declared to return ?object
// are added to its return type: the return type stays nullable (6136_use.php)
class Foo6136 {}
function make6136(): ?object { return new Foo6136(); }
function makeNonNull6136(): object { return new Foo6136(); }

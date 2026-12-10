<?php

namespace NS6243;

// A public or protected static property without a declared type or (at)var keeps the keys of its default
// when no code assigns to it: a read of a missing key is reported, a read of an existing key is not.
class NeverWritten {
    public static $pub = ['a' => 1];
    protected static $prot = ['a' => 1];
    public static function read() {
        return [self::$pub['a'], self::$prot['a']];
    }
    public static function readMissing() {
        return [self::$pub['typo'], self::$prot['typo']];  // both reported
    }
}

// The default is not empty, so a variable assigned in a loop over it is defined after the loop
class NeverWrittenTable {
    public static $TABLE = ['a' => 1, 'b' => 2];
    public static function last(): int {
        foreach (self::$TABLE as $v) {
            $last = $v;
        }
        return $last;
    }
}

// Writes after the read (later in the file) are seen: none of these reads is reported
class Assigned {
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
    public static function write(array $v): void { self::$p = $v; }
}
class DimAssigned {
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
    public static function write(): void { self::$p['k'] = 2; }
}
class Appended {
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
    public static function write(): void { self::$p[] = 2; }
}
class ReferenceTaken {
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
    public static function write(): void { $r = &self::$p; $r = []; }
}
class ForeachTarget {
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
    public static function write(array $values): void { foreach ($values as self::$p['k']) {} }
}
class ForeachByReference {
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
    public static function write(): void { foreach (self::$p as &$v) { $v = 2; } }
}
class Destructured {
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
    public static function write(array $pair): void { [self::$p['k'], $other] = $pair; echo $other; }
}
class KeyUnset {
    public static $p = ['a' => 1, 'b' => 2];
    public static function read() { return self::$p['c']; }
    public static function write(): void { unset(self::$p['a']); }
}
class Incremented {
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
    public static function write(): void { self::$p['a']++; }
}
class CompoundAssigned {
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
    public static function write(): void { self::$p['k'] ??= 2; }
}
class UnknownName {
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
    public static function write(string $name): void { self::$$name = []; }
}

// Through another class, a subclass, a parent class or a trait
class WrittenFromOtherClass {
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
}
class WrittenThroughSubclass {
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
}
class Subclass extends WrittenThroughSubclass {}
class Writer {
    public static function write(): void {
        WrittenFromOtherClass::$p = [];
        Subclass::$p['k'] = 2;
    }
}
abstract class WritingParent {
    /** @suppress PhanUndeclaredStaticProperty declared by the subclass */
    public static function write(): void { static::$p = []; }
}
class DeclaredInChild extends WritingParent {
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
}
class UsesWritingTrait {
    use WritingTrait;
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
}
trait WritingTrait {
    public static function write(): void { self::$p = []; }
}

// A write through a class that is not known in the parse phase counts for every static property of that name
class UnknownClassA {
    public static $byUnknownClass = ['a' => 1];
    public static function read() { return self::$byUnknownClass['b']; }
}
class UnknownClassB {
    public static $byUnknownClass = ['a' => 1];
    public static function read() { return self::$byUnknownClass['b']; }
}
function writeUnknownClass(string $class): void {
    $class::$byUnknownClass = [];
}

// Two unrelated classes with a static property of the same name: only the written one changes
class SameNameNeverWritten {
    public static $shared = ['a' => 1];
    public static function read() { return self::$shared['b']; }  // reported
}
class SameNameWritten {
    public static $shared = ['a' => 1];
    public static function read() { return self::$shared['b']; }
    public static function write(): void { self::$shared = []; }
}

// Unchanged: an instance property, a private static property, a declared type and (at)var
class Controls {
    public $instance = ['a' => 1];
    private static $private = ['a' => 1];
    public static array $typed = ['a' => 1];
    /** @var array<string,int> */
    public static $doc = ['a' => 1];
    public function read() {
        return [
            $this->instance['b'],
            self::$private['b'],  // reported
            self::$typed['b'],
            self::$doc['b'],
        ];
    }
}

// A write that names neither the class nor the property is not counted: the reads above are still reported
function writeUnknownClassAndName(string $class, string $name): void {
    $class::$$name = [];
}

namespace NS6243\Tables;

class Qualified {
    public static $p = ['a' => 1];
    public static function read() { return self::$p['b']; }
}

namespace NS6243;

// A qualified name is relative to the namespace: this writes \NS6243\Tables\Qualified::$p
function writeQualifiedName(): void {
    Tables\Qualified::$p['k'] = 2;
}

// A property declared in a trait that two classes use: a write through one of them counts for both
// (declared before the trait, so that the first class copies the property before the trait's copy is resolved)
class TraitUserReading {
    use DeclaringTrait;
    public static function read() { return self::$table['b']; }
}
class TraitUserWriting {
    use DeclaringTrait;
    public static function read() { return self::$table['b']; }
    public static function write(): void { self::$table['k'] = 2; }
}
trait DeclaringTrait {
    public static $table = ['a' => 1];
}

// Destructuring by reference writes to the destructured property
class ForeachDestructuredByReference {
    public static $rows = ['x' => ['payload' => 1]];
    public static function read() { return self::$rows['y']; }
    /** @suppress PhanUnusedVariable, PhanSideEffectFreeForeachBody (the reference is not tracked) */
    public static function write(): void { foreach (self::$rows as ['payload' => &$row]) { $row = 2; } }
}
class AssignDestructuredByReference {
    public static $rows = ['x' => 1];
    public static function read() { return self::$rows['y']; }
    /** @suppress PhanUnusedVariable (the reference is not tracked) */
    public static function write(): void { ['x' => &$ref] = self::$rows; $ref = 2; }
}

// Looking for the writes to the property of a trait does not lose the default of the copy in the class using it
// (array|array<string,int>, not only the type of the write)
trait TraitWithDefault {
    public static $t = ['a' => 1];
}
class TraitWithDefaultUser {
    use TraitWithDefault;
    public static function write(): void { self::$t['k'] = 1; }
    public static function read(): int { return strlen(self::$t); }
}

// A property whose type is resolved in the parse phase (here by define()) counts as written:
// the write below is parsed after it
class ReadWhileParsing {
    public static $table = ['name' => 'NS6243_DEFINED_BY_TABLE'];
    public static function read() { return self::$table['extra']; }
}
define(ReadWhileParsing::$table['name'], 1);
function writeReadWhileParsing(): void {
    ReadWhileParsing::$table['extra'] = 'x';
}

<?php

// `@phpstan-require-extends` on an interface: the members of the required class are available
// through the interface type, but are not inherited as abstract methods by the classes implementing it.

trait HasQuery6033 {
    public function save(): bool { return true; }
    public static function query(): ?static { return null; }
}

abstract class Model6033 {
    use HasQuery6033;
    public int $id = 0;
    public function getKey(): int { return $this->id; }
    abstract public function table(): string;
}

/** @phpstan-require-extends Model6033 */
interface Auditable6033 {
    public function auditEvent(): string;
}

interface ChildAuditable6033 extends Auditable6033 {}

class Post6033 extends Model6033 implements Auditable6033 {
    public function table(): string { return 'posts'; }
    public function auditEvent(): string { return 'post'; }
}

class Comment6033 extends Model6033 implements ChildAuditable6033 {
    public function table(): string { return 'comments'; }
    public function auditEvent(): string { return 'comment'; }
}

abstract class AbstractAudited6033 extends Model6033 implements Auditable6033 {}

// Still reported: a method of the interface itself is not implemented
class MissingEvent6033 extends Model6033 implements Auditable6033 {
    public function table(): string { return 'missing'; }
}

// Reported: the class does not extend the required class
class NotAModel6033 implements ChildAuditable6033 {
    public function auditEvent(): string { return 'x'; }
}

function audit6033(Auditable6033 $a, ChildAuditable6033 $c): string {
    $a->save();
    $c->save();
    $a->missingMethod();
    return $a->auditEvent() . $a->table() . $a->getKey() . $c->getKey() . $a->id . $c->id;
}

Post6033::query();
Comment6033::query();

abstract class StaticBase6033 {
    public static function query6033(): int { return 1; }
}
/** @phpstan-require-extends StaticBase6033 */
interface StaticAuditable6033 {}
interface StaticChildAuditable6033 extends StaticAuditable6033 {}
class StaticModel6033 extends StaticBase6033 implements StaticChildAuditable6033 {}

/** @param class-string<StaticAuditable6033> $class */
function staticCalls6033(string $class, StaticChildAuditable6033 $object): int {
    // Calls through a class-string, an object and the implementing class are fine.
    $n = $class::query6033() + $object::query6033() + StaticModel6033::query6033();
    // The interface itself has no such method: these should warn.
    $n += StaticAuditable6033::query6033();
    $n += StaticChildAuditable6033::query6033();
    return $n;
}

interface HasName6033 {
    public function name6033(): string;
}
/** @phpstan-require-implements HasName6033 */
interface NeedsName6033 {}
class WithName6033 implements NeedsName6033, HasName6033 {
    public function name6033(): string { return 'x'; }
}
// Does not implement the required interface: should warn.
class WithoutName6033 implements NeedsName6033 {}

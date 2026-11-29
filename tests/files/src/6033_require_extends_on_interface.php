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

<?php
class UsesTraits6115 {
    // The traits are declared after the class.
    use Archivable6115, Translatable6115, Nested6115 {
        __construct as private initializeTranslations;
        getTranslation as private doGetTranslation;
        fromNested as public nestedAlias;
        getArchivedAt as protected;
    }
    public function __construct() { $this->initializeTranslations(); }
    public function getTranslation(?string $l = null): string { return $this->doGetTranslation($l); }
}
trait Archivable6115 { public function getArchivedAt(): ?int { return null; } }
trait Translatable6115 {
    public function __construct() {}
    public function getTranslation(?string $l = null): string { return (string)$l; }
}
trait NestedInner6115 { public function fromNested(): int { return 1; } }
trait Nested6115 { use NestedInner6115; }

trait Both6115A { public function foo(): int { return 1; } }
trait Both6115B { public function foo(): int { return 2; } }
class Ambiguous6115 {
    use Both6115A, Both6115B {
        Both6115A::foo insteadof Both6115B;
        foo as bar;  // PHP: fatal error, foo is in both traits
        missing as other;  // PHP: fatal error, in none of them
    }
}
function test6115(UsesTraits6115 $u): void {
    echo $u->nestedAlias();
    echo strlen($u->nestedAlias());  // should warn
    echo $u->getArchivedAt();  // should warn: protected
    $u->initializeTranslations();  // should warn: private
    echo (new Ambiguous6115())->foo();
}

<?php

declare(strict_types=1);

namespace Phan\Exception;

use ast\Node;
use Phan\Language\Element\ClassElement;
use Phan\Language\FileRef;

/**
 * Thrown in the body of a trait for a member of `$this`, `self` or `static` that the trait lacks and that every class using the trait has.
 * The receiver is known: callers reference $members, the declared members of the using classes (none for one handled by a magic method).
 */
final class TraitHostMemberException extends UnanalyzableException
{
    /** @param list<ClassElement> $members */
    public function __construct(Node $node, string $message, public readonly array $members)
    {
        parent::__construct($node, $message);
    }

    /** Records a reference from $file_ref to each of the members (for a method or a constant) */
    public function addReferences(FileRef $file_ref): void
    {
        foreach ($this->members as $member) {
            $member->addReference($file_ref);
        }
    }
}

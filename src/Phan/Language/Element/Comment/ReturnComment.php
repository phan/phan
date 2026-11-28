<?php

declare(strict_types=1);

namespace Phan\Language\Element\Comment;

use Phan\Language\UnionType;

/**
 * Represents the (at)return annotation of a doc comment.
 *
 * When the annotation is a conditional return type (`(at)return ($x is null ? A : B)`),
 * getType() is the union of every branch and getConditional() holds the structure.
 */
class ReturnComment
{
    /** @var UnionType the (flattened, for conditionals) return type */
    private $type;

    /** @var int the line number of the annotation */
    private $lineno;

    /** @var ?ConditionalReturnType the conditional return type, if the annotation was one */
    private $conditional;

    /**
     * @var bool whether a member of the union type that is documented is the value of a class constant (`self::MODE_*`).
     * The constants are not known when doc comments are parsed, so the type is `mixed` then, which is not what was written.
     */
    private $has_class_constant_type = false;

    /**
     * Records whether the type is documented with the value of a class constant
     * @internal
     */
    public function setHasClassConstantType(bool $has_class_constant_type): void
    {
        $this->has_class_constant_type = $has_class_constant_type;
    }

    /**
     * @return bool whether a member of the union type that is documented is the value of a class constant
     */
    public function hasClassConstantType(): bool
    {
        return $this->has_class_constant_type;
    }

    public function __construct(UnionType $type, int $lineno, ?ConditionalReturnType $conditional = null)
    {
        $this->type = $type;
        $this->lineno = $lineno;
        $this->conditional = $conditional;
    }

    /**
     * Gets the type of this (at)return comment (the union of every branch, for a conditional return type)
     */
    public function getType(): UnionType
    {
        return $this->type;
    }

    /**
     * Sets the type of this (at)return comment
     */
    public function setType(UnionType $type): void
    {
        $this->type = $type;
    }

    /**
     * Gets the conditional return type, if this (at)return comment was one
     */
    public function getConditional(): ?ConditionalReturnType
    {
        return $this->conditional;
    }

    /**
     * Sets the conditional return type
     */
    public function setConditional(?ConditionalReturnType $conditional): void
    {
        $this->conditional = $conditional;
    }

    /**
     * Returns a copy with a different type, preserving the line number and the conditional.
     */
    public function withType(UnionType $type): ReturnComment
    {
        $result = new ReturnComment($type, $this->lineno, $this->conditional);
        $result->has_class_constant_type = $this->has_class_constant_type;
        return $result;
    }

    /**
     * Gets the line number of this (at)return comment
     */
    public function getLineno(): int
    {
        return $this->lineno;
    }

    public function __toString(): string
    {
        return "ReturnComment(type=$this->type)";
    }
}

<?php

declare(strict_types=1);

namespace Phan\Language\Element\Comment;

use ast;
use ast\Node;
use Closure;
use Phan\Analysis\ConditionVisitor;
use Phan\AST\UnionTypeVisitor;
use Phan\CodeBase;
use Phan\Language\Context;
use Phan\Language\Element\ClassConstant;
use Phan\Language\Element\EnumCase;
use Phan\Language\FQSEN\FullyQualifiedClassConstantName;
use Phan\Language\Type;
use Phan\Language\Type\ArrayShapeType;
use Phan\Language\Type\CallableArrayType;
use Phan\Language\Type\CallableObjectType;
use Phan\Language\Type\CallableStringType;
use Phan\Language\Type\CallableType;
use Phan\Language\Type\FalseType;
use Phan\Language\Type\LiteralTypeInterface;
use Phan\Language\Type\NullType;
use Phan\Language\Type\TrueType;
use Phan\Language\Type\TemplateType;
use Phan\Language\UnionType;

/**
 * An immutable representation of a PHPStan/Psalm-style conditional return type, e.g.
 *
 *     (at)return ($param is null ? Foo : Bar)
 *     (at)return ($param is not string ? Foo : ($other is int ? Baz : Qux))
 *     (at)return (T is 'array' ? ArrayNode : Node)     (T is a template type of the class or of the method)
 *     (at)return ($case is Suit::Hearts ? Red : Black)  (an enum case or a class constant)
 *
 * Either branch may itself be a nested ConditionalReturnType.
 *
 * @phan-pure
 */
final class ConditionalReturnType
{
    /** @var string the parameter name being tested, without the leading '$' (or the name of the template type being tested) */
    private $param_name;

    /**
     * @var ?UnionType for a condition on a template type (`T is 'array'`), that template type.
     * It is substituted like the other types (see mapTypes()), and the condition is decided once it is no longer a template type.
     */
    private $subject_template_type;

    /**
     * @var ?list<FullyQualifiedClassConstantName> for a condition that consists only of enum cases and class constants
     * (`$x is Suit::Hearts|Suit::Diamonds`), those. The condition type is then `mixed` (see Builder), and the cases are compared instead.
     */
    private $condition_constants;

    /** @var UnionType the type the parameter is compared against */
    private $condition;

    /** @var bool true for `$param is not Type` */
    private $negated;

    /** @var UnionType|ConditionalReturnType the result when the condition holds */
    private $if_true;

    /** @var UnionType|ConditionalReturnType the result when the condition does not hold */
    private $if_false;

    /** @var int the line of the annotation this was parsed from (0 if unknown) */
    private $lineno;

    /**
     * @var bool whether the condition was written with a type that Phan reads as a wider one
     * (`numeric-string` is a `string`, `int<1, max>` an `int`, `Foo::BAR` is `mixed`)
     */
    private $is_condition_approximated;

    /**
     * @param ?list<FullyQualifiedClassConstantName> $condition_constants
     */
    public function __construct(
        string $param_name,
        UnionType $condition,
        bool $negated,
        UnionType|ConditionalReturnType $if_true,
        UnionType|ConditionalReturnType $if_false,
        int $lineno = 0,
        bool $is_condition_approximated = false,
        ?UnionType $subject_template_type = null,
        ?array $condition_constants = null
    ) {
        $this->is_condition_approximated = $is_condition_approximated;
        $this->subject_template_type = $subject_template_type;
        $this->condition_constants = $condition_constants;
        $this->param_name = $param_name;
        $this->condition = $condition;
        $this->negated = $negated;
        $this->if_true = $if_true;
        $this->if_false = $if_false;
        $this->lineno = $lineno;
    }

    /** The line of the annotation this was parsed from (0 if unknown) */
    public function getLineno(): int
    {
        return $this->lineno;
    }

    /** The name of the parameter being tested, without the leading '$' */
    public function getParamName(): string
    {
        return $this->param_name;
    }

    /**
     * @return bool whether a condition of this type, or of a branch of it, tests the parameter $param_name (without the leading '$')
     */
    public function usesParameter(string $param_name): bool
    {
        if ($this->param_name === $param_name && !$this->subject_template_type) {
            return true;
        }
        foreach ([$this->if_true, $this->if_false] as $branch) {
            if ($branch instanceof self && $branch->usesParameter($param_name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return self a copy that is marked as not exact (see hasApproximatedCondition()),
     * for an annotation of which a part was not understood.
     */
    public function asApproximated(): self
    {
        return new self($this->param_name, $this->condition, $this->negated, $this->if_true, $this->if_false, $this->lineno, true, $this->subject_template_type, $this->condition_constants);
    }

    /**
     * @return bool whether a condition of this type, or of a branch of it, was written with a type that Phan reads as a wider one.
     * The branch that is chosen for a call is then not certain to be the right one.
     */
    public function hasApproximatedCondition(): bool
    {
        if ($this->is_condition_approximated) {
            return true;
        }
        foreach ([$this->if_true, $this->if_false] as $branch) {
            if ($branch instanceof self && $branch->hasApproximatedCondition()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool whether $other tests the same parameters for the same types, with the same types in every branch
     */
    public function isSameAs(self $other): bool
    {
        if ($this->param_name !== $other->param_name || $this->negated !== $other->negated || !$this->condition->isEqualTo($other->condition)) {
            return false;
        }
        if (($this->subject_template_type === null) !== ($other->subject_template_type === null) || $this->condition_constants !== $other->condition_constants) {
            return false;
        }
        foreach ([[$this->if_true, $other->if_true], [$this->if_false, $other->if_false]] as [$branch, $other_branch]) {
            if ($branch instanceof self) {
                if (!($other_branch instanceof self) || !$branch->isSameAs($other_branch)) {
                    return false;
                }
            } elseif ($other_branch instanceof self || !$branch->isEqualTo($other_branch)) {
                return false;
            }
        }
        return true;
    }

    /** The type the parameter is compared against */
    public function getCondition(): UnionType
    {
        return $this->condition;
    }

    /** True for `$param is not Type` */
    public function isNegated(): bool
    {
        return $this->negated;
    }

    /** The result when the condition holds */
    public function getIfTrue(): UnionType|ConditionalReturnType
    {
        return $this->if_true;
    }

    /** The result when the condition does not hold */
    public function getIfFalse(): UnionType|ConditionalReturnType
    {
        return $this->if_false;
    }

    /**
     * The union of every branch's type. This is what callers that can't see the arguments
     * (and every pre-existing consumer of the return type) should use.
     */
    public function asFlattenedUnionType(): UnionType
    {
        return self::flatten($this->if_true)->withUnionType(self::flatten($this->if_false));
    }

    private static function flatten(UnionType|ConditionalReturnType $branch): UnionType
    {
        return $branch instanceof self ? $branch->asFlattenedUnionType() : $branch;
    }

    /**
     * Returns a copy with $mapper applied to the condition type and every leaf type.
     * Used for template substitution and self resolution.
     *
     * @param Closure(UnionType):UnionType $mapper
     */
    public function mapTypes(Closure $mapper): self
    {
        $new_condition = $mapper($this->condition);
        $new_subject_template_type = $this->subject_template_type ? $mapper($this->subject_template_type) : null;
        $new_if_true = $this->if_true instanceof self ? $this->if_true->mapTypes($mapper) : $mapper($this->if_true);
        $new_if_false = $this->if_false instanceof self ? $this->if_false->mapTypes($mapper) : $mapper($this->if_false);
        if ($new_condition === $this->condition && $new_if_true === $this->if_true && $new_if_false === $this->if_false && $new_subject_template_type === $this->subject_template_type) {
            return $this;
        }
        return new self($this->param_name, $new_condition, $this->negated, $new_if_true, $new_if_false, $this->lineno, $this->is_condition_approximated, $new_subject_template_type, $this->condition_constants);
    }

    /**
     * Returns a copy with the members of $plain_type that this conditional doesn't already mention added to every leaf.
     * Used for `@return A|B|false` combined with `@psalm-return ($x is null ? A : B)`: `false` is possible for every call.
     */
    public function withPlainAnnotationTypes(UnionType $plain_type): self
    {
        $extra_types = $plain_type;
        foreach ($this->asFlattenedUnionType()->getTypeSet() as $type) {
            $extra_types = $extra_types->withoutType($type);
        }
        if ($extra_types->isEmpty()) {
            return $this;
        }
        return $this->mapLeafTypes(static function (UnionType $type) use ($extra_types): UnionType {
            // (Not for a branch that is `never`: there the call does not return, whatever the plain annotation says)
            return $type->isNeverType() ? $type : $type->withUnionType($extra_types);
        });
    }

    /**
     * Returns a copy with every member of $union_type added to every leaf.
     * Used when a docblock has a second conditional annotation: its types are treated as always possible.
     */
    public function withTypesAddedToLeaves(UnionType $union_type): self
    {
        if ($union_type->isEmpty()) {
            return $this;
        }
        return $this->mapLeafTypes(static function (UnionType $type) use ($union_type): UnionType {
            return $type->withUnionType($union_type);
        });
    }

    /**
     * Returns a copy with $mapper applied to every leaf type (but not to the conditions).
     * @param Closure(UnionType):UnionType $mapper
     */
    private function mapLeafTypes(Closure $mapper): self
    {
        $new_if_true = $this->if_true instanceof self ? $this->if_true->mapLeafTypes($mapper) : $mapper($this->if_true);
        $new_if_false = $this->if_false instanceof self ? $this->if_false->mapLeafTypes($mapper) : $mapper($this->if_false);
        return new self($this->param_name, $this->condition, $this->negated, $new_if_true, $new_if_false, $this->lineno, $this->is_condition_approximated, $this->subject_template_type, $this->condition_constants);
    }

    /**
     * Returns a copy where parameter names are renamed according to $name_map (old name => new name).
     * Used when an overriding method renames the parameters of the method it inherits the conditional from.
     *
     * @param array<string,string> $name_map
     */
    public function withRenamedParams(array $name_map): self
    {
        $new_name = $this->subject_template_type ? $this->param_name : ($name_map[$this->param_name] ?? $this->param_name);
        $new_if_true = $this->if_true instanceof self ? $this->if_true->withRenamedParams($name_map) : $this->if_true;
        $new_if_false = $this->if_false instanceof self ? $this->if_false->withRenamedParams($name_map) : $this->if_false;
        if ($new_name === $this->param_name && $new_if_true === $this->if_true && $new_if_false === $this->if_false) {
            return $this;
        }
        return new self($new_name, $this->condition, $this->negated, $new_if_true, $new_if_false, $this->lineno, $this->is_condition_approximated, $this->subject_template_type, $this->condition_constants);
    }

    /**
     * @return list<string> every parameter name referenced by this conditional (without '$'), deduplicated
     */
    public function getParamNames(): array
    {
        $names = $this->subject_template_type ? [] : [$this->param_name => true];
        foreach ([$this->if_true, $this->if_false] as $branch) {
            if ($branch instanceof self) {
                foreach ($branch->getParamNames() as $name) {
                    $names[$name] = true;
                }
            }
        }
        return \array_keys($names);
    }

    /**
     * True if this or a nested conditional tests a template type (`T is 'array'`) that has not been substituted.
     */
    public function hasTemplateTypeSubject(): bool
    {
        if ($this->subject_template_type?->hasTemplateTypeRecursive()) {
            return true;
        }
        foreach ([$this->if_true, $this->if_false] as $branch) {
            if ($branch instanceof self && $branch->hasTemplateTypeSubject()) {
                return true;
            }
        }
        return false;
    }

    /**
     * True if the condition or any branch mentions a template type.
     */
    public function hasTemplateTypeRecursive(): bool
    {
        if ($this->condition->hasTemplateTypeRecursive() || $this->subject_template_type?->hasTemplateTypeRecursive()) {
            return true;
        }
        foreach ([$this->if_true, $this->if_false] as $branch) {
            if ($branch->hasTemplateTypeRecursive()) {
                return true;
            }
        }
        return false;
    }

    /**
     * True if the condition or any branch uses the template type $template_type.
     */
    public function usesTemplateType(TemplateType $template_type): bool
    {
        if ($this->condition->usesTemplateType($template_type) || $this->subject_template_type?->usesTemplateType($template_type)) {
            return true;
        }
        foreach ([$this->if_true, $this->if_false] as $branch) {
            if ($branch->usesTemplateType($template_type)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Resolve this conditional for a specific call.
     *
     * @param Closure(string):(?UnionType) $arg_type_lookup
     *        Given a parameter name (without '$'), returns the union type of the corresponding argument,
     *        or null if it can't be determined (e.g. argument unpacking, unknown parameter).
     * @param ?Closure(string):(?FullyQualifiedClassConstantName) $arg_constant_lookup
     *        Given a parameter name (without '$'), returns the enum case that is the argument (`Suit::Hearts`), if it is one.
     *        Only used for conditions on enum cases.
     */
    public function resolve(CodeBase $code_base, Closure $arg_type_lookup, ?Closure $arg_constant_lookup = null): UnionType
    {
        if ($this->subject_template_type) {
            // (A template type that was not substituted is not known for this call)
            $arg_type = $this->subject_template_type->hasTemplateTypeRecursive() ? null : $this->subject_template_type;
        } else {
            $arg_type = $arg_type_lookup($this->param_name);
        }
        $if_true = $this->if_true;
        $if_false = $this->if_false;
        if ($this->negated) {
            [$if_true, $if_false] = [$if_false, $if_true];
        }
        if ($arg_type === null) {
            $verdict = null;
        } elseif ($this->condition_constants !== null) {
            $verdict = $this->evaluateConstantCondition($code_base, $arg_type, $this->subject_template_type || !$arg_constant_lookup ? null : $arg_constant_lookup($this->param_name));
        } else {
            $verdict = self::evaluateCondition($code_base, $arg_type, $this->condition);
        }
        if ($verdict === true) {
            return self::resolveBranch($code_base, $if_true, $arg_type_lookup, $arg_constant_lookup);
        }
        if ($verdict === false) {
            return self::resolveBranch($code_base, $if_false, $arg_type_lookup, $arg_constant_lookup);
        }
        // Ambiguous: a nested condition on the same parameter only sees the part of the argument type
        // that reaches its branch, e.g. `($x is int ? A : ($x is string ? B : C))` with `int|string` gives `A|B`.
        $matching_lookup = $arg_type_lookup;
        $remaining_lookup = $arg_type_lookup;
        // (Not for a template type, which is not an argument, or for enum cases and class constants, which the condition type does not describe)
        if ($arg_type !== null && !$this->subject_template_type && $this->condition_constants === null) {
            $matching_lookup = $this->lookupWithNarrowedSubject($arg_type_lookup, self::narrowToCondition($code_base, $arg_type, $this->condition));
            $remaining_lookup = $this->lookupWithNarrowedSubject($arg_type_lookup, self::excludeCondition($code_base, $arg_type, $this->condition));
        }
        if ($arg_type !== null && $this->subject_template_type && $this->condition_constants === null) {
            // The same for a nested condition on the same template type: `(T is 'a' ? A : (T is 'b' ? B : C))` with `'a'|'b'` gives `A|B`.
            $if_true = $this->withSubjectInNestedConditionals($if_true, self::narrowToCondition($code_base, $arg_type, $this->condition));
            $if_false = $this->withSubjectInNestedConditionals($if_false, self::excludeCondition($code_base, $arg_type, $this->condition));
        }
        $true_type = self::resolveBranch($code_base, $if_true, $matching_lookup, $arg_constant_lookup);
        $false_type = self::resolveBranch($code_base, $if_false, $remaining_lookup, $arg_constant_lookup);
        if (($arg_type === null || $arg_type->isEmpty()) && ($true_type->isEmpty() || $false_type->isEmpty())) {
            // Nothing is known about the subject, and the type of a branch is not known either
            // (`(T is null ? null : T)` with an argument of an unknown type): the other branch alone is not the type of the call
            return UnionType::empty();
        }
        return $true_type->withUnionType($false_type);
    }

    /**
     * @return UnionType|ConditionalReturnType $branch with $narrowed_type as the type of the template type that this conditional tests,
     * in the conditionals of $branch that test the same template type (it was substituted with the same type in all of them)
     */
    private function withSubjectInNestedConditionals(UnionType|ConditionalReturnType $branch, ?UnionType $narrowed_type): UnionType|ConditionalReturnType
    {
        if ($narrowed_type === null || !($branch instanceof self)) {
            return $branch;
        }
        $subject_template_type = $branch->subject_template_type;
        if ($branch->param_name === $this->param_name && $subject_template_type && $this->subject_template_type && $subject_template_type->isEqualTo($this->subject_template_type)) {
            $subject_template_type = $narrowed_type;
        }
        $if_true = $this->withSubjectInNestedConditionals($branch->if_true, $narrowed_type);
        $if_false = $this->withSubjectInNestedConditionals($branch->if_false, $narrowed_type);
        if ($subject_template_type === $branch->subject_template_type && $if_true === $branch->if_true && $if_false === $branch->if_false) {
            return $branch;
        }
        return new self($branch->param_name, $branch->condition, $branch->negated, $if_true, $if_false, $branch->lineno, $branch->is_condition_approximated, $subject_template_type, $branch->condition_constants);
    }

    /**
     * @param Closure(string):(?UnionType) $arg_type_lookup
     * @return Closure(string):(?UnionType) the same lookup, but returning $narrowed_type for this conditional's parameter
     */
    private function lookupWithNarrowedSubject(Closure $arg_type_lookup, ?UnionType $narrowed_type): Closure
    {
        if ($narrowed_type === null) {
            return $arg_type_lookup;
        }
        $param_name = $this->param_name;
        return static function (string $name) use ($arg_type_lookup, $param_name, $narrowed_type): ?UnionType {
            return $name === $param_name ? $narrowed_type : $arg_type_lookup($name);
        };
    }

    /**
     * @return ?UnionType the part of $arg_type that may satisfy `is $condition`, or null if that can't be narrowed
     */
    private static function narrowToCondition(CodeBase $code_base, UnionType $arg_type, UnionType $condition): ?UnionType
    {
        if ($arg_type->hasMixedOrNonEmptyMixedType()) {
            return $condition;
        }
        $narrowed = UnionType::empty();
        foreach (self::withNullSplitOff($arg_type)->getTypeSet() as $type) {
            $type_as_union = $type->asPHPDocUnionType();
            foreach ($condition->getTypeSet() as $condition_type) {
                $condition_type_as_union = $condition_type->asPHPDocUnionType();
                if (!$type_as_union->hasAnyTypeOverlap($code_base, $condition_type_as_union)) {
                    continue;
                }
                if ($condition_type_as_union->isStrictSubtypeOf($code_base, $type_as_union)) {
                    // e.g. `string` tested with `is non-empty-string|int`: only the non-empty-string part reaches the branch.
                    $narrowed = $narrowed->withType($condition_type);
                } else {
                    $narrowed = $narrowed->withType($type);
                }
            }
        }
        return $narrowed->isEmpty() ? null : $narrowed;
    }

    /**
     * @return ?UnionType the part of $arg_type that may fail `is $condition`, or null if that can't be narrowed
     */
    private static function excludeCondition(CodeBase $code_base, UnionType $arg_type, UnionType $condition): ?UnionType
    {
        $remaining = ConditionVisitor::excludeMatchingTypes($code_base, self::withNullSplitOff($arg_type), $condition);
        return $remaining->isEmpty() ? null : $remaining;
    }

    /**
     * `?string` is one type to Phan; represent it as `string|null` so that `$x is null` / `$x is string`
     * can keep or drop each part separately.
     */
    private static function withNullSplitOff(UnionType $union_type): UnionType
    {
        if (!$union_type->containsNullable()) {
            return $union_type;
        }
        return $union_type->nonNullableClone()->withType(NullType::instance(false));
    }

    /**
     * @param Closure(string):(?UnionType) $arg_type_lookup
     * @param ?Closure(string):(?FullyQualifiedClassConstantName) $arg_constant_lookup
     */
    private static function resolveBranch(CodeBase $code_base, UnionType|ConditionalReturnType $branch, Closure $arg_type_lookup, ?Closure $arg_constant_lookup): UnionType
    {
        return $branch instanceof self ? $branch->resolve($code_base, $arg_type_lookup, $arg_constant_lookup) : $branch;
    }

    /**
     * Decides a condition that consists of enum cases and class constants (`$x is Suit::Hearts|Suit::Diamonds`).
     *
     * An enum case argument (`Suit::Spades`) is compared with the enum cases of the condition.
     * Any other argument is compared with the values of the class constants, and with the enums of the enum cases:
     * an argument that has nothing in common with them does not satisfy the condition,
     * but one of those enums may be any of its cases, so that is not decided.
     *
     * @param ?FullyQualifiedClassConstantName $arg_constant the enum case that is the argument, if it is one
     * @return ?bool see evaluateCondition()
     */
    private function evaluateConstantCondition(CodeBase $code_base, UnionType $arg_type, ?FullyQualifiedClassConstantName $arg_constant): ?bool
    {
        $condition = UnionType::empty();
        $is_exact = true;
        $has_enum_case = false;
        foreach ($this->condition_constants ?? [] as $constant_fqsen) {
            $constant = self::findClassConstant($code_base, $constant_fqsen);
            if (!$constant) {
                // Not known: the condition can't be decided
                return null;
            }
            $enum_case = self::enumCaseOfConstant($code_base, $constant);
            if ($enum_case) {
                if ($arg_constant && $enum_case === $arg_constant) {
                    return true;
                }
                $has_enum_case = true;
                $condition = $condition->withType($enum_case->getFullyQualifiedClassName()->asType());
                continue;
            }
            $value_type = $constant->getUnionType();
            // (A constant with one of several values, `PHP_INT_SIZE === 8 ? 'a' : 'b'`, is not known to have the value of an argument)
            if ($value_type->typeCount() !== 1 || $value_type->hasTypeMatchingCallback(static function (Type $type): bool {
                // (`null` itself is one value)
                return ($type->isNullable() && !($type instanceof NullType)) || !($type instanceof LiteralTypeInterface || $type instanceof NullType || $type instanceof TrueType || $type instanceof FalseType);
            })) {
                $is_exact = false;
            }
            $condition = $condition->withUnionType($value_type);
        }
        if ($arg_constant && $is_exact) {
            // The argument is an enum case that is not one of the enum cases of the condition, and not the value of one of its class constants
            // (those are literal scalars)
            return false;
        }
        $verdict = self::evaluateCondition($code_base, $arg_type, $condition);
        // (Being one of the enums is not being one of the cases, and a class constant that is not a literal may have another value)
        return $verdict === true && ($has_enum_case || !$is_exact) ? null : $verdict;
    }

    /**
     * @return ?FullyQualifiedClassConstantName the enum case that $node (`Suit::Hearts`) is, if it is one.
     * A class constant whose value is an enum case (`const DEFAULT = self::Hearts;`) is that enum case.
     * Any other class constant, also one declared in an enum (`const LABEL = 'x';`), is not.
     */
    public static function enumCaseOfNode(CodeBase $code_base, Context $context, Node $node, int $depth = 0): ?FullyQualifiedClassConstantName
    {
        if ($node->kind !== ast\AST_CLASS_CONST) {
            return null;
        }
        $constant_name = $node->children['const'];
        $class_node = $node->children['class'];
        if (!\is_string($constant_name) || !($class_node instanceof Node) || $class_node->kind !== ast\AST_NAME) {
            return null;
        }
        $class_name = $class_node->children['name'];
        if (!\is_string($class_name) || \in_array(\strtolower($class_name), ['static', 'parent'], true)) {
            // (`static::` may be a subclass)
            return null;
        }
        try {
            $class_fqsen_list = \iterator_to_array(UnionTypeVisitor::unionTypeFromClassNode($code_base, $context, $class_node)->asClassFQSENList($context), false);
        } catch (\Exception) {
            return null;
        }
        if (\count($class_fqsen_list) !== 1) {
            return null;
        }
        $constant = self::findClassConstant($code_base, FullyQualifiedClassConstantName::make($class_fqsen_list[0], $constant_name));
        return $constant ? self::enumCaseOfConstant($code_base, $constant, $depth) : null;
    }

    /**
     * @return ?FullyQualifiedClassConstantName the enum case that $constant is, or that is its value (`const DEFAULT = self::Hearts;`)
     */
    private static function enumCaseOfConstant(CodeBase $code_base, ClassConstant $constant, int $depth = 0): ?FullyQualifiedClassConstantName
    {
        if ($constant instanceof EnumCase) {
            return $constant->getFQSEN();
        }
        $value_node = $constant->getNodeForValue();
        if (!($value_node instanceof Node) || $depth >= 3) {
            return null;
        }
        return self::enumCaseOfNode($code_base, $constant->getContext(), $value_node, $depth + 1);
    }

    /**
     * @return ?ClassConstant the enum case or class constant, if it exists
     */
    private static function findClassConstant(CodeBase $code_base, FullyQualifiedClassConstantName $constant_fqsen): ?ClassConstant
    {
        $class_fqsen = $constant_fqsen->getFullyQualifiedClassName();
        if (!$code_base->hasClassWithFQSEN($class_fqsen)) {
            return null;
        }
        $class = $code_base->getClassByFQSEN($class_fqsen);
        $name = $constant_fqsen->getName();
        if (!$class->hasConstantWithName($code_base, $name)) {
            return null;
        }
        return $code_base->getClassConstantByFQSEN($constant_fqsen);
    }

    /**
     * Returns the branch of this conditional (without resolving a nested conditional) that a call whose argument for the parameter
     * has the type $arg_type takes, or null if the condition is not decided for that type (the result is then the union of the branches).
     * (Always null for a condition on a template type or on enum cases and class constants.)
     */
    public function getBranchDecidedFor(CodeBase $code_base, UnionType $arg_type): UnionType|ConditionalReturnType|null
    {
        if ($this->subject_template_type || $this->condition_constants !== null) {
            return null;
        }
        $verdict = self::evaluateCondition($code_base, $arg_type, $this->condition);
        if ($verdict === null) {
            return null;
        }
        return $verdict !== $this->negated ? $this->if_true : $this->if_false;
    }

    /**
     * @return ?bool true if $arg_type definitely satisfies `is $condition`,
     *               false if it definitely does not,
     *               null if it can't be decided (the result is the union of both branches)
     */
    private static function evaluateCondition(CodeBase $code_base, UnionType $arg_type, UnionType $condition): ?bool
    {
        if ($arg_type->isEmpty() || $condition->isEmpty() || $arg_type->hasMixedOrNonEmptyMixedType() || $arg_type->hasTemplateTypeRecursive()) {
            return null;
        }
        if (self::isCallableCondition($condition)) {
            return self::evaluateCallableCondition($code_base, $arg_type, $condition);
        }
        if ($arg_type->isStrictSubtypeOf($code_base, $condition)) {
            return true;
        }
        if ($arg_type->hasAnyTypeOverlap($code_base, $condition) && self::hasOverlapBeyondEmptyArray($code_base, $arg_type, $condition)) {
            return null;
        }
        // The types are disjoint as declared. Two object types can still be satisfied at runtime by a
        // subclass implementing both (e.g. an unrelated interface), so only treat that as ambiguous.
        if ($arg_type->hasObjectTypes() && $condition->hasObjectTypes()) {
            return null;
        }
        return false;
    }

    /**
     * @return bool whether a type of $arg_type overlaps with a type of $condition,
     * not counting the empty array (`array{}`) against an array shape with a field that is not optional:
     * `[]` is not an `array{exit: false}`, although both are arrays.
     */
    private static function hasOverlapBeyondEmptyArray(CodeBase $code_base, UnionType $arg_type, UnionType $condition): bool
    {
        foreach ($arg_type->getTypeSet() as $type) {
            $is_empty_array = $type instanceof ArrayShapeType && !$type->isNullable() && !$type->getFieldTypes();
            foreach ($condition->getTypeSet() as $condition_type) {
                if ($is_empty_array && $condition_type instanceof ArrayShapeType && self::hasRequiredField($condition_type)) {
                    continue;
                }
                if ($type->asPHPDocUnionType()->hasAnyTypeOverlap($code_base, $condition_type->asPHPDocUnionType())) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function hasRequiredField(ArrayShapeType $type): bool
    {
        foreach ($type->getFieldTypes() as $field_type) {
            if (!$field_type->isPossiblyUndefined()) {
                return true;
            }
        }
        return false;
    }

    /**
     * True if $condition consists only of `callable`, `callable-string`, `callable-array` or `callable-object`.
     */
    private static function isCallableCondition(UnionType $condition): bool
    {
        return !$condition->hasTypeMatchingCallback(static function (Type $type): bool {
            return !($type instanceof CallableType || $type instanceof CallableStringType || $type instanceof CallableArrayType || $type instanceof CallableObjectType);
        });
    }

    /**
     * `$x is callable` for a string or array argument can only be decided at runtime, but Phan's cast rules let any
     * non-empty string or array cast to `callable`. So only types known to be callable (Closure, callable-string,
     * classes with __invoke(), ...) select the first branch, only types that can't be callable (int, false, a string
     * literal that isn't a function name, ...) or can't be the specific kind of callable (a Closure for
     * `callable-string`) select the second, and everything else keeps both.
     */
    private static function evaluateCallableCondition(CodeBase $code_base, UnionType $arg_type, UnionType $condition): ?bool
    {
        $all_callable = true;
        $all_non_callable = true;
        foreach ($arg_type->getTypeSet() as $type) {
            if ($type->isNullable() || !$type->isCallable($code_base)) {
                $all_callable = false;
            }
            if (!$type->isDefiniteNonCallableType($code_base)) {
                $all_non_callable = false;
            }
        }
        if ($all_callable && $arg_type->isStrictSubtypeOf($code_base, $condition)) {
            return true;
        }
        // e.g. a Closure can never be a callable-string
        if ($all_non_callable || !$arg_type->hasAnyTypeOverlap($code_base, $condition)) {
            return false;
        }
        return null;
    }

    /** The PHPStan syntax for this conditional, e.g. `($x is null ? int : string)` */
    public function __toString(): string
    {
        $condition = $this->condition_constants !== null ? \implode('|', $this->condition_constants) : (string)$this->condition;
        return '(' . ($this->subject_template_type ? '' : '$') . $this->param_name . ' is ' . ($this->negated ? 'not ' : '') . $condition
            . ' ? ' . $this->if_true . ' : ' . $this->if_false . ')';
    }
}

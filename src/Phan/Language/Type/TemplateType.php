<?php

declare(strict_types=1);

namespace Phan\Language\Type;

use Closure;
use Phan\CodeBase;
use Phan\Language\Context;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Element\Method;
use Phan\Language\Type;
use Phan\Language\UnionType;

/**
 * Represents a template type that has not yet been resolved.
 * @see https://github.com/phan/phan/wiki/Generic-Types
 * @phan-pure
 */
final class TemplateType extends Type
{
    public const VARIANCE_INVARIANT = 0;
    public const VARIANCE_COVARIANT = 1;
    public const VARIANCE_CONTRAVARIANT = 2;

    /** @var string an identifier for the template type. */
    private $template_type_identifier;

    /** @var ?UnionType constraint/upper bound for this template type. */
    private $bound_union_type;

    /** @var int one of the VARIANCE_* constants */
    private $variance;

    /**
     * @param string $template_type_identifier
     * An identifier for the template type
     */
    protected function __construct(
        string $template_type_identifier,
        bool $is_nullable,
        ?UnionType $bound_union_type,
        int $variance
    ) {
        $this->template_type_identifier = $template_type_identifier;
        $this->is_nullable = $is_nullable;
        $this->bound_union_type = $bound_union_type;
        $this->variance = $variance;
    }

    /**
     * Create an instance for this ID
     */
    public static function instanceForId(string $id, bool $is_nullable, ?UnionType $bound_union_type = null, int $variance = self::VARIANCE_INVARIANT): TemplateType
    {
        if ($bound_union_type === null || $bound_union_type->isEmpty()) {
            if ($is_nullable) {
                static $nullable_cache = [];
                return $nullable_cache[$variance][$id] ?? ($nullable_cache[$variance][$id] = new self($id, true, null, $variance));
            }
            static $cache = [];
            return $cache[$variance][$id] ?? ($cache[$variance][$id] = new self($id, false, null, $variance));
        }

        $bound_key = $bound_union_type->generateUniqueId();
        if ($is_nullable) {
            static $nullable_bounded_cache = [];
            return $nullable_bounded_cache[$variance][$id][$bound_key] ?? ($nullable_bounded_cache[$variance][$id][$bound_key] = new self($id, true, $bound_union_type, $variance));
        }
        static $bounded_cache = [];
        return $bounded_cache[$variance][$id][$bound_key] ?? ($bounded_cache[$variance][$id][$bound_key] = new self($id, false, $bound_union_type, $variance));
    }

    /**
     * @param bool $is_nullable
     * Set to true if the type should be nullable, else pass
     * false
     *
     * @return TemplateType
     * A new type that is a copy of this type but with the
     * given nullability value.
     */
    public function withIsNullable(bool $is_nullable): TemplateType
    {
        if ($is_nullable === $this->is_nullable) {
            return $this;
        }

        return self::instanceForId(
            $this->template_type_identifier,
            $is_nullable,
            $this->bound_union_type,
            $this->variance
        );
    }

    /**
     * @return string
     * The name associated with this type
     */
    public function getName(): string
    {
        return $this->template_type_identifier;
    }

    /**
     * @return string
     * A string representation of this type in FQSEN form.
     * @override
     */
    public function asFQSENString(): string
    {
        return $this->template_type_identifier;
    }

    /**
     * @return string
     * The namespace associated with this type
     */
    public function getNamespace(): string
    {
        return '';
    }

    /**
     * Returns the declared constraint for this template type, if any.
     */
    public function getBoundUnionType(): ?UnionType
    {
        return $this->bound_union_type;
    }

    /**
     * Whether this template type declares a constraint.
     */
    public function hasBound(): bool
    {
        return $this->bound_union_type !== null && !$this->bound_union_type->isEmpty();
    }

    /**
     * Returns the variance mode (one of the VARIANCE_* constants).
     */
    public function getVariance(): int
    {
        return $this->variance;
    }

    /**
     * Returns true if this template type is declared covariant.
     */
    public function isCovariant(): bool
    {
        return $this->variance === self::VARIANCE_COVARIANT;
    }

    /**
     * Returns true if this template type is declared contravariant.
     */
    public function isContravariant(): bool
    {
        return $this->variance === self::VARIANCE_CONTRAVARIANT;
    }

    /**
     * @override
     * Returns true if this template type's bound is array-like.
     * If no bound is declared, we conservatively return true since the template
     * could be instantiated with an array-like type.
     */
    public function isArrayLike(CodeBase $code_base): bool
    {
        if (!$this->bound_union_type || $this->bound_union_type->isEmpty()) {
            return true; // Conservative: unknown template could be array-like
        }
        return $this->bound_union_type->hasArrayLike($code_base);
    }

    /**
     * @override
     * Returns true if this template type's bound is iterable.
     * If no bound is declared, we conservatively return true since the template
     * could be instantiated with an iterable type.
     */
    public function isIterable(CodeBase $code_base): bool
    {
        if (!$this->bound_union_type || $this->bound_union_type->isEmpty()) {
            return true;
        }
        return $this->bound_union_type->hasIterable($code_base);
    }

    /**
     * @override
     * Returns true if this template type's bound is an array or ArrayAccess subtype.
     * If no bound is declared, we conservatively return true since the template
     * could be instantiated with such a type.
     */
    public function isArrayOrArrayAccessSubType(CodeBase $code_base): bool
    {
        if (!$this->bound_union_type || $this->bound_union_type->isEmpty()) {
            return true;
        }
        foreach ($this->bound_union_type->getTypeSet() as $type) {
            if ($type->isArrayOrArrayAccessSubType($code_base)) {
                return true;
            }
        }
        return false;
    }

    public function isObject(): bool
    {
        // Return true because we don't know, it may or may not be an object.
        // Not sure if this will be called.
        return false;
    }

    public function isObjectWithKnownFQSEN(): bool
    {
        // We have a template type ID, not an fqsen
        return false;
    }

    public function isPossiblyObject(): bool
    {
        return true;
    }

    /**
     * Returns true for `T` and `T[]` and `\MyClass<T>`, but not `\MyClass<\OtherClass>`
     *
     * Overridden in subclasses.
     */
    public function hasTemplateTypeRecursive(): bool
    {
        return true;
    }

    /**
     * @unused-param $code_base
     */
    public function getTemplateParameterTypeMap(CodeBase $code_base, bool $omit_missing = false): array
    {
        if (!$omit_missing) {
            return [
                $this->template_type_identifier => UnionType::empty()
            ];
        }
        return [
            $this->template_type_identifier => $this->asPHPDocUnionType()
        ];
    }

    /**
     * @param array<string,UnionType> $template_parameter_type_map
     * A map from template type identifiers to concrete types
     *
     * @return UnionType
     * This UnionType with any template types contained herein
     * mapped to concrete types defined in the given map.
     */
    public function withTemplateParameterTypeMap(
        array $template_parameter_type_map
    ): UnionType {
        $type = $template_parameter_type_map[$this->template_type_identifier] ?? $this->asPHPDocUnionType();
        if ($this->is_nullable) {
            return $type->withIsNullable(true);
        }
        return $type;
    }

    /**
     * Combine two closures that generate union types
     * @param ?Closure(mixed, Context):UnionType $left
     * @param ?Closure(mixed, Context):UnionType $right
     * @return ?Closure(mixed, Context):UnionType
     */
    public static function combineParameterClosures(?Closure $left, ?Closure $right): ?Closure
    {
        if (!$left) {
            return $right;
        }
        if (!$right) {
            return $left;
        }

        /**
         * @param mixed $params
         */
        return static function (mixed $params, Context $context) use ($left, $right): UnionType {
            return $left($params, $context)->withUnionType($right($params, $context));
        };
    }

    /**
     * Returns the types of the template types of the class of a method that were substituted in this method
     * (for a method of a class with `(at)extends Collection<Delivery>`, or called on a `Collection<Delivery>`)
     *
     * @return array<string,UnionType>
     */
    public static function getTemplateParameterTypeMapForFunction(FunctionInterface $function): array
    {
        return $function instanceof Method ? $function->getTemplateSpecializationMap() : [];
    }

    /**
     * Returns the bound of a template type of a function or method, with the types of the template types of the class
     * of a method that were substituted in it (`(at)template T of TElement` in a class with `(at)extends Collection<Delivery>`).
     */
    public static function boundForFunction(UnionType $bound, FunctionInterface $function): UnionType
    {
        if ($function instanceof Method && $bound->hasTemplateTypeRecursive()) {
            $template_type_map = $function->getTemplateSpecializationMap();
            if ($template_type_map) {
                return $bound->withTemplateParameterTypeMap($template_type_map);
            }
        }
        return $bound;
    }

    /**
     * Checks whether an instantiated template argument union satisfies a declared bound.
     *
     * @param array<string,bool> $seen_template_names used to prevent infinite recursion when templates reference each other
     * @param array<string,UnionType> $template_type_map the known types of template types that the bound may refer to
     * (the template types of the class of a method, see getTemplateParameterTypeMapForFunction())
     */
    public static function unionTypeSatisfiesBound(
        CodeBase $code_base,
        UnionType $actual,
        UnionType $bound,
        array $seen_template_names = [],
        array $template_type_map = []
    ): bool {
        if ($bound->isEmpty()) {
            return true;
        }
        if ($actual->isEmpty()) {
            // The actual type couldn't be inferred (e.g. untyped argument),
            // so don't treat it as a violation. Other checks (e.g. PossiblyUndeclaredVariable)
            // already cover cases where a value may be undefined.
            return true;
        }
        // Allow mixed types to satisfy bounds (consistent with regular type checking).
        // Mixed could be compatible with any type at runtime, so we don't warn.
        // This minimizes false positives when type information is unavailable.
        if ($actual->hasMixedOrNonEmptyMixedType()) {
            return true;
        }
        // Any type satisfies `of mixed` (`(at)template TReturn of mixed`), including a template type without a bound.
        if (self::boundIsMixed($bound)) {
            return true;
        }
        $bound_template_types = [];
        if ($bound->hasTemplateTypeRecursive()) {
            // The bound refers to another template type (`(at)template TValue of TException|class-string<TException>|string`)
            // that the caller did not replace with its type: use the bound of that template type instead.
            foreach ($bound->getTypeSet() as $bound_type) {
                if ($bound_type instanceof self) {
                    // (Only a template type that is a member of the bound, not one in `TItem[]`)
                    $bound_template_types[] = $bound_type;
                }
            }
            $bound_without_templates = self::boundWithTemplateTypesReplacedByTheirBounds($bound, $template_type_map);
            if ($bound_without_templates === null) {
                // A member of the bound is a template type without a bound, which can be any type.
                return true;
            }
            $bound = $bound_without_templates;
            if ($bound->isEmpty() || self::boundIsMixed($bound)) {
                return true;
            }
        }

        foreach ($actual->getTypeSet() as $type) {
            if ($type instanceof self) {
                $name = $type->getName();
                if ($bound_template_types && self::isMemberOfBound($type, $bound_template_types)) {
                    // `TElement` for `(at)template T of TElement`
                    continue;
                }
                if (isset($seen_template_names[$name])) {
                    // Avoid infinite recursion; assume satisfied if already checked.
                    continue;
                }
                $template_bound = $type->getBoundUnionType();
                if ($template_bound === null || $template_bound->isEmpty()) {
                    return false;
                }
                $seen_template_names[$name] = true;
                if (!self::unionTypeSatisfiesBound($code_base, $template_bound, $bound, $seen_template_names, $template_type_map)) {
                    return false;
                }
                unset($seen_template_names[$name]);
                continue;
            }

            if ($type instanceof IntersectionType) {
                // `T&Workflow` is a subtype of each of its parts: it satisfies the bound if one of them does.
                foreach ($type->getTypeParts() as $part) {
                    if (self::unionTypeSatisfiesBound($code_base, $part->asPHPDocUnionType(), $bound, $seen_template_names, $template_type_map)) {
                        continue 2;
                    }
                }
            }

            if ($type instanceof ClassStringType) {
                $class_union_type = $type->getClassUnionType();
                if (!$class_union_type->isEmpty()) {
                    if (self::unionTypeSatisfiesBound($code_base, $class_union_type, $bound, $seen_template_names, $template_type_map)) {
                        continue;
                    }
                    // Fall through to the generic check below if the class-string itself may still match.
                } elseif (self::boundAcceptsAnyObject($bound)) {
                    // A bare class-string is compatible with a constraint of plain "object" (or nullable object).
                    continue;
                }
            }

            if (!$type->asPHPDocUnionType()->canCastToUnionType($bound, $code_base)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns $union_type with each template type in it replaced by the bound of that template type
     * (with the template types of the class of a method replaced by their types in the method's class),
     * or null if a member of $union_type is a template type that can be any type.
     *
     * This is used to check the declared type of a parameter outside of the function, e.g. `TList` for
     * `(at)template TList of array<T>|null` is checked as `array<T's bound>|null`.
     */
    public static function unionTypeWithTemplateTypesReplacedByBounds(UnionType $union_type, FunctionInterface $function): ?UnionType
    {
        if (!$union_type->hasTemplateTypeRecursive()) {
            return $union_type;
        }
        return self::boundWithTemplateTypesReplacedByTheirBounds($union_type, self::getTemplateParameterTypeMapForFunction($function));
    }

    /**
     * Whether the bound has the type `mixed` (or `?mixed`), which any type satisfies (not `non-empty-mixed` or `non-null-mixed`)
     */
    private static function boundIsMixed(UnionType $bound): bool
    {
        foreach ($bound->getTypeSet() as $type) {
            if (\get_class($type) === MixedType::class) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the bound with each template type in it replaced by the bound of that template type
     * (`TException|class-string<TException>` for `(at)template TException of \Throwable` is `\Throwable|class-string<\Throwable>`),
     * or by its type in $known_template_type_map, or by `mixed` if it has no bound.
     * Returns null if a member of the bound can be any type.
     *
     * @param array<string,UnionType> $known_template_type_map the known types of template types
     * @param array<string,true> $path the template types whose bounds are being replaced (for bounds that refer to themselves)
     */
    private static function boundWithTemplateTypesReplacedByTheirBounds(UnionType $bound, array $known_template_type_map = [], array $path = []): ?UnionType
    {
        $template_type_map = [];
        foreach ($bound->getTypesRecursively() as $type) {
            if (!($type instanceof self) || isset($template_type_map[$type->template_type_identifier])) {
                continue;
            }
            $name = $type->template_type_identifier;
            $known_type = $known_template_type_map[$name] ?? null;
            if ($known_type !== null && !$known_type->isEmpty() && !isset($path[$name])) {
                // The type of a template type of the class of the method (`TElement` of `Collection<Delivery>`)
                $template_bound = $known_type->hasTemplateTypeRecursive()
                    ? self::boundWithTemplateTypesReplacedByTheirBounds($known_type, $known_template_type_map, $path + [$name => true])
                    : $known_type;
            } elseif ($type->bound_union_type !== null && !$type->bound_union_type->isEmpty() && !isset($path[$name])) {
                $template_bound = $type->bound_union_type;
                if ($template_bound->hasTemplateTypeRecursive()) {
                    $template_bound = self::boundWithTemplateTypesReplacedByTheirBounds($template_bound, $known_template_type_map, $path + [$name => true]);
                }
            } else {
                // A template type without a bound (or one that is in its own bound) can be any type:
                // `mixed` in its place keeps the structure around it (`T[]` is `mixed[]`, not anything).
                $template_bound = null;
            }
            $template_type_map[$name] = $template_bound ?? MixedType::instance(false)->asPHPDocUnionType();
        }
        foreach ($bound->getTypeSet() as $type) {
            if ($type instanceof self && self::boundIsMixed($template_type_map[$type->template_type_identifier])) {
                // The bound is or has a member that can be any type.
                return null;
            }
        }
        return $bound->withTemplateParameterTypeMap($template_type_map);
    }

    /**
     * Whether the template type $type is one of the template types that are members of a bound (the same template type,
     * not another one with the same name, such as a template type of the caller)
     *
     * @param list<TemplateType> $bound_template_types
     */
    private static function isMemberOfBound(TemplateType $type, array $bound_template_types): bool
    {
        foreach ($bound_template_types as $bound_type) {
            if ($type === $bound_type || ($bound_type->is_nullable && $type === $bound_type->withIsNullable(false))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if the bound is effectively "object" (optionally nullable),
     * meaning any object-like class-string should be accepted.
     */
    private static function boundAcceptsAnyObject(UnionType $bound): bool
    {
        $has_object = false;
        foreach ($bound->getTypeSet() as $type) {
            if ($type instanceof ObjectType) {
                $has_object = true;
                continue;
            }
            if ($type instanceof NullType) {
                continue;
            }
            return false;
        }
        return $has_object;
    }

    /**
     * @unused-param $code_base
     * @param TemplateType $template_type the template type that this union type is being searched for.
     *
     * @return ?Closure(UnionType, Context):UnionType a closure to map types to the template type wherever it was in the original union type
     */
    public function getTemplateTypeExtractorClosure(CodeBase $code_base, TemplateType $template_type): ?Closure
    {
        // For `@param T $param`, if passed a union type such as `int`, then `T` must be `int|false`
        if ($this === $template_type) {
            return static function (UnionType $type, Context $_): UnionType {
                return $type;
            };
        }
        // For `@param ?T $param`, if passed `?int|false`, then `T` must be `int|false`
        if ($this->withIsNullable(false) === $template_type) {
            return static function (UnionType $type, Context $_): UnionType {
                return $type->withIsNullable(false);
            };
        }
        // Overridden in subclasses
        return null;
    }

    /**
     * @override
     */
    public function canUseInRealSignature(): bool
    {
        return false;
    }

    /**
     * @unused-param $code_base
     * @unused-param $context
     * @unused-param $other
     */
    public function canCastToDeclaredType(CodeBase $code_base, Context $context, Type $other): bool
    {
        if (!$this->bound_union_type || $this->bound_union_type->isEmpty()) {
            return true;
        }
        // NOTE: UnionType::canCastToDeclaredType() iterates over target types one at a time
        // and returns true on any match, so this uses "bound ∩ target non-empty" semantics
        // rather than full-subtyping. Full subtyping is enforced by canCastToAnyTypeInSet()
        // via the main canCastToUnionType() path.
        return $this->bound_union_type->canCastToUnionType($other->asPHPDocUnionType(), $code_base);
    }

    /**
     * @param list<Type> $target_type_set
     */
    public function canCastToAnyTypeInSet(array $target_type_set, CodeBase $code_base): bool
    {
        if (!$this->bound_union_type || $this->bound_union_type->isEmpty()) {
            return parent::canCastToAnyTypeInSet($target_type_set, $code_base);
        }
        // T (of Bound) can always be passed where the same T is expected, e.g. T to ?T.
        if ($this->canCastToSameTemplateInSet($target_type_set, $code_base, false)) {
            return true;
        }
        // A nullable bounded template cannot cast to a set of non-null-accepting targets.
        if ($this->is_nullable && !NullType::instance(false)->canCastToAnyTypeInSet($target_type_set, $code_base)) {
            return false;
        }
        // T of Bound casts to the target union if every type in the bound
        // can cast to at least one type in the target set.
        foreach ($this->bound_union_type->getTypeSet() as $bound_type) {
            if ($bound_type instanceof NullType && $this->boundHasNonNullType()) {
                // `T of array|null` may be instantiated without null, and Phan can't narrow the template type itself
                // when null is ruled out (`if ($x === null) { return; }`), so the `null` of the bound is not checked.
                // (`?T` is still checked against targets that do not accept null, above)
                continue;
            }
            if (!$bound_type->canCastToAnyTypeInSet($target_type_set, $code_base)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<Type> $target_type_set
     */
    public function canCastToAnyTypeInSetWithoutConfig(array $target_type_set, CodeBase $code_base): bool
    {
        if (!$this->bound_union_type || $this->bound_union_type->isEmpty()) {
            // Preserve prior permissive behavior for unbounded templates in strict (without-config) casts:
            // templates with no declared bound are treated as acceptable, matching earlier Phan releases.
            return true;
        }
        // T (of Bound) can always be passed where the same T is expected, e.g. T to ?T.
        if ($this->canCastToSameTemplateInSet($target_type_set, $code_base, true)) {
            return true;
        }
        // A nullable bounded template cannot cast to a set of non-null-accepting targets.
        if ($this->is_nullable && !NullType::instance(false)->canCastToAnyTypeInSetWithoutConfig($target_type_set, $code_base)) {
            return false;
        }
        // T of Bound casts to the target union if every type in the bound
        // can cast to at least one type in the target set.
        foreach ($this->bound_union_type->getTypeSet() as $bound_type) {
            if ($bound_type instanceof NullType && $this->boundHasNonNullType()) {
                // `T of array|null` may be instantiated without null, and Phan can't narrow the template type itself
                // when null is ruled out (`if ($x === null) { return; }`), so the `null` of the bound is not checked.
                // (`?T` is still checked against targets that do not accept null, above)
                continue;
            }
            if (!$bound_type->canCastToAnyTypeInSetWithoutConfig($target_type_set, $code_base)) {
                return false;
            }
        }
        return true;
    }

    private function boundHasNonNullType(): bool
    {
        foreach ($this->bound_union_type?->getTypeSet() ?? [] as $type) {
            if (!$type instanceof NullType) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if $target_type_set contains this same template type (ignoring nullability)
     * and this type's nullability is accepted by that target.
     *
     * Without this, a bounded `T` would be compared bound-by-bound against the target set,
     * and `T of Foo` would fail to cast to `?T` because `Foo` cannot cast to a TemplateType.
     *
     * @param list<Type> $target_type_set
     */
    private function canCastToSameTemplateInSet(array $target_type_set, CodeBase $code_base, bool $without_config): bool
    {
        foreach ($target_type_set as $target_type) {
            if (!($target_type instanceof self) || $target_type->template_type_identifier !== $this->template_type_identifier) {
                continue;
            }
            if ($target_type->withIsNullable(false) !== $this->withIsNullable(false)) {
                // Same name but a different bound or variance (e.g. a shadowing method-level template).
                continue;
            }
            // Type::canCastToType() handles nullability (including null_casts_as_any_type) and
            // returns true once the non-nullable instances are identical.
            if ($without_config ? parent::canCastToTypeWithoutConfig($target_type, $code_base) : parent::canCastToType($target_type, $code_base)) {
                return true;
            }
        }
        return false;
    }

    public function isPossiblyFalsey(): bool
    {
        return true;
    }

    public function isAlwaysTruthy(): bool
    {
        return false;
    }

    public function isPossiblyNumeric(): bool
    {
        return true;
    }

    /**
     * Returns true if this could include the type `true`
     * (e.g. for `mixed`, `bool`, etc.)
     */
    public function isPossiblyTrue(): bool
    {
        return true;
    }

    /**
     * Returns true for types such as `mixed`, `bool`, `false`
     */
    public function isPossiblyFalse(): bool
    {
        return true;
    }

    /**
     * @override
     * Returns true if this template type could be nullable.
     * If the template has a non-nullable bound, it can't be null.
     * If unbounded, we conservatively return true.
     */
    public function isNullable(): bool
    {
        if ($this->is_nullable) {
            return true;
        }
        if (!$this->bound_union_type || $this->bound_union_type->isEmpty()) {
            return true; // Conservative: unknown template could be null
        }
        return $this->bound_union_type->containsNullable();
    }

    public function isNullableLabeled(): bool
    {
        return $this->is_nullable;
    }

    /**
     * @unused-param $other
     * @unused-param $code_base
     */
    public function weaklyOverlaps(Type $other, CodeBase $code_base): bool
    {
        return true;
    }

    /**
     * Template types are placeholders that will be resolved at call time.
     * They should be considered compatible with the declared signature type because:
     *
     * 1. The signature itself provides a runtime constraint on what the template can be
     * 2. Template constraints (e.g. "template SomeType of SomeClass") are semantic documentation
     *    rather than strict type bounds that Phan can verify at declaration time
     * 3. Actual type safety is enforced when the template is instantiated
     *
     * This prevents false positives for valid patterns like when a template type constrained
     * to object is used with an object signature.
     *
     * @param UnionType $union_type the real signature type to check against
     * @param Context $context
     * @param CodeBase $code_base
     * @return bool true since template types are compatible with signature constraints
     *
     * @unused-param $union_type
     * @unused-param $context
     * @unused-param $code_base
     * @override
     */
    public function isExclusivelyNarrowedFormOrEquivalentTo(
        UnionType $union_type,
        Context $context,
        CodeBase $code_base
    ): bool {
        // Template types are placeholders resolved at call time.
        // The signature provides the constraint, so always allow it.
        return true;
    }
}

<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\Node;
use Phan\AST\ASTReverter;
use Phan\CodeBase;
use Phan\Config;
use Phan\Exception\CodeBaseException;
use Phan\Exception\RecursionDepthException;
use Phan\Issue;
use Phan\IssueFixSuggester;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\Comment\Parameter as CommentParameter;
use Phan\Language\Element\Flags;
use Phan\Language\Element\Func;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Element\Method;
use Phan\Language\Element\Parameter;
use Phan\Language\Element\Property;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedPropertyName;
use Phan\Language\Type;
use Phan\Language\Type\IterableType;
use Phan\Language\Type\MixedType;
use Phan\Language\Type\NullType;
use Phan\Language\Type\StaticOrSelfType;
use Phan\Language\Type\TemplateType;
use Phan\Language\UnionType;

use function array_merge;
use function strcasecmp;

/**
 * Analyzer of the parameters of function/closure/method signatures.
 *
 * This will modify union types of parameter declarations based on available information
 * such as inheritance, parameter defaults, etc.
 *
 * This will also warn if inherited parameters are invalid.
 *
 * (Depends on configuration settings)
 */
class ParameterTypesAnalyzer
{

    /**
     * Check function, closure, and method parameters to make sure they're valid
     *
     * This will also warn if method parameters are incompatible with the parameters of ancestor methods.
     *
     * @param int $emit_only_checks EmitOnlyChecks::SKIP to only make the changes to $method that the rest of the analysis reads
     *                              (narrowed and inherited phpdoc types, output references, (at)phan-pure), without the checks
     *                              that only emit issues about $method (for elements declared in files excluded from analysis).
     */
    public static function analyzeParameterTypes(
        CodeBase $code_base,
        FunctionInterface $method,
        int $emit_only_checks = EmitOnlyChecks::RUN
    ): void {
        if (self::analyzeParameterTypesOfDeclaration($code_base, $method, $emit_only_checks)) {
            self::analyzeParameterTypesOfOverrides($code_base, $method, $emit_only_checks);
        }
    }

    /**
     * The first part of analyzeParameterTypes(), which only depends on the declaration of $method:
     * narrows the parameter types to the phpdoc types, and checks the parameters.
     * (Analysis\CloneReplay may replay this for inherited methods)
     *
     * @return bool false if this was aborted by a RecursionDepthException (then analyzeParameterTypes() skips the second part)
     */
    public static function analyzeParameterTypesOfDeclaration(
        CodeBase $code_base,
        FunctionInterface $method,
        int $emit_only_checks
    ): bool {
        try {
            if (Config::getValue('check_docblock_signature_param_type_match')) {
                // This narrows the parameter types to the phpdoc types (and emits issues if they're incompatible)
                self::analyzeParameterTypesDocblockSignaturesMatch($code_base, $method);
            }

            self::checkParameters($code_base, $method, $emit_only_checks);
        } catch (RecursionDepthException) {
            return false;
        }
        return true;
    }

    /**
     * The second part of analyzeParameterTypes(): checks the signature of $method against the methods it overrides
     * (inheriting phpdoc types from them), and checks the return type.
     */
    public static function analyzeParameterTypesOfOverrides(
        CodeBase $code_base,
        FunctionInterface $method,
        int $emit_only_checks
    ): void {
        try {
            self::analyzeParameterTypesOfOverridesInner($code_base, $method, $emit_only_checks);
        } catch (RecursionDepthException) {
        }
    }

    private static function hasNonInterfaceAncestorOverride(CodeBase $code_base, Method $method): bool
    {
        try {
            foreach ($method->getOverriddenMethods($code_base) as $overridden_method) {
                if (!$overridden_method->getClass($code_base)->isInterface()) {
                    return true;
                }
            }
        } catch (CodeBaseException) {
            // Ignore - fallback to false
        }
        return false;
    }

    /**
     * @see analyzeParameterTypesOfOverrides
     */
    private static function analyzeParameterTypesOfOverridesInner(
        CodeBase $code_base,
        FunctionInterface $method,
        int $emit_only_checks
    ): void {
        if ($method instanceof Method) {
            $clone_source = $method->getCloneSource();
            // (A copy that overrides methods of its own class's ancestors inherits from those in analyzeOverrideSignature(),
            // which include the methods its source inherited from, and may narrow them: `CoreOrderInterface::getItems()`.)
            if ($clone_source !== null && !$method->isOverride()) {
                if ($clone_source->getParamOutTypeMap()) {
                    self::inheritParamOutTypesFromCloneSource($code_base, $method, $clone_source);
                }
                $offsets = $clone_source->getInheritedPHPDocTypeOffsets();
                if ($offsets !== null) {
                    // The method this was cloned from inherited phpdoc types after this copy was created
                    // (from an interface, through the abstract class that this class extends)
                    $class = $method->getClass($code_base);
                    $link_target = isset($offsets[-1]) ? $method->getReturnTypeLink() : null;
                    $method->inheritPHPDocTypesFromCloneSource(
                        $code_base,
                        $clone_source,
                        self::getCloneSourceTemplateParameterTypeMap($code_base, $class, $clone_source),
                        $offsets,
                        // The copy uses the return type of $link_target (a method without a return type): map that with the
                        // bounds of the template types that this class does not give a type, too.
                        $link_target ? self::getCloneSourceTemplateParameterTypeMap($code_base, $class, $link_target) : []
                    );
                }
            }
            $generic_class = null;
            if ($method->getName() === '__construct' && !$method->isFakeConstructor()) {
                // (A class without a constructor reports the template types that can't be inferred at each instantiation:
                // whether a placeholder constructor was created before this is analyzed does not matter)
                $class = $method->getClass($code_base);
                if ($class->isGeneric()) {
                    $class->hydrate($code_base);
                    $generic_class = $class;
                }
            }
            self::analyzeOverrideSignature($code_base, $method, $emit_only_checks);
            // Call this to emit any warnings about missing template params.
            // After analyzeOverrideSignature(): the parameters of the constructor may have inherited the template types
            // of the parent constructor's parameters with (at)inheritDoc (#5631).
            $generic_class?->getGenericConstructorBuilder($code_base);
        }

        if ($emit_only_checks === EmitOnlyChecks::RUN) {
            self::checkReturnTypeCombination($code_base, $method);
        } elseif ($emit_only_checks === EmitOnlyChecks::VERIFY) {
            EmitOnlyChecks::verify($method, 'ParameterTypesAnalyzer::checkReturnTypeCombination()', static function () use ($code_base, $method): void {
                self::checkReturnTypeCombination($code_base, $method);
            });
        } elseif (EmitOnlyChecks::containsIntersectionType($method->getUnionType())) {
            // The impossible-combination check of an intersection type hydrates the classes it refers to, so it is not skipped.
            self::checkReturnTypeCombination($code_base, $method);
        }
    }

    /**
     * Check the parameters of $method: the order of (at)param in the doc comment, promotion modifiers, impossible types,
     * required parameters after optional ones, default values, and the classes used in the parameter types.
     *
     * With EmitOnlyChecks::SKIP, the classes used in a parameter type are still looked up the first time the type is seen,
     * because this loads internal classes (see EmitOnlyChecks::modeForClassLookup()).
     */
    private static function checkParameters(
        CodeBase $code_base,
        FunctionInterface $method,
        int $emit_only_checks
    ): void {
        if ($emit_only_checks === EmitOnlyChecks::RUN) {
            self::checkCommentParametersAreInOrder($code_base, $method);
        } elseif ($emit_only_checks === EmitOnlyChecks::VERIFY) {
            EmitOnlyChecks::verify($method, 'ParameterTypesAnalyzer::checkCommentParametersAreInOrder()', static function () use ($code_base, $method): void {
                self::checkCommentParametersAreInOrder($code_base, $method);
            });
        }

        // Look at each parameter to make sure their types
        // are valid
        $is_optional_seen = false;
        foreach ($method->getParameterList() as $i => $parameter) {
            if ($emit_only_checks === EmitOnlyChecks::RUN || EmitOnlyChecks::containsIntersectionType($parameter->getUnionType())) {
                // The impossible-combination check of an intersection type hydrates the classes it refers to
                // (see EmitOnlyChecks::containsIntersectionType()), so it is not skipped.
                self::checkParameterDeclaration($code_base, $method, $i, $parameter, $is_optional_seen);
            } elseif ($emit_only_checks === EmitOnlyChecks::VERIFY) {
                EmitOnlyChecks::verify($method, 'ParameterTypesAnalyzer::checkParameterDeclaration()', static function () use ($code_base, $method, $i, $parameter, $is_optional_seen): void {
                    self::checkParameterDeclaration($code_base, $method, $i, $parameter, $is_optional_seen);
                });
            }
            if ($parameter->isOptional()) {
                $is_optional_seen = true;
            }
            $lookup = EmitOnlyChecks::modeForClassLookup($emit_only_checks, $method instanceof Method ? 'method parameter' : 'function parameter', $parameter->getUnionType());
            if ($lookup === EmitOnlyChecks::RUN) {
                self::checkParameterTypeClassesExist($code_base, $method, $parameter);
            } elseif ($lookup === EmitOnlyChecks::VERIFY) {
                EmitOnlyChecks::verify($method, 'ParameterTypesAnalyzer::checkParameterTypeClassesExist()', static function () use ($code_base, $method, $parameter): void {
                    self::checkParameterTypeClassesExist($code_base, $method, $parameter);
                });
            }
        }
        foreach ($method->getRealParameterList() as $parameter) {
            if ($emit_only_checks === EmitOnlyChecks::RUN) {
                self::checkRealParameterDefault($code_base, $method, $parameter);
            } elseif ($emit_only_checks === EmitOnlyChecks::VERIFY) {
                EmitOnlyChecks::verify($method, 'ParameterTypesAnalyzer::checkRealParameterDefault()', static function () use ($code_base, $method, $parameter): void {
                    self::checkRealParameterDefault($code_base, $method, $parameter);
                });
            }
            $lookup = EmitOnlyChecks::modeForClassLookup($emit_only_checks, 'real parameter', $parameter->getUnionType());
            if ($lookup === EmitOnlyChecks::RUN) {
                self::checkRealParameterTypeIsNotTrait($code_base, $method, $parameter);
            } elseif ($lookup === EmitOnlyChecks::VERIFY) {
                EmitOnlyChecks::verify($method, 'ParameterTypesAnalyzer::checkRealParameterTypeIsNotTrait()', static function () use ($code_base, $method, $parameter): void {
                    self::checkRealParameterTypeIsNotTrait($code_base, $method, $parameter);
                });
            }
        }
    }

    /**
     * Emit issues about promotion modifiers on parameters of non-constructors, impossible parameter types
     * and required parameters after optional parameters.
     */
    private static function checkParameterDeclaration(
        CodeBase $code_base,
        FunctionInterface $method,
        int $i,
        Parameter $parameter,
        bool $is_optional_seen
    ): void {
        if ($parameter->getFlags() & Parameter::PARAM_MODIFIER_FLAGS) {
            if ($method instanceof Method && strcasecmp($method->getName(), '__construct') === 0) {
            } else {
                // emit an InvalidNode warning for non-constructors (closures, global functions, other methods)
                Issue::maybeEmit(
                    $code_base,
                    $parameter->createContext($method),
                    Issue::InvalidNode,
                    $parameter->getFileRef()->getLineNumberStart(),
                    "Cannot use constructor property promotion modifier on parameter $parameter of non-constructor " . $method->getRepresentationForIssue(true)
                );
            }
        }
        // @phan-suppress-next-line PhanPluginUseReturnValueKnown
        $parameter->getUnionType()->checkImpossibleCombination($code_base, $parameter->createContext($method));

        if ($is_optional_seen && !$parameter->isOptional()) {
            Issue::maybeEmit(
                $code_base,
                $method->getContext(),
                Issue::ParamReqAfterOpt,
                $parameter->getFileRef()->getLineNumberStart(),
                '(' . $parameter->toStubString() . ')',
                '(' . $method->getParameterList()[$i - 1]->toStubString() . ')'
            );
        }
    }

    /**
     * Emit issues if the classes used in the type of $parameter are undeclared or declared more than once,
     * or if a static method uses template types it does not declare.
     */
    private static function checkParameterTypeClassesExist(
        CodeBase $code_base,
        FunctionInterface $method,
        Parameter $parameter
    ): void {
        // Look at each type in the parameter's Union Type
        foreach ($parameter->getUnionType()->getReferencedClasses() as $outer_type => $type) {
            // If it's a reference to self, its OK
            // (including in closures declared in a trait, where `self` is left unresolved and refers to the class using the trait)
            if ($type instanceof StaticOrSelfType && ($method instanceof Method || ($method instanceof Func && $method->isClosure() && $method->getContext()->isInClassScope()))) {
                continue;
            }

            if ($type instanceof TemplateType) {
                if ($method instanceof Method) {
                    if ($method->isStatic() && !$method->declaresTemplateTypeInComment($type) && !$method->isStaticMethodOfClassThatIsInherited($code_base)) {
                        Issue::maybeEmit(
                            $code_base,
                            $method->getContext(),
                            Issue::TemplateTypeStaticMethod,
                            $parameter->getFileRef()->getLineNumberStart(),
                            (string)$method->getFQSEN()
                        );
                    }
                }
            } else {
                // Make sure the class exists
                $type_fqsen = FullyQualifiedClassName::fromType($type);
                if (!$code_base->hasClassWithFQSEN($type_fqsen)) {
                    Issue::maybeEmitWithParameters(
                        $code_base,
                        $method->getContext(),
                        Issue::UndeclaredTypeParameter,
                        $parameter->getFileRef()->getLineNumberStart(),
                        [$parameter->getName(), (string)$outer_type],
                        IssueFixSuggester::suggestSimilarClass(
                            $code_base,
                            $method->getContext(),
                            $type_fqsen,
                            null,
                            IssueFixSuggester::DEFAULT_CLASS_SUGGESTION_PREFIX,
                            IssueFixSuggester::CLASS_SUGGEST_CLASSES_AND_TYPES
                        )
                    );
                } elseif ($code_base->mayHaveAlternatesOfClass($type_fqsen) && $code_base->hasClassWithFQSEN($type_fqsen->withAlternateId(1))) {
                    UnionType::emitRedefinedClassReferenceWarning(
                        $code_base,
                        (clone($method->getContext()))->withLineNumberStart($parameter->getFileRef()->getLineNumberStart()),
                        $type_fqsen
                    );
                }
            }
        }
    }

    /**
     * Emit an issue if the default value of $parameter is null but its real type is not nullable
     * @param Parameter $parameter a parameter from getRealParameterList()
     */
    private static function checkRealParameterDefault(
        CodeBase $code_base,
        FunctionInterface $method,
        Parameter $parameter
    ): void {
        if ($parameter->hasDefaultValue()) {
            $default_node = $parameter->getDefaultValue();
            if ($default_node instanceof Node &&
                    !$parameter->getUnionType()->containsNullableOrIsEmpty() &&
                    $parameter->getDefaultValueType()->isNull()) {
                // @phan-suppress-next-next-line PhanPartialTypeMismatchArgumentInternal
                if (!($default_node->kind === ast\AST_CONST &&
                        \strtolower($default_node->children['name']->children['name'] ?? '') === 'null')) {
                    Issue::maybeEmit(
                        $code_base,
                        $method->getContext(),
                        Issue::CompatibleDefaultEqualsNull,
                        $default_node->lineno,
                        ASTReverter::toShortString($default_node),
                        $parameter->getUnionType() . ' $' . $parameter->getName()
                    );
                }
            }
        }
    }

    /**
     * Emit an issue if the real type of $parameter is a trait
     * @param Parameter $parameter a parameter from getRealParameterList()
     */
    private static function checkRealParameterTypeIsNotTrait(
        CodeBase $code_base,
        FunctionInterface $method,
        Parameter $parameter
    ): void {
        foreach ($parameter->getUnionType()->getUniqueFlattenedTypeSet() as $type) {
            if (!$type->isObjectWithKnownFQSEN()) {
                continue;
            }
            $type_fqsen = FullyQualifiedClassName::fromType($type);
            if (!$code_base->hasClassWithFQSEN($type_fqsen)) {
                // We should have already warned
                continue;
            }
            $class = $code_base->getClassByFQSEN($type_fqsen);
            if ($class->isTrait()) {
                Issue::maybeEmit(
                    $code_base,
                    $method->getContext(),
                    Issue::TypeInvalidTraitParam,
                    $parameter->getFileRef()->getLineNumberStart(),
                    $method->getNameForIssue(),
                    $parameter->getName(),
                    $type_fqsen->__toString()
                );
            }
        }
    }

    /**
     * Emit an issue if the return type of $method (after inheriting phpdoc types) contains an impossible intersection type
     */
    private static function checkReturnTypeCombination(
        CodeBase $code_base,
        FunctionInterface $method
    ): void {
        // @phan-suppress-next-line PhanPluginUseReturnValueKnown this is invoked to emit issues
        $method->getUnionType()->checkImpossibleCombination($code_base, $method->getContext());
    }


    private static function checkCommentParametersAreInOrder(CodeBase $code_base, FunctionInterface $method): void
    {
        $comment = $method->getComment();
        if ($comment === null) {
            return;
        }
        $parameter_map = $comment->getParameterMap();
        if (\count($parameter_map) < 2) {
            // There have to be at least two comment parameters for the parameters to be out of order
            return;
        }
        $prev_index = -1;
        $prev_name = -1;
        $comment_parameter_map = $comment->getParameterMap();
        $expected_parameter_order = \array_flip(\array_keys($comment_parameter_map));
        foreach ($method->getParameterList() as $parameter) {
            $parameter_name = $parameter->getName();
            $parameter_index_in_comment = $expected_parameter_order[$parameter_name] ?? null;
            if ($parameter_index_in_comment === null) {
                continue;
            }
            if ($parameter_index_in_comment < $prev_index) {
                $comment_param = $comment_parameter_map[$parameter_name] ?? null;
                $line = $comment_param ? $comment_param->getLineno() : $method->getFileRef()->getLineNumberStart();
                Issue::maybeEmit(
                    $code_base,
                    $method->getContext(),
                    Issue::CommentParamOutOfOrder,
                    $line,
                    $prev_name,
                    $parameter_name
                );
                return;
            }
            $prev_name = $parameter_name;
            $prev_index = $parameter_index_in_comment;
        }
    }

    /**
     * Make sure signatures line up between methods and the
     * methods they override
     *
     * @see https://en.wikipedia.org/wiki/Liskov_substitution_principle
     */
    private static function analyzeOverrideSignature(
        CodeBase $code_base,
        Method $method,
        int $emit_only_checks
    ): void {
        if (!Config::getValue('analyze_signature_compatibility')) {
            return;
        }

        // Hydrate the class this method is coming from in
        // order to understand if it's an override or not
        $class = $method->getClass($code_base);
        $class->hydrate($code_base);

        // Check to see if the method is an override
        // $method->analyzeOverride($code_base);

        // Make sure we're actually overriding something
        // TODO(in another PR): check that signatures of magic methods are valid, if not done already (e.g. __get expects one param, most can't define return types, etc.)?
        $is_actually_override = $method->isOverride();

        if (!$is_actually_override) {
            self::checkNonOverrideCommentsForMode($code_base, $method, $class, $emit_only_checks);
            // For internal methods, check if they implement interface methods that are marked as pure
            // This is a heuristic for dead-code detection: if an interface method is pure,
            // the internal implementation is likely pure as well (issue #3864)
            if ($method->isPHPInternal() && !$method->isPure()) {
                self::inheritPureFromInterfaceMethods($code_base, $method, $class);
            }
            return;
        }

        // Get the method(s) that are being overridden
        // E.g. if the subclass, the parent class, and an interface the subclass implements implement a method,
        //      then this has to check two different overrides (Subclass overriding parent class, and subclass overriding abstract method in interface)
        try {
            $overridden_method_list = $method->getOverriddenMethods($code_base);
        } catch (CodeBaseException) {
            if (strcasecmp($method->getDefiningFQSEN()->getName(), $method->getFQSEN()->getName()) !== 0) {
                // Give up, this is probably a renamed trait method that overrides another trait method.
                return;
            }
            // TODO: Remove if no edge cases are seen.
            Issue::maybeEmit(
                $code_base,
                $method->getContext(),
                Issue::UnanalyzableInheritance,
                $method->getFileRef()->getLineNumberStart(),
                $method->getFQSEN()
            );
            return;
        }
        if ($method->isNewConstructor()) {
            // Clazz::getMethodByName() creates a placeholder constructor for a class without one when something asks for it
            // (the arguments of an attribute, the constructor of a generic class). It is not a declaration to inherit the
            // phpdoc types from: its union type is the class type, for `new`. A constructor that only overrides placeholders
            // overrides nothing (#5631).
            $overridden_method_list = \array_values(\array_filter(
                $overridden_method_list,
                static fn (Method $overridden_method): bool => !$overridden_method->isFakeConstructor()
            ));
            if (!$overridden_method_list) {
                self::checkNonOverrideCommentsForMode($code_base, $method, $class, $emit_only_checks);
                return;
            }
        }
        if ($method->isOverrideIntended() && self::hasOverrideAttribute($code_base, $method) && !self::hasRealOverriddenMethod($method, $overridden_method_list)) {
            // PHP 8.3+ checks #[\Override] against real methods: a method from an (at)method or (at)mixin tag does not count.
            if ($emit_only_checks === EmitOnlyChecks::RUN) {
                self::analyzeOverrideComment($code_base, $method, $class);
            } elseif ($emit_only_checks === EmitOnlyChecks::VERIFY) {
                EmitOnlyChecks::verify($method, 'ParameterTypesAnalyzer::analyzeOverrideComment()', static function () use ($code_base, $method, $class): void {
                    self::analyzeOverrideComment($code_base, $method, $class);
                });
            }
        }
        $processed_class_override = false;
        foreach ($overridden_method_list as $overridden_method) {
            $overridden_class = $overridden_method->getClass($code_base);
            if ($method->isFromPHPDoc() && $overridden_method->isPHPInternal() && $overridden_class->isInterface()) {
                if (self::hasNonInterfaceAncestorOverride($code_base, $method)) {
                    continue;
                }
            }
            if (!$overridden_class->isInterface()) {
                if ($overridden_class->isTrait()) {
                    // trait overrides should not suppress checking the actual parent class
                } elseif (!$overridden_method->isAbstract()) {
                    if ($processed_class_override) {
                        continue;
                    }
                    $processed_class_override = true;
                }
            }
            self::analyzeOverrideSignatureForOverriddenMethod($code_base, $method, $class, $overridden_method);
        }
    }

    /**
     * checkNonOverrideComments() in the mode $emit_only_checks: run it, verify that it would emit nothing, or skip it
     * (see EmitOnlyChecks)
     */
    private static function checkNonOverrideCommentsForMode(CodeBase $code_base, Method $method, Clazz $class, int $emit_only_checks): void
    {
        if ($emit_only_checks === EmitOnlyChecks::RUN) {
            self::checkNonOverrideComments($code_base, $method, $class);
        } elseif ($emit_only_checks === EmitOnlyChecks::VERIFY) {
            EmitOnlyChecks::verify($method, 'ParameterTypesAnalyzer::checkNonOverrideComments()', static function () use ($code_base, $method, $class): void {
                self::checkNonOverrideComments($code_base, $method, $class);
            });
        }
    }

    /**
     * True if $method has #[\Override] (the copy of a method in a class that inherits it or uses its trait does not have the attributes)
     */
    private static function hasOverrideAttribute(CodeBase $code_base, Method $method): bool
    {
        if ($method->hasOverrideAttribute()) {
            return true;
        }
        // (For a private or protected method from a trait, getDefiningFQSEN() is the class that uses the trait)
        $defining_fqsen = $method->getRealDefiningFQSEN();
        if ($defining_fqsen === $method->getFQSEN() || !$code_base->hasMethodWithFQSEN($defining_fqsen)) {
            return false;
        }
        return $code_base->getMethodByFQSEN($defining_fqsen)->hasOverrideAttribute();
    }

    /**
     * True if one of the methods is a declared method that is not private (not from an (at)method or (at)mixin tag)
     * and not the trait method that $method is a copy of
     * @param list<Method> $overridden_method_list
     */
    private static function hasRealOverriddenMethod(Method $method, array $overridden_method_list): bool
    {
        $source_fqsen = $method->getRealDefiningFQSEN();
        foreach ($overridden_method_list as $overridden_method) {
            if ($overridden_method->getRealDefiningFQSEN() === $source_fqsen) {
                continue;
            }
            if (!$overridden_method->isFromPHPDoc() && !$overridden_method->isPrivate()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Emit issues about (at)override and (at)inheritDoc in the doc comment of a method that does not override anything
     */
    private static function checkNonOverrideComments(CodeBase $code_base, Method $method, Clazz $class): void
    {
        if ($method->isOverrideIntended()) {
            self::analyzeOverrideComment($code_base, $method, $class);
        }
        self::analyzeInheritDocComment($code_base, $method, $class);
    }

    /**
     * For internal methods, inherit the pure flag from interface methods if available.
     * This is a heuristic: if an interface method is marked as @phan-pure,
     * the internal implementation is likely pure as well.
     *
     * @param CodeBase $code_base
     * @param Method $method the internal method
     * @param Clazz $class the class containing the method
     */
    private static function inheritPureFromInterfaceMethods(CodeBase $code_base, Method $method, Clazz $class): void
    {
        // Get all interfaces this class implements
        foreach ($class->getInterfaceFQSENList() as $interface_fqsen) {
            if (!$code_base->hasClassWithFQSEN($interface_fqsen)) {
                continue;
            }
            $interface = $code_base->getClassByFQSEN($interface_fqsen);

            // Check if this interface has a method with the same name
            if (!$interface->hasMethodWithName($code_base, $method->getName(), true)) {
                continue;
            }

            $interface_method = $interface->getMethodByName($code_base, $method->getName());

            // If the interface method is pure, inherit that property
            if ($interface_method->isPure()) {
                $method->setIsPure();
                return; // Found a pure interface method, no need to check others
            }
        }
    }

    private static function analyzeOverrideComment(CodeBase $code_base, Method $method, Clazz $class): void
    {
        if ($method->isMagic()) {
            return;
        }
        // PHP checks #[Override] on a method of a trait in each class that uses the trait, not in the trait.
        if ($class->isTrait()) {
            return;
        }
        // Only emit this issue on the base class, not for the subclass which inherited it.
        // A method from a trait is checked in the class that uses the trait.
        // (For a private or protected method from a trait, getDefiningFQSEN() is the class that uses the trait, so use getRealDefiningFQSEN())
        if ($method->getRealDefiningFQSEN() !== $method->getFQSEN()) {
            if (!self::isFromTraitUsedBy($code_base, $method, $class)) {
                return;
            }
            // The copy of a trait method that a class gets from its parent class is not marked as an override in the class,
            // so check if a parent class or an interface has a method with this name.
            if (self::hasNonTraitAncestorMethod($code_base, $class, $method->getName())) {
                return;
            }
        }
        Issue::maybeEmit(
            $code_base,
            $method->getContext(),
            Issue::CommentOverrideOnNonOverrideMethod,
            $method->getFileRef()->getLineNumberStart(),
            $method->getFQSEN()
        );
    }

    /**
     * True if $method is a copy of a trait method in $class, which uses that trait
     * (directly, or through traits that it uses, but not through its parent class)
     */
    private static function isFromTraitUsedBy(CodeBase $code_base, Method $method, Clazz $class): bool
    {
        $defining_class_fqsen = $method->getRealDefiningFQSEN()->getFullyQualifiedClassName();
        $queue = $class->getTraitFQSENList();
        $seen = [];
        while ($queue) {
            $trait_fqsen = \array_pop($queue);
            $key = $trait_fqsen->__toString();
            if (isset($seen[$key]) || !$code_base->hasClassWithFQSEN($trait_fqsen)) {
                continue;
            }
            $seen[$key] = true;
            $trait = $code_base->getClassByFQSEN($trait_fqsen);
            if (!$trait->isTrait()) {
                continue;
            }
            if ($trait_fqsen === $defining_class_fqsen) {
                return true;
            }
            foreach ($trait->getTraitFQSENList() as $inner_trait_fqsen) {
                $queue[] = $inner_trait_fqsen;
            }
        }
        return false;
    }

    /**
     * True if a parent class or interface of $class (not a trait) declares or inherits a method named $name
     * that is not private and not from an (at)method or (at)mixin tag
     */
    private static function hasNonTraitAncestorMethod(CodeBase $code_base, Clazz $class, string $name): bool
    {
        foreach ($class->getAncestorClassListRecursive($code_base) as $ancestor) {
            if ($ancestor->isTrait() || !$ancestor->hasMethodWithName($code_base, $name, true)) {
                continue;
            }
            $ancestor_method = $ancestor->getMethodByName($code_base, $name);
            if (!$ancestor_method->isPrivate() && !$ancestor_method->isFromPHPDoc()) {
                return true;
            }
        }
        return false;
    }

    private static function analyzeInheritDocComment(CodeBase $code_base, Method $method, Clazz $class): void
    {
        // A constructor has nothing to inherit the documentation from when no parent class declares one (#5631).
        if ($method->isMagic() && !$method->isNewConstructor()) {
            return;
        }
        // Traits are designed to be composed into classes that may implement
        // interfaces declaring these methods, so @inheritDoc is reasonable.
        if ($class->isTrait()) {
            return;
        }
        // Only emit this issue on the base class, not for the subclass which inherited it
        if ($method->getDefiningFQSEN() !== $method->getFQSEN()) {
            return;
        }
        if (!self::hasInheritDocAnnotation($method)) {
            return;
        }
        // Skip the check if any ancestor (transitively) is not present in the CodeBase. In that
        // case, Phan cannot confirm there is nothing to inherit from, so we avoid a false positive
        // (e.g. when vendor code is excluded from analysis, or stubs are incomplete).
        if (self::classHasUnresolvedAncestorTransitive($code_base, $class)) {
            return;
        }
        Issue::maybeEmit(
            $code_base,
            $method->getContext(),
            Issue::CommentInheritDocOnNonOverrideMethod,
            $method->getFileRef()->getLineNumberStart(),
            $method->getFQSEN()
        );
    }

    /**
     * Returns true if $class or any of its transitive ancestors has a parent/interface/trait
     * that is not present in the CodeBase. This is used to avoid false positives when vendor
     * code is excluded from analysis.
     */
    private static function classHasUnresolvedAncestorTransitive(CodeBase $code_base, Clazz $class): bool
    {
        $visited = [];
        $queue = [$class];
        while ($queue) {
            $current = \array_pop($queue);
            $key = $current->getFQSEN()->__toString();
            if (isset($visited[$key])) {
                continue;
            }
            $visited[$key] = true;
            foreach ($current->getAncestorFQSENList() as $ancestor_fqsen) {
                if (!$code_base->hasClassWithFQSEN($ancestor_fqsen)) {
                    return true;
                }
                $ancestor_key = $ancestor_fqsen->__toString();
                if (!isset($visited[$ancestor_key])) {
                    $queue[] = $code_base->getClassByFQSEN($ancestor_fqsen);
                }
            }
        }
        return false;
    }

    /**
     * Make sure signatures line up between methods and a method it overrides.
     *
     * @see https://en.wikipedia.org/wiki/Liskov_substitution_principle
     *
     * @param CodeBase $code_base
     * @param Method $method the overriding method.
     * @param Clazz  $class the subclass where the overrides take place.
     * @param Method $overridden_method the overridden method.
     */
    private static function analyzeOverrideSignatureForOverriddenMethod(
        CodeBase $code_base,
        Method $method,
        Clazz $class,
        Method $overridden_method
    ): void {
        if ($overridden_method->isFinal()) {
            // Even if it is a constructor, verify that a method doesn't override a final method.
            // TODO: different warning for trait (#1126)
            // (This also runs for EmitOnlyChecks::SKIP: it can increment the suppression count of $class,
            // which is the class inheriting $method and can be declared in a file that is analyzed.)
            self::warnOverridingFinalMethod($code_base, $method, $class, $overridden_method);
        }

        if ($method->getName() === '__construct') {
            if (!$overridden_method->isAbstract()) {
                // A constructor does not have to be compatible with the constructor of the parent class, so its phpdoc types
                // are not inherited by position like those of other methods. With @inheritDoc, a parameter without a type
                // of its own inherits the phpdoc type of the parent constructor's parameter of the same name (#5631).
                if (!$overridden_method->isPrivate() && Config::getValue('inherit_phpdoc_types') && self::hasInheritDocAnnotation($method)) {
                    self::inheritPHPDoc($code_base, $method, self::mapOverriddenMethodToClass($code_base, $class, $overridden_method), true);
                }
                return;
            }
        }

        // Don't bother warning about incompatible signatures for private methods.
        // (But it is an error to override a private final method)
        if ($overridden_method->isPrivate()) {
            return;
        }
        // Inherit (at)phan-pure annotations by default.
        // EXCEPT for __call and __callStatic, which define completely new behavior when overridden.
        if ($overridden_method->isPure()) {
            $method_name_lower = \strtolower($method->getName());
            if ($method_name_lower !== '__call' && $method_name_lower !== '__callstatic') {
                $method->setIsPure();
            }
        }

        // Get the class that the overridden method lives on
        $o_class = $overridden_method->getClass($code_base);

        // If we have a parent type defined, map the method's parameter and return value types
        // to the context of the current class, so that we can compare them directly later.
        $overridden_method_mapped = self::mapOverriddenMethodToClass($code_base, $class, $overridden_method);

        // A lot of analyzeOverrideRealSignature is redundant.
        // However, phan should consistently emit both issue types if one of them is suppressed.
        // This may modify $method by inheriting PHPDoc types from $overridden_method_mapped.
        // (Whether it does depends on the compatibility checks it makes, so it also runs for EmitOnlyChecks::SKIP)
        self::analyzeOverrideRealSignature($code_base, $method, $class, $overridden_method_mapped, $o_class);

        // This only emits issues, but its casting checks expand the phpdoc types of both methods, which hydrates
        // the classes they refer to (loading the methods those classes inherit before Analysis::loadMethodPlugins() runs),
        // so it also runs for EmitOnlyChecks::SKIP.
        self::checkOverrideSignatureCompatibility($code_base, $method, $class, $overridden_method, $overridden_method_mapped, $o_class);
    }

    /**
     * True if $overridden_method is a method of the trait $o_class that $method replaces instead of overriding it:
     * PHP does not check the signature of a trait method against a method declared in the class using the trait,
     * or against a method declared in a trait using the trait, unless the trait method is abstract.
     */
    private static function isReplacedTraitMethod(CodeBase $code_base, Method $method, Clazz $class, Method $overridden_method, Clazz $o_class): bool
    {
        if (!$o_class->isTrait()) {
            return false;
        }
        $defining_class_fqsen = $method->getDefiningFQSEN()->getFullyQualifiedClassName();
        if ($defining_class_fqsen === $class->getFQSEN()) {
            // Give up on analyzing if the class **directly** overrides any (abstract OR non-abstract) method defined by the trait
            // TODO: Fix edge cases caused by hack changing FQSEN of private methods
            return true;
        }
        return !$overridden_method->isAbstract() && $code_base->hasClassWithFQSEN($defining_class_fqsen)
            && $code_base->getClassByFQSEN($defining_class_fqsen)->isTrait();
    }

    /**
     * Emit issues if the phpdoc and real signature of $method is incompatible with the signature of $overridden_method
     * (parameters, return type, static, visibility)
     *
     * @param Method $method the overriding method.
     * @param Clazz  $class the subclass where the overrides take place.
     * @param Method $overridden_method the overridden method.
     * @param Method $overridden_method_mapped $overridden_method with template types of the ancestor class mapped to the types used by $class
     * @param Clazz $o_class the class of $overridden_method
     */
    private static function checkOverrideSignatureCompatibility(
        CodeBase $code_base,
        Method $method,
        Clazz $class,
        Method $overridden_method,
        Method $overridden_method_mapped,
        Clazz $o_class
    ): void {
        // Phan needs to complain in some cases, such as a trait existing for an abstract method defined in the class.
        // PHP also checks if a trait redefines a method in the class.
        if (self::isReplacedTraitMethod($code_base, $method, $class, $overridden_method, $o_class)) {
            return;
        }
        $mismatch_details = '';

        $overridden_parameter_list = $overridden_method_mapped->getParameterList();
        $overridden_return_union_type = $overridden_method_mapped->getUnionType();

        // Determine if the signatures match up
        $signatures_match = true;
        $mismatched_parameter_index = null;

        // Make sure the count of parameters matches
        if ($method->getNumberOfRequiredRealParameters()
            > $overridden_method->getNumberOfRequiredRealParameters()
        ) {
            $signatures_match = false;
            $mismatch_details = 'Saw more required parameters in the override';
        } elseif ($method->getNumberOfRealParameters()
            < $overridden_method->getNumberOfRealParameters()
        ) {
            $signatures_match = false;
            $mismatch_details = 'Saw fewer optional parameters in the override';

        // If parameter counts match, check their types
        } else {
            $real_parameter_list = $method->getRealParameterList();
            $o_real_parameter_list = $overridden_method->getRealParameterList();

            foreach ($method->getParameterList() as $i => $parameter) {
                if (!isset($overridden_parameter_list[$i])) {
                    continue;
                }

                $overridden_parameter = $overridden_parameter_list[$i];

                // Changing pass by reference is not ok
                // @see https://3v4l.org/Utuo8
                if ($parameter->isPassByReference() != $overridden_parameter->isPassByReference()) {
                    $signatures_match = false;
                    $mismatch_details = "Difference in passing by reference in override $parameter of parameter $overridden_parameter";
                    break;
                }

                // Variadic parameters must match up.
                if ($overridden_parameter->isVariadic() !== $parameter->isVariadic()) {
                    $signatures_match = false;
                    $mismatch_details = "Difference in being variadic in override $parameter of parameter $overridden_parameter";
                    break;
                }

                // Check for the presence of real types first, warn if the override has a type but the original doesn't.
                $o_real_parameter = $o_real_parameter_list[$i] ?? null;
                $real_parameter = $real_parameter_list[$i] ?? null;
                if ($o_real_parameter !== null && $real_parameter !== null && !$real_parameter->getUnionType()->isEmptyOrMixed() && $o_real_parameter->getUnionType()->isEmptyOrMixed()
                    && (!$method->isFromPHPDoc() || $parameter->getUnionType()->isEmptyOrMixed())) {
                    $signatures_match = false;
                    $mismatch_details = "Cannot use $parameter with a real type to override parameter $overridden_parameter without a real type";
                    break;
                }

                if ($parameter->getUnionType()->isEmptyOrMixed()) {
                    // parameter type widening is allowed
                    continue;
                }

                if ($overridden_parameter->getUnionType()->isEmptyOrMixed()) {
                    // XXX Not sure why this check was here but there are better checks elsewhere for real mismatches
                    continue;
                }

                // If we have types, make sure they line up (allowing contravariance)
                if (!self::canWeakCast($code_base, $overridden_parameter->getUnionType(), $parameter->getUnionType())) {
                    $signatures_match = false;
                    $mismatched_parameter_index = $i;
                    $mismatch_details = "Expected $parameter to have the same type as $overridden_parameter or a supertype";
                    break;
                }
            }
        }

        // Return types should be mappable for LSP
        // Note: PHP requires return types to be identical
        // The return type should be stricter than or identical to the overridden union type.
        // E.g. there is no issue if the overridden return type is empty.
        // See https://github.com/phan/phan/issues/1397
        $return_types_match = true;
        if (!$overridden_return_union_type->isEmptyOrMixed()) {
            if (!$method->getUnionType()->canCastToUnionType(
                $overridden_return_union_type,
                $code_base
            )) {
                $signatures_match = false;
                $return_types_match = false;
            }
        }

        // Static or non-static should match
        // (Not for `(at)method static name()` without a return type in a class with __callStatic: it may also be read as
        // an instance method returning static, see Clazz::resolveMagicMethodsWithStaticKeywordWithoutReturnType())
        if ($method->isStatic() != $overridden_method->isStatic() && !$overridden_method->isStaticForCallStatic()) {
            if ($overridden_method->isStatic()) {
                if ($overridden_method->isPHPInternal()) {
                    Issue::maybeEmit(
                        $code_base,
                        $method->getContext(),
                        Issue::AccessStaticToNonStaticInternal,
                        $method->getFileRef()->getLineNumberStart(),
                        $overridden_method->getFQSEN()
                    );
                } else {
                    Issue::maybeEmit(
                        $code_base,
                        $method->getContext(),
                        Issue::AccessStaticToNonStatic,
                        $method->getFileRef()->getLineNumberStart(),
                        $overridden_method->getFQSEN(),
                        $overridden_method->getFileRef()->getFile(),
                        $overridden_method->getFileRef()->getLineNumberStart()
                    );
                }
            } else {
                Issue::maybeEmit(
                    $code_base,
                    $method->getContext(),
                    Issue::AccessNonStaticToStatic,
                    $method->getFileRef()->getLineNumberStart(),
                    $overridden_method->getFQSEN()
                );
            }
        }


        $returns_ref_mismatch = false;
        if ($overridden_method->returnsRef() && !$method->returnsRef()) {
            $signatures_match = false;
            $returns_ref_mismatch = true;
        }

        if (!$signatures_match) {
            if (($method->isFromPHPDoc() || $overridden_method->isFromPHPDoc()) && !$returns_ref_mismatch) {
                // An (at)method tag is documentation, not a declaration that PHP checks, so report ParamSignaturePHPDocMismatch* issues.
                // analyzeOverrideRealSignature() already reports most of them: report the ones that it does not check.
                self::maybeWarnPHPDocParamTypeMismatch($code_base, $method, $overridden_method, $overridden_parameter_list, $mismatched_parameter_index);
                // A tag without a return type is void, which usually means that the return type was left out, so only report other return types.
                if (!$return_types_match && !$overridden_return_union_type->isVoidType() && !self::realSignatureCheckReportsReturnType($code_base, $method, $overridden_method)) {
                    Issue::maybeEmit(
                        $code_base,
                        $method->getContext(),
                        Issue::ParamSignaturePHPDocMismatchReturnType,
                        $method->getFileRef()->getLineNumberStart(),
                        $method->toRealSignatureString(),
                        $overridden_method->toRealSignatureString(),
                        (string)$method->getUnionType(),
                        (string)$overridden_return_union_type,
                        $overridden_method->getFileRef()->getFile(),
                        $overridden_method->getFileRef()->getLineNumberStart()
                    );
                }
            } elseif ($overridden_method->isPHPInternal()) {
                Issue::maybeEmit(
                    $code_base,
                    $method->getContext(),
                    Issue::ParamSignatureMismatchInternal,
                    $method->getFileRef()->getLineNumberStart(),
                    $method,
                    $overridden_method,
                    $mismatch_details !== '' ? " ($mismatch_details)" : ''
                );
            } else {
                Issue::maybeEmit(
                    $code_base,
                    $method->getContext(),
                    Issue::ParamSignatureMismatch,
                    $method->getFileRef()->getLineNumberStart(),
                    $method,
                    $overridden_method,
                    $overridden_method->getFileRef()->getFile(),
                    $overridden_method->getFileRef()->getLineNumberStart(),
                    $mismatch_details !== '' ? " ($mismatch_details)" : ''
                );
            }
        }

        // Access must be compatible
        // (PHP does not check this against a method from an (at)method or (at)mixin tag)
        if ($overridden_method->isStrictlyMoreVisibleThan($method) && !$overridden_method->isFromPHPDoc()) {
            if ($overridden_method->isPHPInternal()) {
                Issue::maybeEmit(
                    $code_base,
                    $method->getContext(),
                    Issue::AccessSignatureMismatchInternal,
                    $method->getFileRef()->getLineNumberStart(),
                    $method,
                    $overridden_method
                );
            } else {
                Issue::maybeEmit(
                    $code_base,
                    $method->getContext(),
                    Issue::AccessSignatureMismatch,
                    $method->getFileRef()->getLineNumberStart(),
                    $method,
                    $overridden_method,
                    $overridden_method->getFileRef()->getFile(),
                    $overridden_method->getFileRef()->getLineNumberStart()
                );
            }
        }
    }

    /**
     * Report a parameter of a method whose phpdoc type is incompatible with the parameter of an overridden (at)method tag
     * when the method's real parameter type is compatible with it (analyzeOverrideRealSignature() reports the real type when it is not).
     * @param list<Parameter> $overridden_parameter_list
     */
    private static function maybeWarnPHPDocParamTypeMismatch(
        CodeBase $code_base,
        Method $method,
        Method $overridden_method,
        array $overridden_parameter_list,
        ?int $i
    ): void {
        if ($i === null || $method->isFromPHPDoc()) {
            return;
        }
        $real_parameter = $method->getRealParameterList()[$i] ?? null;
        $parameter = $method->getParameterList()[$i] ?? null;
        $overridden_parameter = $overridden_parameter_list[$i] ?? null;
        if (!$parameter || !$overridden_parameter) {
            return;
        }
        if ($real_parameter) {
            // (For a variadic parameter, getUnionType() is the array type of the arguments)
            $real_parameter_type = $real_parameter->getNonVariadicUnionType();
            if (!$real_parameter_type->isEmptyOrMixed() && !self::canWeakCast($code_base, $overridden_parameter->getNonVariadicUnionType(), $real_parameter_type)) {
                return;
            }
        }
        Issue::maybeEmit(
            $code_base,
            $method->getContext(),
            Issue::ParamSignaturePHPDocMismatchParamType,
            self::guessCommentParamLineNumber($method, $parameter) ?? $method->getFileRef()->getLineNumberStart(),
            $method->toRealSignatureString(),
            $overridden_method->toRealSignatureString(),
            $i + 1,
            (string)$parameter->getNonVariadicUnionType(),
            (string)$overridden_parameter->getNonVariadicUnionType(),
            $overridden_method->getFileRef()->getFile(),
            $overridden_method->getFileRef()->getLineNumberStart()
        );
    }

    /**
     * True if analyzeOverrideRealSignature() reports ParamSignaturePHPDocMismatchReturnType for the return type of $method:
     * the overridden method has a real return type that the return type of $method is not compatible with.
     */
    private static function realSignatureCheckReportsReturnType(CodeBase $code_base, Method $method, Method $overridden_method): bool
    {
        $overridden_real_return_type = $overridden_method->getRealReturnType();
        if ($overridden_real_return_type->isEmpty()) {
            return false;
        }
        $return_type = $method->isFromPHPDoc() ? $method->getUnionType() : $method->getRealReturnType();
        return !$return_type->canCastToUnionType($overridden_real_return_type, $code_base);
    }

    private static function canWeakCast(CodeBase $code_base, UnionType $overridden_type, UnionType $type): bool
    {
        return $overridden_type->canCastToUnionType($type, $code_base) &&
                    $overridden_type->hasAnyTypeOverlap($code_base, $type);
    }
    /**
     * Previously, Phan bases the analysis off of phpdoc.
     * Keeping that around(e.g. to check that string[] is compatible with string[])
     * and also checking the **real**(non-phpdoc) types.
     *
     * @param $code_base
     * @param $method - The overriding method
     * @param $overridden_method - The overridden method. E.g. if a subclass overrid a base class implementation, then $overridden_method would be from the base class.
     * @param $o_class the overridden class
     */
    private static function analyzeOverrideRealSignature(
        CodeBase $code_base,
        Method $method,
        Clazz $class,
        Method $overridden_method,
        Clazz $o_class
    ): void {
        if (self::isReplacedTraitMethod($code_base, $method, $class, $overridden_method, $o_class)) {
            return;
        }

        // Get the parameters for that method
        // NOTE: If the overriding method is from an (at)method tag, then compare the phpdoc types instead here to emit FromPHPDoc issue equivalents.
        // TODO: Track magic and real methods separately so that subclasses of subclasses get properly analyzed
        $overridden_parameter_list = $method->isFromPHPDoc() ? $overridden_method->getParameterList() : $overridden_method->getRealParameterList();

        // Make sure the count of parameters matches
        if ($method->getNumberOfRequiredRealParameters()
            > $overridden_method->getNumberOfRequiredRealParameters()
        ) {
            self::emitSignatureRealMismatchIssue(
                $code_base,
                $method,
                $overridden_method,
                Issue::ParamSignatureRealMismatchTooManyRequiredParameters,
                Issue::ParamSignatureRealMismatchTooManyRequiredParametersInternal,
                Issue::ParamSignaturePHPDocMismatchTooManyRequiredParameters,
                null,
                $method->getNumberOfRequiredRealParameters(),
                $overridden_method->getNumberOfRequiredRealParameters()
            );
            return;
        } elseif ($method->getNumberOfRealParameters()
            < $overridden_method->getNumberOfRealParameters()
        ) {
            self::emitSignatureRealMismatchIssue(
                $code_base,
                $method,
                $overridden_method,
                Issue::ParamSignatureRealMismatchTooFewParameters,
                Issue::ParamSignatureRealMismatchTooFewParametersInternal,
                Issue::ParamSignaturePHPDocMismatchTooFewParameters,
                null,
                $method->getNumberOfRealParameters(),
                $overridden_method->getNumberOfRealParameters()
            );
            return;
            // If parameter counts match, check their types
        }
        $is_possibly_compatible = true;

        // TODO: Stricter checks for parameter types when this is a magic method?
        // - If the overriding method is magic, then compare the magic method phpdoc types against the phpdoc+real types  of the parent
        foreach ($method->isFromPHPDoc() ? $method->getParameterList() : $method->getRealParameterList() as $i => $parameter) {
            $offset = $i + 1;
            // TODO: check if variadic
            if (!isset($overridden_parameter_list[$i])) {
                continue;
            }

            // TODO: check that the variadic types match up?
            $overridden_parameter = $overridden_parameter_list[$i];

            // Changing pass by reference is not ok
            // @see https://3v4l.org/Utuo8
            if ($parameter->isPassByReference() != $overridden_parameter->isPassByReference()) {
                $is_reference = $parameter->isPassByReference();
                self::emitSignatureRealMismatchIssue(
                    $code_base,
                    $method,
                    $overridden_method,
                    ($is_reference ? Issue::ParamSignatureRealMismatchParamIsReference         : Issue::ParamSignatureRealMismatchParamIsNotReference),
                    ($is_reference ? Issue::ParamSignatureRealMismatchParamIsReferenceInternal : Issue::ParamSignatureRealMismatchParamIsNotReferenceInternal),
                    ($is_reference ? Issue::ParamSignaturePHPDocMismatchParamIsReference       : Issue::ParamSignaturePHPDocMismatchParamIsNotReference),
                    self::guessCommentParamLineNumber($method, $parameter),
                    $offset
                );
                return;
            }

            // Changing variadic to/from non-variadic is not ok?
            // (Not absolutely sure about that)
            if ($parameter->isVariadic() != $overridden_parameter->isVariadic()) {
                $is_variadic = $parameter->isVariadic();
                self::emitSignatureRealMismatchIssue(
                    $code_base,
                    $method,
                    $overridden_method,
                    ($is_variadic ? Issue::ParamSignatureRealMismatchParamVariadic         : Issue::ParamSignatureRealMismatchParamNotVariadic),
                    ($is_variadic ? Issue::ParamSignatureRealMismatchParamVariadicInternal : Issue::ParamSignatureRealMismatchParamNotVariadicInternal),
                    ($is_variadic ? Issue::ParamSignaturePHPDocMismatchParamVariadic       : Issue::ParamSignaturePHPDocMismatchParamNotVariadic),
                    self::guessCommentParamLineNumber($method, $parameter),
                    $offset
                );
                return;
            }

            // Either 0 or both of the params must have types for the signatures to be compatible.
            $overridden_parameter_union_type = $overridden_parameter->getUnionType();
            $parameter_union_type = $parameter->getUnionType();
            // Mixed and empty parameter types are interchangeable
            if ($parameter_union_type->isEmptyOrMixed() != $overridden_parameter_union_type->isEmptyOrMixed()) {
                // Don't warn about mixed
                if (!$parameter_union_type->isEmptyOrMixed()) {
                    $is_possibly_compatible = false;
                    self::emitSignatureRealMismatchIssue(
                        $code_base,
                        $method,
                        $overridden_method,
                        Issue::ParamSignatureRealMismatchHasParamType,
                        Issue::ParamSignatureRealMismatchHasParamTypeInternal,
                        Issue::ParamSignaturePHPDocMismatchHasParamType,
                        self::guessCommentParamLineNumber($method, $parameter),
                        $offset,
                        (string)$parameter_union_type
                    );
                }
                continue;
            }

            // If both have types, make sure they are identical.
            // Non-nullable param types can be substituted with the nullable equivalents.
            // E.g. A::foo(?int $x) can override BaseClass::foo(int $x)
            $overridden_parameter_union_type = $overridden_parameter_union_type->asNormalizedTypes();
            $parameter_union_type = $parameter_union_type->asNormalizedTypes();
            if (!$parameter_union_type->isEmptyOrMixed()) {
                if (!$overridden_parameter_union_type->isEqualTo($parameter_union_type) &&
                    !($parameter_union_type->containsNullable() && $overridden_parameter_union_type->isEqualTo($parameter_union_type->nonNullableClone()))
                ) {
                    // There is one exception to this: the pseudo-type "iterable" can replace ArrayAccess/array in a subclass
                    // TODO: Traversable and array work, but Iterator doesn't. Check for those specific cases?
                    // php 7.4 adds https://www.php.net/manual/en/migration74.new-features.php#migration74.new-features.core.type-variance
                    //
                    // For parameters (contravariant): allow `foo(ParentClass $p)` to override `foo(ChildClass $p)`
                    // in php 8.1, allow `foo(): never` to override any base type
                    $is_exception_to_rule = $overridden_parameter_union_type->isStrictSubtypeOf($code_base, $parameter_union_type) ||
                        ($overridden_parameter_union_type->hasIterable($code_base) &&
                            ($parameter_union_type->hasType(IterableType::instance(true)) ||
                             $parameter_union_type->hasType(IterableType::instance(false)) && !$overridden_parameter_union_type->containsNullable()));

                    if (!$is_exception_to_rule) {
                        $is_possibly_compatible = false;
                        self::emitSignatureRealMismatchIssue(
                            $code_base,
                            $method,
                            $overridden_method,
                            Issue::ParamSignatureRealMismatchParamType,
                            Issue::ParamSignatureRealMismatchParamTypeInternal,
                            Issue::ParamSignaturePHPDocMismatchParamType,
                            self::guessCommentParamLineNumber($method, $parameter),
                            $offset,
                            (string)$parameter_union_type,
                            (string)$overridden_parameter_union_type
                        );
                        continue;
                    }
                }
            }
        }

        $overridden_return_union_type = $overridden_method->getRealReturnType();

        $return_union_type = $method->isFromPHPDoc() ? $method->getUnionType() : $method->getRealReturnType();
        if (strcasecmp($method->getName(), '__tostring') === 0 && $return_union_type->isEmpty() && !$method->isFromPHPDoc()) {
            // PHP allows omitting the return type on __toString(); treat it as string for compatibility checks
            $return_union_type = UnionType::fromFullyQualifiedPHPDocString('string');
        }
        // If the parent has a return type, then return types should be equal.
        // A non-nullable return type can override a nullable return type of the same type.
        // Be sure to handle `void`, which contains nullable types
        if (!$overridden_return_union_type->isEmpty()) {
            if (!($overridden_return_union_type->isEqualTo($return_union_type) || (
                ($overridden_return_union_type->containsNullable() && !$overridden_return_union_type->isNull()) && ($overridden_return_union_type->nonNullableClone()->isEqualTo($return_union_type)))
                )) {
                // There is one exception to this: the pseudo-type "iterable" can replace ArrayAccess/array in a subclass
                // TODO: Traversable and array work, but Iterator doesn't. Check for those specific cases?
                //
                // php 7.4 adds https://www.php.net/manual/en/migration74.new-features.php#migration74.new-features.core.type-variance
                //
                // For return types (covariant): allow `foo(): SubClass` to override `foo(): BaseClass`
                // in php 8.1, allow `foo(): never` to override any base type
                //
                // TODO: Narrow this to check for non-objects?
                // Special case: void return types cannot be overridden by empty return types
                // BUT only for user-defined methods, not internal methods (implementing interfaces is OK)
                $overridden_is_void = $overridden_return_union_type->isVoidType();
                $current_is_empty = $return_union_type->isEmpty();
                if ($overridden_is_void && $current_is_empty && !$overridden_method->isPHPInternal()) {
                    $is_exception_to_rule = false;
                } else {
                    // Empty return types cannot override specific return types, except for tentative return types on real methods
                    if ($current_is_empty && !$overridden_return_union_type->isEmpty() &&
                        !($overridden_method->hasTentativeReturnType() && !$method->isFromPHPDoc() && !$overridden_method->isFromPHPDoc())) {
                        $is_exception_to_rule = false;
                    } else {
                        // `static` in the overriding method refers to a subclass of the declaring class,
                        // so `f(): static` is covariant with `f(): ParentOrInterface` when the declaring class is a subtype.
                        $is_exception_to_rule = ($return_union_type->isStrictSubtypeOf($code_base, $overridden_return_union_type) ||
                                                ($return_union_type->hasStaticType() &&
                                                    $return_union_type->withStaticResolvedInFunctionLike($method)->isStrictSubtypeOf($code_base, $overridden_return_union_type)) ||
                                                ($overridden_method->hasTentativeReturnType() && !$method->isFromPHPDoc() && !$overridden_method->isFromPHPDoc())) ||
                            ($return_union_type->hasIterable($code_base) &&
                            ($overridden_return_union_type->hasType(IterableType::instance(true)) ||
                             $overridden_return_union_type->hasType(IterableType::instance(false)) && !$return_union_type->containsNullable()));
                    }
                }
                if (!$is_exception_to_rule) {
                    $is_possibly_compatible = false;
                    if ($overridden_method->isPHPInternal() && $method->hasReturnTypeWillChangeAttribute()) {
                        // PHP tolerates this mismatch when the attribute is present, so suppress the internal issue.
                    } else {
                        $method_return_repr = (string)$return_union_type;
                        if ($method_return_repr === '') {
                            $method_return_repr = '(none)';
                        }
                        $overridden_return_repr = (string)$overridden_return_union_type;
                        if ($overridden_return_repr === '') {
                            $overridden_return_repr = '(none)';
                        }
                        self::emitSignatureRealMismatchIssue(
                            $code_base,
                            $method,
                            $overridden_method,
                            Issue::ParamSignatureRealMismatchReturnType,
                            Issue::ParamSignatureRealMismatchReturnTypeInternal,
                            Issue::ParamSignaturePHPDocMismatchReturnType,
                            null,
                            $method_return_repr,
                            $overridden_return_repr
                        );
                    }
                }
            }
        }
        if ($is_possibly_compatible) {
            if (Config::getValue('inherit_phpdoc_types')) {
                self::inheritPHPDoc($code_base, $method, $overridden_method);
            }
        }
    }

    /**
     * @return array<string,CommentParameter>
     */
    private static function extractCommentParameterMap(Method $method): array
    {
        $comment = $method->getComment();
        return $comment ? $comment->getParameterMap() : [];
    }
    /**
     * @return Method $overridden_method with the template types of its class mapped to the types $class instantiates them
     * with (`@extends Ancestor<string>`, `@implements Ancestor<string>`, also through the parent classes of $class),
     * or $overridden_method itself when there are no template types to map.
     */
    private static function mapOverriddenMethodToClass(CodeBase $code_base, Clazz $class, Method $overridden_method): Method
    {
        $o_class_fqsen = $overridden_method->getClassFQSEN();
        if (!$code_base->hasClassWithFQSEN($o_class_fqsen) || !$code_base->getClassByFQSEN($o_class_fqsen)->getTemplateTypeMap()) {
            // The class of $overridden_method has no template types, so the template parameter type map
            // of its instantiated ancestor type below would be empty: there is nothing to map.
            return $overridden_method;
        }
        $visited = [];
        $ancestor_type = $class->getInstantiatedAncestorType($code_base, $o_class_fqsen, [], $visited);
        if ($ancestor_type) {
            $template_parameter_type_map = $ancestor_type->getTemplateParameterTypeMap($code_base);
            if ($template_parameter_type_map) {
                return $overridden_method->cloneWithTemplateParameterTypeMap($template_parameter_type_map);
            }
        }
        return $overridden_method;
    }

    /**
     * The types that $class gives the template types of the class of $source, the method that the copy of an inherited
     * method in $class was cloned from (as mapOverriddenMethodToClass() uses). A template type that $class does not give
     * a type (`class PlainRepo extends Repo` without `(at)extends Repo<Album>`, also further up: `@extends Repo<TEntity>` in a
     * parent without template arguments) is `mixed` there: it is the bound of the template type instead
     * (`(at)template T of Model`), as for a call on such an object.
     *
     * @return array<string,UnionType>
     */
    private static function getCloneSourceTemplateParameterTypeMap(CodeBase $code_base, Clazz $class, Method $source): array
    {
        $visited = [];
        $ancestor_type = $class->getInstantiatedAncestorType($code_base, $source->getClassFQSEN(), [], $visited, false, true);
        return $ancestor_type ? $ancestor_type->getTemplateParameterTypeMapWithBounds($code_base) : [];
    }

    /**
     * @return bool true if the doc comment of $method has an (at)inheritDoc (or {(at)inheritDoc}) annotation
     */
    private static function hasInheritDocAnnotation(Method $method): bool
    {
        $doc_comment = $method->getDocComment();
        return \is_string($doc_comment) && \preg_match('/@inheritdoc\b/i', $doc_comment) > 0;
    }

    /**
     * Inherit any missing phpdoc types for (at)return and (at)param of $method from $overridden_method.
     * This is the default behavior, see https://www.phpdoc.org/docs/latest/guides/inheritance.html
     *
     * @param bool $match_parameters_by_name true for a constructor with (at)inheritDoc: a constructor does not have to be
     * compatible with the constructor of the parent class, so a parameter inherits from the parent constructor's
     * parameter of the same name instead of the one at the same position (#5631).
     */
    private static function inheritPHPDoc(
        CodeBase $code_base,
        Method $method,
        Method $overridden_method,
        bool $match_parameters_by_name = false
    ): void {
        // The method was already from phpdoc.
        if ($method->isFromPHPDoc()) {
            return;
        }
        // Get the parameters for that method
        $phpdoc_parameter_list = $method->getParameterList();
        $o_phpdoc_parameter_list = $overridden_method->getParameterList();
        $o_phpdoc_parameter_map = [];
        if ($match_parameters_by_name) {
            foreach ($o_phpdoc_parameter_list as $o_parameter) {
                $o_phpdoc_parameter_map[$o_parameter->getName()] = $o_parameter;
            }
        }
        $comment_parameter_map = null;
        $child_class_index = null;
        $has_inherit_doc = null;
        $inherited = false;
        foreach ($phpdoc_parameter_list as $i => $parameter) {
            $parameter_type = $parameter->getNonVariadicUnionType();
            $comment_parameter_map ??= self::extractCommentParameterMap($method);
            $comment_parameter = $comment_parameter_map[$parameter->getName()] ?? null;

            // If there is already a phpdoc parameter type, then don't bother inheriting the parameter type from $overridden_method
            if (!$parameter_type->isEmpty()) {
                if ($comment_parameter) {
                    $comment_parameter_type = $comment_parameter->getUnionType();
                    if (!$comment_parameter_type->isEmpty()) {
                        continue;
                    }
                }
                if ($parameter->getPhanFlagsHasState(Flags::HAS_PROMOTED_PROPERTY_PHPDOC_TYPE)) {
                    // The inline (at)var of the promoted property (`/** (at)var int|string */ public $value`) is the phpdoc type of the parameter.
                    continue;
                }
            }
            // There is no phpdoc parameter for this type, or it was inferred from the signature/default value

            $parent_parameter = $match_parameters_by_name ? ($o_phpdoc_parameter_map[$parameter->getName()] ?? null) : ($o_phpdoc_parameter_list[$i] ?? null);
            if ($parent_parameter) {
                $parent_parameter_type = $parent_parameter->getNonVariadicUnionType();
                if ($parent_parameter_type->isEmpty()) {
                    continue;
                }
                // Check if the parameter type is exclusively from its default value, and not from the doc comment
                // or a type declaration (default types are not added as real types).
                $type_is_exclusively_from_default = !$comment_parameter &&
                    $parameter->hasDefaultValue() &&
                    !$parameter->getUnionType()->hasRealTypeSet();
                // Allow @inheritDoc to be used to indicate that phpdoc parent parameter types
                // should override inferred contravariant parameter types.
                // Also inherit when the type is exclusively from the default value
                if ($parameter_type->isEmpty() ||
                        $type_is_exclusively_from_default ||
                        ($parent_parameter_type->isExclusivelyNarrowedFormOf($code_base, $parameter_type) &&
                        ($parameter_type->isExclusivelyArray() || ($has_inherit_doc ??= self::hasInheritDocAnnotation($method))))) {
                    $keeps_null_from_default = false;
                    if ($parent_parameter->hasNullFromDefault()) {
                        // The null was added to the (at)param type of the parent parameter for its default null.
                        // It is inherited the same way (accepted from callers, not seen by the body) if this parameter also
                        // has no native type and the default null, and it is not inherited otherwise.
                        $keeps_null_from_default = $parameter->hasDefaultValue() &&
                            $parameter->getDefaultValueLiteralType()->isType(NullType::instance(false)) &&
                            !$parameter_type->hasRealTypeSet();
                        if (!$keeps_null_from_default) {
                            $parent_parameter_type = $parent_parameter_type->nonNullableClone();
                        }
                    }
                    $parameter->setUnionType($parent_parameter_type->eraseRealTypeSetRecursively()->withRealTypeSet($parameter_type->getRealTypeSet()));
                    if ($keeps_null_from_default) {
                        $parameter->setHasNullFromDefault();
                    }
                    if ($parameter->getFlags() & Parameter::PARAM_MODIFIER_FLAGS) {
                        self::inheritPromotedPropertyType($code_base, $method, $parameter, $parent_parameter_type, $child_class_index);
                    }
                    $method->recordInheritedPHPDocType($i, $overridden_method);
                    $inherited = true;
                    continue;
                }
            }
        }

        if ($overridden_method->getParamOutTypeMap()) {
            self::inheritParamOutTypes($method, $overridden_method, $match_parameters_by_name ? $o_phpdoc_parameter_map : null);
        }

        $parent_phpdoc_return_type = $overridden_method->getUnionType();
        if (!$parent_phpdoc_return_type->isEmpty()) {
            $phpdoc_return_type = $method->getUnionType();
            if ($phpdoc_return_type->isEmpty()) {
                $method->setUnionType($parent_phpdoc_return_type);
                self::maybeInheritConditionalReturnType($method, $overridden_method);
                $method->recordInheritedPHPDocType(-1, $overridden_method);
                $inherited = true;
            } else {
                self::maybeInheritCommentReturnType($code_base, $method, $overridden_method, $parent_phpdoc_return_type);
            }
        }
        if ($inherited) {
            // The inherited types may contain the template types of the class (`@extends Parent<T>`).
            $method->checkForTemplateTypes();
        }
    }

    /**
     * The method $clone_source that this copy of an inherited method was cloned from may have inherited (at)param-out types
     * after this copy was created (see inheritParamOutTypes()): take those.
     */
    private static function inheritParamOutTypesFromCloneSource(CodeBase $code_base, Method $method, Method $clone_source): void
    {
        $param_out_type_map = $method->getParamOutTypeMap();
        foreach ($clone_source->getParamOutTypeMap() as $name => $type) {
            if (isset($param_out_type_map[$name])) {
                continue;
            }
            if ($type->hasTemplateTypeRecursive()) {
                $template_parameter_type_map = self::getCloneSourceTemplateParameterTypeMap($code_base, $method->getClass($code_base), $clone_source);
                // (Not the template types that the method declares itself)
                foreach ($clone_source->getOwnTemplateTypeList() as $method_template_type) {
                    unset($template_parameter_type_map[$method_template_type->getName()]);
                }
                if (\count($template_parameter_type_map) > 0) {
                    $type = $type->withTemplateParameterTypeMap($template_parameter_type_map);
                }
            }
            $method->setParamOutType($name, $type);
        }
    }

    /**
     * A parameter passed by reference without an (at)param-out annotation of its own has the one of the parameter that it overrides,
     * if that is passed by reference as well.
     *
     * @param ?array<string,Parameter> $o_parameter_map the parameters of $overridden_method by name, to match the parameters by name instead of by position
     */
    private static function inheritParamOutTypes(Method $method, Method $overridden_method, ?array $o_parameter_map): void
    {
        $o_param_out_type_map = $overridden_method->getParamOutTypeMap();
        $param_out_type_map = $method->getParamOutTypeMap();
        $o_parameter_list = $overridden_method->getParameterList();
        foreach ($method->getParameterList() as $i => $parameter) {
            $name = $parameter->getName();
            if (isset($param_out_type_map[$name]) || !$parameter->isPassByReference()) {
                continue;
            }
            $o_parameter = $o_parameter_map !== null ? ($o_parameter_map[$name] ?? null) : ($o_parameter_list[$i] ?? null);
            if (!$o_parameter || !$o_parameter->isPassByReference()) {
                continue;
            }
            $type = $o_param_out_type_map[$o_parameter->getName()] ?? null;
            if ($type) {
                $method->setParamOutType($name, $type);
            }
        }
    }

    /**
     * The promoted property declared by $parameter, which inherited the phpdoc type $parent_parameter_type of the
     * overridden method's parameter, has no type of its own either: it gets the same phpdoc type.
     * So do the copies of the property in the descendants of the class, which inherited it before (Clazz::addProperty()).
     *
     * @param ?array<string,list<FullyQualifiedClassName>> $child_class_index CodeBase::getDirectChildClassIndex(), built on demand
     */
    private static function inheritPromotedPropertyType(
        CodeBase $code_base,
        Method $method,
        Parameter $parameter,
        UnionType $parent_parameter_type,
        ?array &$child_class_index
    ): void {
        $class = $method->getClass($code_base);
        $name = $parameter->getName();
        if (!$class->hasPropertyWithName($code_base, $name)) {
            return;
        }
        $property = $class->getPropertyByName($code_base, $name);
        $property_fqsen = $property->getFQSEN();
        if (!$property->getPhanFlagsHasState(Flags::IS_PROMOTED_PROPERTY) || $property->getDefiningFQSEN() !== $property_fqsen) {
            return;
        }
        $phpdoc_type = $parent_parameter_type->eraseRealTypeSetRecursively();
        self::setInheritedPropertyType($property, $phpdoc_type);

        $child_class_index ??= $code_base->getDirectChildClassIndex();
        $class_fqsen = $class->getFQSEN();
        $queue = [$class_fqsen];
        $visited = [];
        while (($fqsen = \array_pop($queue)) !== null) {
            foreach ($child_class_index[$fqsen->__toString()] ?? [] as $child_fqsen) {
                $child_fqsen_string = $child_fqsen->__toString();
                if (isset($visited[$child_fqsen_string])) {
                    continue;
                }
                $visited[$child_fqsen_string] = true;
                $queue[] = $child_fqsen;
                $copy_fqsen = FullyQualifiedPropertyName::make($child_fqsen, $name);
                if (!$code_base->hasPropertyWithFQSEN($copy_fqsen)) {
                    continue;
                }
                $copy = $code_base->getPropertyByFQSEN($copy_fqsen);
                if ($copy->getDefiningFQSEN() !== $property_fqsen) {
                    // The descendant redeclares the property.
                    continue;
                }
                $copy_type = $phpdoc_type;
                if ($copy_type->hasTemplateTypeRecursive() && $code_base->hasClassWithFQSEN($child_fqsen)) {
                    // The copy has the template types of the class mapped (`@extends C<int>` on the descendant).
                    $ancestor_visited = [];
                    $ancestor_type = $code_base->getClassByFQSEN($child_fqsen)->getInstantiatedAncestorType($code_base, $class_fqsen, [], $ancestor_visited);
                    if ($ancestor_type) {
                        $copy_type = $copy_type->withTemplateParameterTypeMap($ancestor_type->getTemplateParameterTypeMap($code_base));
                    }
                }
                self::setInheritedPropertyType($copy, $copy_type);
            }
        }
    }

    private static function setInheritedPropertyType(Property $property, UnionType $phpdoc_type): void
    {
        $property->setUnionType($phpdoc_type->withRealTypeSet($property->getUnionType()->getRealTypeSet()));
        // Also the declared type, which the checks of assignments to the property compare with (like an (at)var).
        $property->setPHPDocUnionType($phpdoc_type);
    }

    /**
     * Inherit the parent's conditional return type (`(at)return ($x is null ? A : B)`) when the child has no (at)return of its own.
     * Parameters renamed by the child are renamed in the inherited conditional by position.
     */
    private static function maybeInheritConditionalReturnType(Method $method, Method $overridden_method): void
    {
        if ($method->getConditionalReturnType()) {
            return;
        }
        $conditional = $overridden_method->getConditionalReturnType();
        if (!$conditional) {
            return;
        }
        $comment = $method->getComment();
        if ($comment && $comment->hasReturnUnionType() && !$comment->getReturnType()->isEmpty()) {
            // This comment explicitly specified the desired return type.
            return;
        }
        $name_map = [];
        $child_parameter_list = $method->getParameterList();
        foreach ($overridden_method->getParameterList() as $i => $parent_parameter) {
            $child_parameter = $child_parameter_list[$i] ?? null;
            if ($child_parameter && $child_parameter->getName() !== $parent_parameter->getName()) {
                $name_map[$parent_parameter->getName()] = $child_parameter->getName();
            }
        }
        $method->setConditionalReturnType($name_map ? $conditional->withRenamedParams($name_map) : $conditional);
    }

    /**
     * @param Method $method a method which has a union type, but is permitted to inherit a more specific type.
     * @param UnionType $inherited_union_type a non-empty union type
     */
    private static function maybeInheritCommentReturnType(CodeBase $code_base, Method $method, Method $overridden_method, UnionType $inherited_union_type): void
    {
        $comment = $method->getComment();
        if ($comment && $comment->hasReturnUnionType()) {
            if (!$comment->getReturnType()->isEmpty()) {
                // This comment explicitly specified the desired return type.
                // Give up on inheriting
                return;
            }
        }
        if ($inherited_union_type->isExclusivelyNarrowedFormOf($code_base, $method->getUnionType())) {
            if (!$inherited_union_type->isEqualTo($method->getUnionType())) {
                // The return type changed (e.g. a second interface narrowed it), so a conditional inherited
                // from an earlier overridden method no longer describes it.
                $method->setConditionalReturnType(null);
            }
            $method->setUnionType($inherited_union_type);
            self::maybeInheritConditionalReturnType($method, $overridden_method);
            $method->recordInheritedPHPDocType(-1, $overridden_method);
        }
    }

    /**
     * Emit an $issue_type instance corresponding to a potential runtime inheritance warning/error
     *
     * @param CodeBase $code_base
     * @param Method $method
     * @param Method $overridden_method the overridden method
     * @param string $issue_type the ParamSignatureRealMismatch* (issue type if overriding user-defined method)
     * @param string $internal_issue_type the ParamSignatureRealMismatch* (issue type if overriding internal method)
     * @param string $phpdoc_issue_type the ParamSignaturePHPDocMismatch* (issue type if overriding internal method)
     * @param ?int $lineno
     * @param int|string ...$args
     */
    private static function emitSignatureRealMismatchIssue(
        CodeBase $code_base,
        Method $method,
        Method $overridden_method,
        string $issue_type,
        string $internal_issue_type,
        string $phpdoc_issue_type,
        ?int $lineno,
        int|string ...$args
    ): void {
        if ($method->isFromPHPDoc() && $overridden_method->isPHPInternal()) {
            $overridden_class = $overridden_method->getClass($code_base);
            if ($overridden_class->isInterface() && self::hasNonInterfaceAncestorOverride($code_base, $method)) {
                return;
            }
        }
        if ($method->isFromPHPDoc() || $overridden_method->isFromPHPDoc()) {
            Issue::maybeEmit(
                $code_base,
                $method->getContext(),
                $phpdoc_issue_type,
                $lineno ?? $method->getFileRef()->getLineNumberStart(),
                $method->toRealSignatureString(),
                $overridden_method->toRealSignatureString(),
                ...array_merge($args, [
                    $overridden_method->getFileRef()->getFile(),
                    $overridden_method->getFileRef()->getLineNumberStart(),
                ])
            );
        } elseif ($overridden_method->isPHPInternal()) {
            Issue::maybeEmit(
                $code_base,
                $method->getContext(),
                $internal_issue_type,
                $lineno ?? $method->getFileRef()->getLineNumberStart(),
                $method->toRealSignatureString(),
                $overridden_method->toRealSignatureString(),
                ...$args
            );
        } else {
            Issue::maybeEmit(
                $code_base,
                $method->getContext(),
                $issue_type,
                $lineno ?? $method->getFileRef()->getLineNumberStart(),
                $method->toRealSignatureString(),
                $overridden_method->toRealSignatureString(),
                ...array_merge($args, [
                    $overridden_method->getFileRef()->getFile(),
                    $overridden_method->getFileRef()->getLineNumberStart(),
                ])
            );
        }
    }

    private static function analyzeParameterTypesDocblockSignaturesMatch(
        CodeBase $code_base,
        FunctionInterface $method
    ): void {
        $phpdoc_parameter_map = $method->getPHPDocParameterTypeMap();
        if (\count($phpdoc_parameter_map) === 0) {
            // nothing to check.
            return;
        }
        $real_parameter_list = $method->getRealParameterList();
        foreach ($real_parameter_list as $i => $parameter) {
            $real_param_type = $parameter->getNonVariadicUnionType();
            if ($real_param_type->isEmpty()) {
                continue;
            }
            $phpdoc_param_union_type = $phpdoc_parameter_map[$parameter->getName()] ?? null;
            if ($phpdoc_param_union_type && !$phpdoc_param_union_type->isEmpty()) {
                $comment = $method->getComment();
                // `(at)param self::MODE_* $mode`: the class constant is read as `mixed`, which says nothing about the real type.
                $has_class_constant_type = $comment !== null && $comment->hasClassConstantTypeForParameter($parameter->getName());
                self::tryToAssignPHPDocTypeToParameter($code_base, $method, $i, $parameter, $real_param_type, $phpdoc_param_union_type, $has_class_constant_type);
            }
        }
        self::recordOutputReferences($method);
    }

    private static function tryToAssignPHPDocTypeToParameter(
        CodeBase $code_base,
        FunctionInterface $method,
        int $i,
        Parameter $parameter,
        UnionType $real_param_type,
        UnionType $phpdoc_param_union_type,
        bool $has_class_constant_type = false
    ): void {
        $context = $method->getContext();
        $resolved_real_param_type = $real_param_type->withStaticResolvedInContext($context);
        if ($has_class_constant_type) {
            // The `mixed` that the class constant was read as is not what was written.
            // The other types of the annotation are still checked (`self::MODE|string` for `int`), as they are below:
            // with `?int|?string` as `int|string|null`.
            // The real type stays the type of the parameter: the value of the constant is not one of the other types.
            $normalized_real_param_type = $resolved_real_param_type->asNormalizedTypes();
            // (Without the `mixed` before the types are normalized: `mixed|null` is `mixed` then, and an explicit `null` is checked)
            $other_phpdoc_types = $phpdoc_param_union_type->makeFromFilter(static function (Type $type): bool {
                return !($type instanceof MixedType);
            });
            foreach ($other_phpdoc_types->asNormalizedTypes()->getTypeSet() as $phpdoc_type) {
                if (!$phpdoc_type->isExclusivelyNarrowedFormOrEquivalentTo($normalized_real_param_type, $context, $code_base)) {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::TypeMismatchDeclaredParam,
                        self::guessCommentParamLineNumber($method, $parameter) ?: $context->getLineNumberStart(),
                        $parameter->getName(),
                        $method->getName(),
                        $phpdoc_type->__toString(),
                        $real_param_type->__toString()
                    );
                }
            }
            return;
        }

        // Normalize both types to handle cases like ?string|?int vs string|int|null
        // This prevents false positives when different nullability styles represent the same type
        $normalized_phpdoc = $phpdoc_param_union_type->asNormalizedTypes();
        $normalized_real = $resolved_real_param_type->asNormalizedTypes();

        // If the normalized types are equal, they're compatible - skip individual type checks
        if ($normalized_phpdoc->isEqualTo($normalized_real)) {
            $is_exclusively_narrowed = true;
        } else {
            $is_exclusively_narrowed = true;
            foreach ($phpdoc_param_union_type->getTypeSet() as $phpdoc_type) {
                // Make sure that the commented type is a narrowed
                // or equivalent form of the syntax-level declared
                // return type.
                if (!$phpdoc_type->isExclusivelyNarrowedFormOrEquivalentTo(
                    $resolved_real_param_type,
                    $context,
                    $code_base
                ) && !($phpdoc_type->isNullable() && $phpdoc_type->isExclusivelyNarrowedFormOrEquivalentTo(
                    // `?int` for `int|string|null`, which is `?int|?string`
                    $normalized_real,
                    $context,
                    $code_base
                ))
                ) {
                    $is_exclusively_narrowed = false;
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::TypeMismatchDeclaredParam,
                        self::guessCommentParamLineNumber($method, $parameter) ?: $context->getLineNumberStart(),
                        $parameter->getName(),
                        $method->getName(),
                        $phpdoc_type->__toString(),
                        $real_param_type->__toString()
                    );
                }
            }
        }
        // TODO: test edge cases of variadic signatures
        if ($is_exclusively_narrowed && Config::getValue('prefer_narrowed_phpdoc_param_type')) {
            $normalized_phpdoc_param_union_type = self::normalizeNarrowedParamType($phpdoc_param_union_type, $real_param_type);
            if ($normalized_phpdoc_param_union_type) {
                $param_to_modify = $method->getParameterList()[$i] ?? null;
                if ($param_to_modify) {
                    // TODO: Maybe have two different sets of methods for setUnionType and setCallerUnionType, this is easy to mix up for variadics.
                    $param_to_modify->setUnionType($normalized_phpdoc_param_union_type->withRealTypeSet($real_param_type->getRealTypeSet()));
                }
            } else {
                $comment = $method->getComment();
                if ($comment === null) {
                    return;
                }
                // This check isn't urgent to fix, and is specific to nullable casting rules,
                // so use a different issue type.
                $param_name = $parameter->getName();
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::TypeMismatchDeclaredParamNullable,
                    self::guessCommentParamLineNumber($method, $parameter) ?: $context->getLineNumberStart(),
                    $param_name,
                    $method->getName(),
                    $phpdoc_param_union_type->__toString(),
                    $real_param_type->__toString()
                );
            }
        }
    }

    private static function guessCommentParamLineNumber(FunctionInterface $method, Parameter $param): ?int
    {
        $comment = $method->getComment();
        if ($comment === null) {
            return null;
        }
        $parameter_map = $comment->getParameterMap();
        $comment_param = $parameter_map[$param->getName()] ?? null;
        if (!$comment_param) {
            return null;
        }
        return $comment_param->getLineno();
    }

    /**
     * Guesses the return number of a method's PHPDoc's (at)return statement.
     * Returns null if that could not be found.
     * @internal
     */
    public static function guessCommentReturnLineNumber(FunctionInterface $method): ?int
    {
        $comment = $method->getComment();
        if ($comment === null) {
            return null;
        }
        if (!$comment->hasReturnUnionType()) {
            return null;
        }
        return $comment->getReturnLineno();
    }

    private static function recordOutputReferences(FunctionInterface $method): void
    {
        foreach ($method->getOutputReferenceParamNames() as $output_param_name) {
            foreach ($method->getRealParameterList() as $parameter) {
                // TODO: Emit an issue if the (at)phan-output-reference is on a non-reference (at)param?
                if ($parameter->getName() === $output_param_name && $parameter->isPassByReference()) {
                    $parameter->setIsOutputReference();
                }
            }
        }
    }

    /**
     * Forbid these two types of narrowing:
     * 1. Forbid inferring a type of null from "(at)param null $x" for foo(?int $x = null)
     *    The phpdoc is probably nonsense.
     * 2. Forbid inferring a type of `T` from "(at)param T $x" for foo(?T $x = null)
     *    The phpdoc is probably shorthand.
     *
     * Annotations may be added in the future to support this, e.g. "(at)param T $x (at)phan-not-null"
     *
     * @return ?UnionType
     *         - normalized version of $phpdoc_param_union_type (possibly same object)
     *           if Phan should proceed using phpdoc type instead of real types. (Converting T|null to ?T)
     *         - null if the type is an invalid narrowing, and Phan should warn.
     */
    public static function normalizeNarrowedParamType(UnionType $phpdoc_param_union_type, UnionType $real_param_type): ?UnionType
    {
        if ($phpdoc_param_union_type->isNeverType() || $phpdoc_param_union_type->isNull()) {
            // Return the phpdoc 'never' type so that it can override the nullable type.
            return $phpdoc_param_union_type;
        }
        if (!$real_param_type->containsNullable() || $phpdoc_param_union_type->containsNullable()) {
            // We already validated that the other casts were supported.
            return $phpdoc_param_union_type;
        }
        $real_type_set = $real_param_type->getTypeSet();
        if (\count($real_type_set) === 1 && \get_class(\reset($real_type_set)) === MixedType::class) {
            // `mixed` is not `?T`: it is the only real type for what has none (`(at)param resource $stream` for `mixed $stream`),
            // and what the phpdoc type narrows it to does not have to include null.
            return $phpdoc_param_union_type;
        }
        $has_null = $phpdoc_param_union_type->hasType(NullType::instance(false));
        if (!$has_null) {
            // Attempting to narrow nullable to non-nullable is usually a mistake, currently not supported.
            return null;
        }
        // Create a clone, converting "T|S|null" to "?T|?S"
        return $phpdoc_param_union_type->nullableClone()->withoutType(NullType::instance(false));
    }

    /**
     * Warns if a method is overriding a final method
     */
    private static function warnOverridingFinalMethod(CodeBase $code_base, Method $method, Clazz $class, Method $overridden_method): void
    {
        if ($method->isFromPHPDoc()) {
            // TODO: Track phpdoc methods separately from real methods
            if ($class->checkHasSuppressIssueAndIncrementCount(Issue::AccessOverridesFinalMethodPHPDoc)) {
                return;
            }
            Issue::maybeEmit(
                $code_base,
                $method->getContext(),
                Issue::AccessOverridesFinalMethodPHPDoc,
                $method->getFileRef()->getLineNumberStart(),
                $method->getFQSEN(),
                $overridden_method->getFQSEN(),
                $overridden_method->getFileRef()->getFile(),
                $overridden_method->getFileRef()->getLineNumberStart()
            );
        } elseif ($overridden_method->isPHPInternal()) {
            Issue::maybeEmit(
                $code_base,
                $method->getContext(),
                Issue::AccessOverridesFinalMethodInternal,
                $method->getFileRef()->getLineNumberStart(),
                $method->getFQSEN(),
                $overridden_method->getFQSEN()
            );
        } else {
            $issue_type = Issue::AccessOverridesFinalMethod;

            try {
                $o_clazz = $overridden_method->getDefiningClass($code_base);
                if ($o_clazz->isTrait()) {
                    $issue_type = Issue::AccessOverridesFinalMethodInTrait;
                }
            } catch (CodeBaseException) {
            }

            Issue::maybeEmit(
                $code_base,
                $method->getContext(),
                $issue_type,
                $method->getFileRef()->getLineNumberStart(),
                $method->getFQSEN(),
                $overridden_method->getFQSEN(),
                $overridden_method->getFileRef()->getFile(),
                $overridden_method->getFileRef()->getLineNumberStart()
            );
        }
    }
}

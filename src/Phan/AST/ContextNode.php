<?php

declare(strict_types=1);

namespace Phan\AST;

use AssertionError;
use ast;
use ast\Node;
use Error;
use Exception;
use Phan\Analysis\AssignedPropertyIntersectionTypes;
use Phan\Analysis\ConditionVisitor;
use Phan\Analysis\TraitUsingClasses;
use Phan\CodeBase;
use Phan\Config;
use Phan\Exception\CodeBaseException;
use Phan\Exception\EmptyFQSENException;
use Phan\Exception\FQSENException;
use Phan\Exception\IssueException;
use Phan\Exception\NodeException;
use Phan\Exception\NullsafeShortCircuitException;
use Phan\Exception\RecursionDepthException;
use Phan\Exception\TraitHostMemberException;
use Phan\Exception\UnanalyzableException;
use Phan\Exception\UnanalyzableMagicPropertyException;
use Phan\Issue;
use Phan\IssueFixSuggester;
use Phan\Language\Context;
use Phan\Language\Element\ClassConstant;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\Flags;
use Phan\Language\Element\Func;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Element\GlobalConstant;
use Phan\Language\Element\Method;
use Phan\Language\Element\Parameter;
use Phan\Language\Element\Property;
use Phan\Language\Element\TraitAdaptations;
use Phan\Language\Element\TraitAliasSource;
use Phan\Language\Element\Variable;
use Phan\Language\FQSEN;
use Phan\Language\FQSEN\FullyQualifiedClassConstantName;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedFunctionName;
use Phan\Language\FQSEN\FullyQualifiedGlobalConstantName;
use Phan\Language\FQSEN\FullyQualifiedMethodName;
use Phan\Language\FQSEN\FullyQualifiedPropertyName;
use Phan\Language\Type;
use Phan\Language\Type\ClassStringType;
use Phan\Language\Type\IntersectionType;
use Phan\Language\Type\LiteralStringType;
use Phan\Language\Type\MixedType;
use Phan\Language\Type\NullType;
use Phan\Language\Type\ObjectType;
use Phan\Language\Type\StaticOrSelfType;
use Phan\Language\Type\StringType;
use Phan\Language\Type\TemplateType;
use Phan\Language\UnionType;
use Phan\Library\None;
use Phan\Plugin\ConfigPluginSet;

use function implode;
use function is_object;
use function is_string;
use function strcasecmp;
use function strtolower;

/**
 * Methods for an AST node in context
 * @phan-file-suppress PhanPluginDescriptionlessCommentOnPublicMethod
 */
class ContextNode
{

    /** @var CodeBase The code base within which we're operating */
    private $code_base;

    /** @var array<string,FullyQualifiedGlobalConstantName> FQSENs of true/false/null in a namespace, by namespace and name */
    private static $special_constant_fqsen_in_namespace = [];

    /** @var Context The context in which we are requesting information about the Node $this->node */
    private $context;

    /** @var Node|string|float|int|null the node which we're requesting information about. */
    private $node;

    /** @var bool false if getFunctionFromNode() should not report PhanUndeclaredFunction (for type inference that the analysis of the call repeats) */
    private $report_undeclared_function = true;

    /** @var ?\Closure():bool returns true if the call is guarded by function_exists(), only computed when the function is undeclared */
    private $is_guarded_by_function_exists = null;

    /**
     * @var bool true while the type of an expression is inferred before the expression itself is analyzed (the iterable of a `foreach`):
     * getFunctionFromNode() does not report PhanUndeclaredFunction then, the analysis of the call does.
     * @internal
     */
    public static $is_inferring_type_before_analysis = false;

    /**
     * @param CodeBase $code_base The code base within which we're operating
     * @param Context $context The context in which we are requesting information about the Node.
     * @param ?(Node|string|float|int) $node the node which we're requesting information about.
     */
    public function __construct(
        CodeBase $code_base,
        Context $context,
        $node
    ) {
        $this->code_base = $code_base;
        $this->context = $context;
        $this->node = $node;
    }

    /**
     * Get a list of fully qualified names from a node
     *
     * @return list<string>
     * @throws FQSENException if the node has invalid names
     * @suppress PhanUnreferencedPublicMethod this used to be used
     */
    public function getQualifiedNameList(): array
    {
        if (!($this->node instanceof Node)) {
            return [];
        }

        $union_type = UnionType::empty();
        foreach ($this->node->children as $name_node) {
            $union_type = $union_type->withUnionType(UnionTypeVisitor::unionTypeFromClassNode(
                $this->code_base,
                $this->context,
                $name_node
            ));
        }
        return \array_map('strval', $union_type->getTypeSet());
    }

    /**
     * Get a fully qualified name from a node
     * @throws FQSENException if the node is invalid
     * @internal TODO: Stop using this
     */
    public function getQualifiedName(): string
    {
        return UnionTypeVisitor::unionTypeFromClassNode(
            $this->code_base,
            $this->context,
            $this->node
        )->__toString();
    }

    /**
     * Gets the list of possible FQSENs for a trait.
     * NOTE: does not validate that it is really used on a trait
     * @return list<FullyQualifiedClassName>
     * @throws FQSENException
     */
    public function getTraitFQSENList(): array
    {
        if (!($this->node instanceof Node)) {
            return [];
        }

        /**
         * @param Node|int|string|float|null $name_node
         * @throws FQSENException
         */
        $result = [];
        foreach ($this->node->children as $name_node) {
            $trait_fqsen = (new ContextNode(
                $this->code_base,
                $this->context,
                $name_node
            ))->getTraitFQSEN([]);
            if ($trait_fqsen) {
                // Should never be null but check anyway
                // TODO warn
                $result[] = $trait_fqsen;
            }
        }
        return $result;
    }

    /**
     * Gets the FQSEN for a trait.
     * NOTE: does not validate that it is really used on a trait
     * @param array<string,TraitAdaptations> $adaptations_map
     * @return ?FullyQualifiedClassName (If this returns null, the caller is responsible for emitting an issue or falling back)
     * @throws FQSENException hopefully impossible
     */
    public function getTraitFQSEN(array $adaptations_map): ?FullyQualifiedClassName
    {
        // TODO: In a subsequent PR, try to make trait analysis work when $adaptations_map has multiple possible traits.
        $trait_fqsen_string = $this->getQualifiedName();
        if ($trait_fqsen_string === '') {
            if (\count($adaptations_map) === 1) {
                return \reset($adaptations_map)->getTraitFQSEN();
            } else {
                return null;
            }
        }
        return FullyQualifiedClassName::fromStringInContext(
            $trait_fqsen_string,
            $this->context
        );
    }

    /**
     * Get a list of traits adaptations from a node of kind ast\AST_TRAIT_ADAPTATIONS
     * (with fully qualified names and `as`/`instead` info)
     *
     * @param list<FullyQualifiedClassName> $trait_fqsen_list TODO: use this for sanity check
     *
     * @return array<string,TraitAdaptations> maps the lowercase trait fqsen to the corresponding adaptations.
     *
     * @throws UnanalyzableException (should be caught and emitted as an issue)
     */
    public function getTraitAdaptationsMap(array $trait_fqsen_list): array
    {
        if (!($this->node instanceof Node)) {
            return [];
        }

        // NOTE: This fetches fully qualified names more than needed,
        // but this isn't optimized, since traits aren't frequently used in classes.

        $adaptations_map = [];
        foreach ($trait_fqsen_list as $trait_fqsen) {
            $adaptations_map[\strtolower($trait_fqsen->__toString())] = new TraitAdaptations($trait_fqsen);
        }

        foreach ($this->node->children as $adaptation_node) {
            if (!$adaptation_node instanceof Node) {
                throw new AssertionError('Expected adaptation_node to be Node');
            }
            if ($adaptation_node->kind === ast\AST_TRAIT_ALIAS) {
                $this->handleTraitAlias($adaptations_map, $adaptation_node);
            } elseif ($adaptation_node->kind === ast\AST_TRAIT_PRECEDENCE) {
                $this->handleTraitPrecedence($adaptations_map, $adaptation_node);
            } else {
                throw new AssertionError("Unknown adaptation node kind " . $adaptation_node->kind);
            }
        }
        return $adaptations_map;
    }

    /**
     * Handles a node of kind ast\AST_TRAIT_ALIAS, modifying the corresponding TraitAdaptations instance
     * @param array<string,TraitAdaptations> $adaptations_map
     * @param Node $adaptation_node
     */
    private function handleTraitAlias(array $adaptations_map, Node $adaptation_node): void
    {
        $trait_method_node = $adaptation_node->children['method'];
        if (!$trait_method_node instanceof Node) {
            throw new AssertionError("Expected node for trait alias");
        }
        $trait_original_class_name_node = $trait_method_node->children['class'];
        $trait_original_method_name = $trait_method_node->children['method'];
        $trait_new_method_name = $adaptation_node->children['alias'] ?? $trait_original_method_name;
        if (!\is_string($trait_original_method_name)) {
            $this->emitIssue(
                Issue::InvalidTraitUse,
                $trait_original_class_name_node->lineno ?? 0,
                "Expected original method name of a trait use to be a string"
            );
            return;
        }
        if (!\is_string($trait_new_method_name)) {
            $this->emitIssue(
                Issue::InvalidTraitUse,
                $trait_original_class_name_node->lineno ?? 0,
                "Expected new method name of a trait use to be a string"
            );
            return;
        }
        try {
            $trait_fqsen = (new ContextNode(
                $this->code_base,
                $this->context,
                $trait_original_class_name_node
            ))->getTraitFQSEN($adaptations_map);
        } catch (FQSENException $e) {
            $this->emitIssue(
                Issue::InvalidTraitUse,
                $trait_original_class_name_node->lineno ?? 0,
                $e->getMessage()
            );
            return;
        }
        if ($trait_fqsen === null) {
            // E.g. `use A, B { foo as bar; }` is valid PHP when exactly one of the traits has a method foo.
            // The traits may not have been parsed yet, so this is resolved when the class imports the methods of the traits
            // (see Clazz::resolveTraitAliasesWithoutSourceTrait())
            $alias_source = new TraitAliasSource($trait_original_method_name, $adaptation_node->lineno ?? 0, $adaptation_node->flags ?? 0);
            foreach ($adaptations_map as $adaptations_info) {
                $adaptations_info->alias_methods_without_source_trait[$trait_new_method_name] = $alias_source;
            }
            return;
        }

        $fqsen_key = \strtolower($trait_fqsen->__toString());

        $adaptations_info = $adaptations_map[$fqsen_key] ?? null;
        if ($adaptations_info === null) {
            // This will probably correspond to a PHP fatal error, but keep going anyway.
            $this->emitIssue(
                Issue::RequiredTraitNotAdded,
                $trait_original_class_name_node->lineno ?? 0,
                $trait_fqsen->__toString()
            );
            return;
        }
        // TODO: Could check for duplicate alias method occurrences, but `php -l` would do that for you in some cases
        $adaptations_info->alias_methods[$trait_new_method_name] = new TraitAliasSource($trait_original_method_name, $adaptation_node->lineno ?? 0, $adaptation_node->flags ?? 0);
        // Handle `use MyTrait { myMethod as private; }` by skipping the original method.
        // TODO: Do this a cleaner way.
        if (strcasecmp($trait_new_method_name, $trait_original_method_name) === 0) {
            $adaptations_info->hidden_methods[\strtolower($trait_original_method_name)] = true;
        }
    }

    /**
     * @param string|int|float|bool|Type|UnionType|FQSEN ...$parameters
     * Template parameters for the issue's error message.
     * If these are objects, they should define __toString()
     */
    private function emitIssue(
        string $issue_type,
        int $lineno,
        FQSEN|Type|UnionType|bool|float|int|string ...$parameters
    ): void {
        Issue::maybeEmit(
            $this->code_base,
            $this->context,
            $issue_type,
            $lineno,
            ...$parameters
        );
    }

    /**
     * Handles a node of kind ast\AST_TRAIT_PRECEDENCE, modifying the corresponding TraitAdaptations instance
     * @param array<string,TraitAdaptations> $adaptations_map
     * @param Node $adaptation_node
     * @throws UnanalyzableException (should be caught and emitted as an issue)
     */
    private function handleTraitPrecedence(array $adaptations_map, Node $adaptation_node): void
    {
        // TODO: Should also verify that the original method exists, in a future PR?
        $trait_method_node = $adaptation_node->children['method'];
        if (!$trait_method_node instanceof Node) {
            throw new AssertionError("Expected node for trait use");
        }
        // $trait_chosen_class_name_node = $trait_method_node->children['class'];
        $trait_chosen_method_name = $trait_method_node->children['method'];
        $trait_chosen_class_name_node = $trait_method_node->children['class'];
        if (!is_string($trait_chosen_method_name)) {
            $this->emitIssue(
                Issue::InvalidTraitUse,
                $trait_method_node->lineno ?? 0,
                "Expected the insteadof method's name to be a string"
            );
            return;
        }

        try {
            $trait_chosen_fqsen = (new ContextNode(
                $this->code_base,
                $this->context,
                $trait_chosen_class_name_node
            ))->getTraitFQSEN($adaptations_map);
        } catch (FQSENException $e) {
            $this->emitIssue(
                Issue::InvalidTraitUse,
                $trait_method_node->lineno ?? 0,
                $e->getMessage()
            );
            return;
        }


        if (!$trait_chosen_fqsen) {
            throw new UnanalyzableException(
                $trait_chosen_class_name_node,
                "This shouldn't happen. Could not determine trait fqsen for trait with higher precedence for method $trait_chosen_method_name"
            );
        }

        if (($adaptations_map[\strtolower($trait_chosen_fqsen->__toString())] ?? null) === null) {
            // This will probably correspond to a PHP fatal error, but keep going anyway.
            $this->emitIssue(
                Issue::RequiredTraitNotAdded,
                $trait_chosen_class_name_node->lineno ?? 0,
                $trait_chosen_fqsen->__toString()
            );
        }

        // This is the class which will have the method hidden
        foreach ($adaptation_node->children['insteadof']->children as $trait_insteadof_class_name) {
            if (!$trait_insteadof_class_name instanceof Node) {
                // Fallback parser issue?
                continue;
            }
            try {
                $trait_insteadof_fqsen = (new ContextNode(
                    $this->code_base,
                    $this->context,
                    $trait_insteadof_class_name
                ))->getTraitFQSEN($adaptations_map);
            } catch (\Exception) {
                $trait_insteadof_fqsen = null;
            }
            if (!$trait_insteadof_fqsen) {
                throw new UnanalyzableException(
                    $trait_insteadof_class_name,
                    "This shouldn't happen. Could not determine trait fqsen for trait with lower precedence for method $trait_chosen_method_name"
                );
            }

            $fqsen_key = \strtolower($trait_insteadof_fqsen->__toString());

            $adaptations_info = $adaptations_map[$fqsen_key] ?? null;
            if ($adaptations_info === null) {
                // TODO: Make this into an issue type
                $this->emitIssue(
                    Issue::RequiredTraitNotAdded,
                    $trait_insteadof_class_name->lineno ?? 0,
                    $trait_insteadof_fqsen->__toString()
                );
                continue;
            }
            $adaptations_info->hidden_methods[strtolower($trait_chosen_method_name)] = true;
        }
    }

    /**
     * @return string
     * A variable name associated with the given node
     *
     * TODO: Deprecate this and use more precise ways to locate the desired element
     * TODO: Distinguish between the empty string and the lack of a name
     */
    public function getVariableName(): string
    {
        if (!($this->node instanceof Node)) {
            return (string)$this->node;
        }

        $node = $this->node;

        while (($node instanceof Node)
            && ($node->kind !== ast\AST_VAR)
            && ($node->kind !== ast\AST_STATIC)
            && ($node->kind !== ast\AST_MAGIC_CONST)
        ) {
            $node = \reset($node->children);
        }

        if (!($node instanceof Node)) {
            return (string)$node;
        }

        $name_node = $node->children['name'] ?? '';
        if ($name_node === '') {
            return '';
        }

        if ($name_node instanceof Node) {
            // This is nonsense. Give up, but check if it's a type other than int/string.
            // (e.g. to catch typos such as $$this->foo = bar;)
            try {
                $name_node_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $name_node, true);
            } catch (IssueException $exception) {
                Issue::maybeEmitInstance(
                    $this->code_base,
                    $this->context,
                    $exception->getIssueInstance()
                );
                return '';
            }
            static $int_or_string_type;
            if ($int_or_string_type === null) {
                $int_or_string_type = UnionType::fromFullyQualifiedPHPDocString('int|string|null');
            }
            if (!$name_node_type->canCastToUnionType($int_or_string_type, $this->code_base)) {
                $this->emitIssue(Issue::TypeSuspiciousIndirectVariable, $name_node->lineno ?? 0, (string)$name_node_type);
            }

            // return empty string on failure.
            return (string)$name_node_type->asSingleScalarValueOrNull();
        }

        return (string)$name_node;
    }

    // Constants for getClassList() API
    public const CLASS_LIST_ACCEPT_ANY = 0;
    public const CLASS_LIST_ACCEPT_OBJECT = 1;
    public const CLASS_LIST_ACCEPT_OBJECT_OR_CLASS_NAME = 2;

    /**
     * @return array{0:UnionType,1:Clazz[]}
     * @throws CodeBaseException if $ignore_missing_classes == false
     */
    public function getClassListInner(bool $ignore_missing_classes): array
    {
        $node = $this->node;
        if (!($node instanceof Node)) {
            if (\is_string($node)) {
                return [LiteralStringType::instanceForValue($node, false)->asRealUnionType(), []];
            }
            return [UnionType::empty(), []];
        }
        $context = $this->context;
        $node_id = \spl_object_id($node);

        $cached_result = $context->getCachedClassListOfNode($node_id);
        if ($cached_result) {
            // About 25% of requests are cache hits
            return $cached_result;
        }
        $code_base = $this->code_base;
        try {
            $union_type = UnionTypeVisitor::unionTypeFromClassNode(
                $code_base,
                $context,
                $node
            );
        } catch (FQSENException $e) {
            $this->emitIssue(
                $e instanceof EmptyFQSENException ? Issue::EmptyFQSENInClasslike : Issue::InvalidFQSENInClasslike,
                $this->node->lineno ?? $context->getLineNumberStart(),
                $e->getFQSEN()
            );
            $union_type = UnionType::empty();
        }
        if ($union_type->isEmpty()) {
            $result = [$union_type, []];
            $context->setCachedClassListOfNode($node_id, $result);
            return $result;
        }

        $class_list = [];
        try {
            foreach ($union_type->asClassList(
                $code_base,
                $context
            ) as $clazz) {
                $class_list[] = $clazz;
            }
            $result = [$union_type, $class_list];
            $context->setCachedClassListOfNode($node_id, $result);
            return $result;
        } catch (CodeBaseException $e) {
            if ($ignore_missing_classes) {
                // swallow it
                // TODO: Is it appropriate to return class_list
                return [$union_type, $class_list];
            }

            throw $e;
        }
    }
    /**
     * @param bool $ignore_missing_classes
     * If set to true, missing classes will be ignored and
     * exceptions will be inhibited
     *
     * @param int $expected_type_categories
     * If set to CLASS_LIST_ACCEPT_ANY, this will not warn.
     * If set to CLASS_LIST_ACCEPT_OBJECT, this will warn if the inferred type is exclusively non-object types. This will not add classes based on LiteralStringType
     * If set to CLASS_LIST_ACCEPT_OBJECT_OR_CLASS_NAME, this will warn if the inferred type is exclusively non-object and non-string types.
     *
     * @param ?string $custom_issue_type
     * If this exists, emit the given issue type (passing in the class's union type as format arg) instead of the default issue type.
     * The issue type passed in must have exactly one template string parameter (e.g. {CLASS}, {TYPE})
     *
     * @param bool $expand_class_string
     * If false, don't resolve `class-string<Foo>` to `Foo`. Callers resolving `$class::class`
     * (`AST_CLASS_NAME`) must pass false: PHP allows `::class` on an object or a literal class
     * name, but throws a TypeError for a plain string receiver, so a class-string-typed
     * variable must not be treated as valid here even though it is for e.g. `$class::method()`.
     *
     * @return list<Clazz>
     * A list of classes representing the non-native types
     * associated with the given node
     *
     * @throws CodeBaseException
     * An exception is thrown if a non-native type does not have
     * an associated class
     *
     * @throws IssueException
     * An exception is thrown if fetching the requested class name
     * would trigger an issue (e.g. Issue::ContextNotObject)
     */
    public function getClassList(
        bool $ignore_missing_classes = false,
        int $expected_type_categories = self::CLASS_LIST_ACCEPT_ANY,
        ?string $custom_issue_type = null,
        bool $warn_if_wrong_type = true,
        bool $expand_class_string = true
    ): array {
        [$union_type, $class_list] = $this->getClassListInner($ignore_missing_classes);
        if ($union_type->isEmpty()) {
            return [];
        }

        if ($expand_class_string && $expected_type_categories !== self::CLASS_LIST_ACCEPT_OBJECT) {
            // Resolve any `class-string<Foo>` in the union the same way `Foo` itself would
            // resolve, e.g. for `$class::method()` where $class is `class-string<Foo>`. Done
            // unconditionally (not just when $class_list is otherwise empty), since a
            // class-string alternative can be the only union member with the member being
            // looked up, e.g. `A|class-string<B>` where only B declares the method.
            // Only reached when $expected_type_categories accepts a class name (not for
            // instance-call syntax like `$class->method()`), since $class is genuinely a
            // string at runtime - deliberately not special-cased on nullability, to match how
            // a nullable object receiver (`?Foo $obj; $obj::method();`) is already resolved and
            // fully validated without a "possibly null" warning.
            foreach ($union_type->getTypeSet() as $type) {
                if (!($type instanceof ClassStringType)) {
                    continue;
                }
                try {
                    foreach ($type->getClassUnionTypeResolvingBounds()->asClassList($this->code_base, $this->context) as $clazz) {
                        $class_list[] = $clazz;
                    }
                } catch (CodeBaseException $e) {
                    if ($warn_if_wrong_type) {
                        $this->emitIssue(
                            Issue::UndeclaredClass,
                            $this->node->lineno ?? $this->context->getLineNumberStart(),
                            (string)$e->getFQSEN()
                        );
                    }
                } catch (IssueException $e) {
                    if ($warn_if_wrong_type) {
                        Issue::maybeEmitInstance($this->code_base, $this->context, $e->getIssueInstance());
                    }
                }
            }
        }

        if (\count($class_list) === 0) {
            if (!$union_type->hasTypeMatchingCallback(function (Type $type) use ($expected_type_categories): bool {
                if ($this->node instanceof Node) {
                    if ($this->node->kind === ast\AST_NAME) {
                        return $type->isObjectWithKnownFQSEN();
                    }
                    if ($this->node->kind === ast\AST_TYPE) {
                        return $this->node->flags !== ast\flags\TYPE_STATIC;
                    }
                }
                return $type->isObject() || ($type instanceof MixedType) || ($type instanceof TemplateType) || ($expected_type_categories !== self::CLASS_LIST_ACCEPT_OBJECT && $type instanceof StringType);
            })) {
                if ($warn_if_wrong_type) {
                    // Suppress PhanTypeExpectedObjectPropAccess when the expression is
                    // a property access on a plain stdClass. Dynamic properties on
                    // stdClass are globally shared in the CodeBase, so their accumulated
                    // type is contaminated by unrelated usages across the codebase.
                    // This prevents false positives on chained access like
                    // json_decode($x)->data->field, where ->data's globally accumulated
                    // type might be 'string' from other files.
                    if ($custom_issue_type === Issue::TypeExpectedObjectPropAccess
                        && $this->node instanceof Node
                        && ($this->node->kind === ast\AST_PROP || $this->node->kind === ast\AST_NULLSAFE_PROP)
                        && $this->isExpressionDynamicPropAccessOnPlainStdClass($this->node)
                    ) {
                        // Don't warn — the type from stdClass dynamic property is unreliable
                    } else {
                        if ($custom_issue_type === Issue::TypeExpectedObjectPropAccess) {
                            if ($union_type->isType(NullType::instance(false))) {
                                $custom_issue_type = Issue::TypeExpectedObjectPropAccessButGotNull;
                            }
                        }
                        $this->emitIssue(
                            $custom_issue_type ?? ($expected_type_categories !== self::CLASS_LIST_ACCEPT_OBJECT ? Issue::TypeExpectedObjectOrClassName : Issue::TypeExpectedObject),
                            $this->node->lineno ?? $this->context->getLineNumberStart(),
                            ASTReverter::toShortString($this->node),
                            (string)$union_type->asNonLiteralType()
                        );
                    }
                }
            } elseif ($expected_type_categories !== self::CLASS_LIST_ACCEPT_OBJECT) {
                foreach ($union_type->getTypeSet() as $type) {
                    if ($type instanceof LiteralStringType) {
                        $type_value = $type->getValue();
                        try {
                            $fqsen = FullyQualifiedClassName::fromFullyQualifiedString($type_value);
                            if ($this->code_base->hasClassWithFQSEN($fqsen)) {
                                $class_list[] = $this->code_base->getClassByFQSEN($fqsen);
                            } elseif ($warn_if_wrong_type) {
                                $this->emitIssue(
                                    Issue::UndeclaredClass,
                                    $this->node->lineno ?? $this->context->getLineNumberStart(),
                                    (string)$fqsen
                                );
                            }
                        } catch (FQSENException $e) {
                            if ($warn_if_wrong_type) {
                                $this->emitIssue(
                                    $e instanceof EmptyFQSENException ? Issue::EmptyFQSENInClasslike : Issue::InvalidFQSENInClasslike,
                                    $this->node->lineno ?? $this->context->getLineNumberStart(),
                                    $e->getFQSEN()
                                );
                            }
                        }
                    }
                }
            }
        }

        return $class_list;
    }

    /**
     * Returns true if getClassList() resolves this class node (e.g. the class part of
     * `$class::method()`, `$class::$prop`, `$class::CONST` or `new $class()`) to $class only
     * through a `class-string<T>` alternative of its union type, and not also through an object
     * type such as `T|class-string<T>`.
     *
     * Such a string names *some* class that is T or extends/implements T, so what T itself
     * declares is not necessarily all that the runtime class declares.
     */
    public function isClassOnlyNamedByClassString(Clazz $class): bool
    {
        [$union_type, $class_list_without_class_strings] = $this->getClassListInner(true);
        if (\in_array($class, $class_list_without_class_strings, true)) {
            return false;
        }
        foreach ($union_type->getTypeSet() as $type) {
            if (!($type instanceof ClassStringType)) {
                continue;
            }
            try {
                foreach ($type->getClassUnionTypeResolvingBounds()->asClassList($this->code_base, $this->context) as $represented_class) {
                    if ($represented_class === $class) {
                        return true;
                    }
                }
            } catch (CodeBaseException | IssueException) {
                // getClassList() already reported this.
            }
        }
        return false;
    }

    /**
     * Returns true if a static method, static property or class constant that $class lacks must
     * not be reported as undeclared, because this class node names $class only through a
     * `class-string<I>` where I is an interface (see isClassOnlyNamedByClassString()).
     *
     * The string names some class implementing I, which may declare members that I doesn't,
     * e.g. an enum's `cases()` and `from()`, or a static property (an interface can't declare
     * properties at all). Members that I does declare are still resolved through I and validated
     * as usual. A `class-string<C>` for a class C is still treated as declaring only what C
     * declares, the same way an object of type C is.
     */
    public function isInterfaceWithUnknownStaticMembers(Clazz $class): bool
    {
        return $class->isInterface() && $this->isClassOnlyNamedByClassString($class);
    }

    /**
     * Returns true if the receiver of a nullsafe access (`$x?->method()`, `$x?->prop`) with the type $union_type
     * is definitely null, so that the access short-circuits to null without calling the method or accessing the property.
     *
     * This requires the real type to be null (or unknown) as well: after `if (!$x)`, a `?non-zero-int` is
     * `null` in phpdoc but `?0` for real, and `0?->method()` throws. A possibly undefined variable is not
     * definitely null either: the nullsafe operator checks for null, not for undefined.
     */
    public static function isDefinitelyNull(UnionType $union_type): bool
    {
        if (!$union_type->isNull() || $union_type->isPossiblyUndefined()) {
            return false;
        }
        $real_union_type = $union_type->getRealUnionType();
        return $real_union_type->isEmpty() || $real_union_type->isNull();
    }

    /**
     * Returns the method that a plugin (MagicMethodCapability) says handles the call $call_node of $method_name on $class,
     * if PHP sends that call to `__call()` or `__callStatic()` of $class: $class has no such method ($method is null),
     * has it only as a copy for (at)mixin, or has one that is not accessible from $context.
     * Returns null otherwise, or if no plugin knows the method.
     *
     * @param Node $call_node an AST_METHOD_CALL, AST_NULLSAFE_METHOD_CALL or AST_STATIC_CALL
     * @param ?Method $method the method $method_name of $class, or null if it has none
     * @param bool $asked set to true if a plugin was asked (whatever it answered)
     * @internal
     */
    public static function getMagicMethodFromPlugins(
        CodeBase $code_base,
        Context $context,
        Clazz $class,
        Node $call_node,
        string $method_name,
        bool $is_static,
        ?Method $method,
        bool &$asked = false
    ): ?Method {
        $plugin_set = ConfigPluginSet::instance();
        if (!$plugin_set->hasMagicMethodPlugins()) {
            return null;
        }
        $call_kind = $call_node->kind;
        if ($call_kind !== ast\AST_METHOD_CALL && $call_kind !== ast\AST_NULLSAFE_METHOD_CALL && $call_kind !== ast\AST_STATIC_CALL) {
            // (e.g. `new Foo()` with a constructor that is not accessible: PHP does not send construction to __call())
            return null;
        }
        if ($method !== null && !($method->getPhanFlags() & Flags::IS_FROM_MIXIN)) {
            // A real method (or a magic method of the class's own doc comment): PHP calls it if it is accessible here
            if ($method->isPublic() || $method->isAccessibleFromClass($code_base, $context->getClassFQSENOrNull())) {
                return null;
            }
        }
        if (!($is_static ? $class->hasCallStaticMethod($code_base) : $class->hasCallMethod($code_base))) {
            return null;
        }
        $asked = true;
        $class_node = $call_node->children['class'] ?? $call_node->children['expr'] ?? null;
        try {
            if ($is_static && $class_node instanceof Node && $class_node->kind === ast\AST_NAME) {
                if ($context->isInClassScope() && \in_array(\strtolower((string)$class_node->children['name']), ['parent', 'self', 'static'], true)) {
                    // `parent::x()`, `self::x()` and `static::x()` forward the called class (late static binding):
                    // `__callStatic()` (or `__call()`) runs for the class that `static` is here, not for the class of the method
                    $object_type = $context->getClassFQSEN()->asType()->asPHPDocUnionType();
                } else {
                    $object_type = UnionTypeVisitor::unionTypeFromClassNode($code_base, $context, $class_node);
                }
            } else {
                $object_type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $class_node, false);
            }
        } catch (Exception) {
            $object_type = UnionType::empty();
        }
        if (self::hasAlternativeThatIsNotAKnownClass($code_base, $object_type)) {
            // `$x->where()` with `User|object`, `User|mixed`, or an undeclared class: not known for every alternative
            return null;
        }
        return $plugin_set->getMagicMethod($code_base, $context, $class, $object_type, $method_name, $is_static, $method);
    }

    /**
     * Returns true if $type (the object or class of a call or property read) is empty, or has an alternative other than null,
     * `static`/`self`, and a class of the code base (or a class-string or literal string naming one): e.g. `object`, `mixed`, an undeclared class or a template type.
     * @internal
     */
    public static function hasAlternativeThatIsNotAKnownClass(CodeBase $code_base, UnionType $type): bool
    {
        if ($type->isEmpty()) {
            return true;
        }
        foreach ($type->getTypeSet() as $alternative) {
            if ($alternative instanceof NullType || $alternative instanceof StaticOrSelfType) {
                continue;
            }
            if ($alternative instanceof ClassStringType) {
                if (self::hasAlternativeThatIsNotAKnownClass($code_base, $alternative->getClassUnionType())) {
                    return true;
                }
                continue;
            }
            if ($alternative instanceof LiteralStringType) {
                // `$class::where()` where `$class` is one of the class names of a literal array
                try {
                    if ($code_base->hasClassWithFQSEN(FullyQualifiedClassName::fromFullyQualifiedString($alternative->getValue()))) {
                        continue;
                    }
                } catch (Exception) {
                    // Not a class name
                }
                return true;
            }
            if ($alternative instanceof TemplateType || !$alternative->isObjectWithKnownFQSEN() ||
                    !$code_base->hasClassWithFQSEN(FullyQualifiedClassName::fromType($alternative))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if $node is a chain of dereferences (method calls, property and element accesses, instance or static)
     * that PHP short-circuits as a whole because it contains a nullsafe access whose receiver is definitely null,
     * e.g. `$x?->method()` in `$x?->method()->other()` or `$x?->method()::other()` when $x is null: `other()` is never called.
     * (Class constant accesses and `::class` are not part of the chain: `$x?->method()::CONSTANT` throws an Error.)
     *
     * (Only called when the type of $node is definitely null, which is rare)
     *
     * @param Node|string|int|float|null $node the receiver of a dereference
     */
    public function isShortCircuitedNullsafeChain(mixed $node): bool
    {
        while ($node instanceof Node) {
            switch ($node->kind) {
                case ast\AST_NULLSAFE_METHOD_CALL:
                case ast\AST_NULLSAFE_PROP:
                    $expr = $node->children['expr'];
                    if (self::isDefinitelyNull(UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $expr))) {
                        return true;
                    }
                    $node = $expr;
                    break;
                case ast\AST_METHOD_CALL:
                case ast\AST_PROP:
                case ast\AST_DIM:
                    $node = $node->children['expr'];
                    break;
                case ast\AST_STATIC_CALL:
                case ast\AST_STATIC_PROP:
                    $node = $node->children['class'];
                    break;
                // Not part of the chain: invoking the result as a callable (`$x?->method()()`) and `::CONSTANT` throw.
                default:
                    return false;
            }
        }
        return false;
    }

    /**
     * Check if the given AST_PROP/AST_NULLSAFE_PROP node accesses a dynamic
     * property on a plain (unshaped) stdClass receiver.
     *
     * Dynamic property types on plain stdClass are globally accumulated in the
     * CodeBase and unreliable for type checking. This returns true only when
     * every object type in the receiver union is plain stdClass, so that unions
     * like `C|stdClass` or shaped stdClass types still get proper warnings.
     */
    private function isExpressionDynamicPropAccessOnPlainStdClass(Node $prop_node): bool
    {
        $expr_node = $prop_node->children['expr'] ?? null;
        if (!$expr_node instanceof Node) {
            return false;
        }
        try {
            $expr_type = UnionTypeVisitor::unionTypeFromNode(
                $this->code_base,
                $this->context,
                $expr_node
            );
        } catch (\Exception) {
            return false;
        }
        $stdclass_fqsen = FullyQualifiedClassName::getStdClassFQSEN();
        $found_object_type = false;
        foreach ($expr_type->getTypeSet() as $type) {
            if ($type instanceof \Phan\Language\Type\StdClassShapeType) {
                // Shaped stdClass has locally reliable property types
                return false;
            }
            if (!$type->isObject()) {
                // Skip non-object types in the union (e.g. int, string)
                continue;
            }
            if (!$type->isObjectWithKnownFQSEN()) {
                // Generic object type without a known FQSEN is not
                // guaranteed to be plain stdClass
                return false;
            }
            $found_object_type = true;
            try {
                $fqsen = FullyQualifiedClassName::fromType($type);
            } catch (\Exception) {
                return false;
            }
            if ($fqsen !== $stdclass_fqsen) {
                return false;
            }
        }
        return $found_object_type;
    }

    /**
     * Returns only the first method found that could possibly correspond to this callsite.
     *
     * @param Node|string $method_name
     * Either then name of the method or a node that
     * produces the name of the method.
     *
     * @param bool $is_static
     * Set to true if this is a static method call
     *
     * @param bool $is_direct @phan-mandatory-param
     * Set to true if this is directly invoking the method (guaranteed not to be special syntax)
     *
     * @param bool $is_new_expression
     * Set to true if this is (new (expr)())
     *
     * @return Method
     * A method with the given name on the class referenced
     * from the given node
     *
     * @throws NodeException
     * An exception is thrown if we can't understand the node
     *
     * @throws CodeBaseException
     * An exception is thrown if we can't find the given
     * method
     *
     * @throws IssueException
     */
    public function getMethod(
        Node|string $method_name,
        bool $is_static,
        bool $is_direct = false,
        bool $is_new_expression = false
    ): Method {
        return $this->getMethodListInternal(
            $method_name,
            $is_static,
            $is_direct,
            $is_new_expression,
            true
        )[0];
    }

    /**
     * Returns the full list of methods that could possibly correspond to this callsite.
     *
     * @param Node|string $method_name
     * Either then name of the method or a node that
     * produces the name of the method.
     *
     * @param bool $is_static
     * Set to true if this is a static method call
     *
     * @param bool $is_direct @phan-mandatory-param
     * Set to true if this is directly invoking the method (guaranteed not to be special syntax)
     *
     * @param bool $is_new_expression
     * Set to true if this is (new (expr)())
     *
     * @return list<Method>
     * A list of methods with the given name on the classes referenced
     * from the given node
     *
     * @throws NodeException
     * An exception is thrown if we can't understand the node
     *
     * @throws CodeBaseException
     * An exception is thrown if we can't find the given
     * method
     *
     * @throws IssueException
     */
    public function getMethodList(
        Node|string $method_name,
        bool $is_static,
        bool $is_direct = false,
        bool $is_new_expression = false
    ): array {
        return $this->getMethodListInternal(
            $method_name,
            $is_static,
            $is_direct,
            $is_new_expression,
            false
        );
    }

    /**
     * @param Node|string $method_name
     * Either then name of the method or a node that
     * produces the name of the method.
     *
     * @param bool $is_static
     * Set to true if this is a static method call
     *
     * @param bool $is_direct
     * Set to true if this is directly invoking the method (guaranteed not to be special syntax)
     *
     * @param bool $is_new_expression
     * Set to true if this is (new (expr)())
     *
     * @param bool $should_return_first_match
     * Set to true to short circuit and return only the first method found.
     *
     * @return list<Method>
     * A list of methods with the given name on the classes referenced
     * from the given node
     *
     * @throws NodeException
     * An exception is thrown if we can't understand the node
     *
     * @throws CodeBaseException
     * An exception is thrown if we can't find the given
     * method
     *
     * @throws IssueException
     */
    private function getMethodListInternal(
        Node|string $method_name,
        bool $is_static,
        bool $is_direct,
        bool $is_new_expression,
        bool $should_return_first_match,
        bool $use_plugins_for_magic_methods = true
    ): array {

        if ($method_name instanceof Node) {
            $method_name_type = UnionTypeVisitor::unionTypeFromNode(
                $this->code_base,
                $this->context,
                $method_name
            );
            $methods = [];
            foreach ($method_name_type->getTypeSet() as $type) {
                if ($type instanceof LiteralStringType) {
                    $these_methods = [];
                    try {
                        // TODO: Warn about nullable?
                        $these_methods = $this->getMethodListInternal(
                            $type->getValue(),
                            $is_static,
                            $is_direct,
                            $is_new_expression,
                            $should_return_first_match,
                            $use_plugins_for_magic_methods
                        );
                    } catch (Exception $e) {
                        if ($should_return_first_match) {
                            throw $e;
                        }
                        // When returning the full method list, don't let an exception handling
                        // some elements of the list prevent returning the rest. Swallow the
                        // exception.
                    }

                    if ($should_return_first_match) {
                        return $these_methods;
                    } else {
                        $methods = array_merge($methods, $these_methods);
                    }
                }
            }

            if (!$methods) {
                // The method_name turned out to be a variable.
                // There isn't much we can do to figure out what
                // it's referring to.
                throw new NodeException(
                    $method_name,
                    "Unexpected method node"
                );
            } else {
                return $methods;
            }
        }

        // $method_name must be a string at this point

        $node = $this->node;
        if (!($node instanceof Node)) {
            throw new AssertionError('$node must be a node');
        }

        if ($node->kind === ast\AST_STATIC_CALL && ParentPropertyHookCall::isParentHookCall($this->context, $node)) {
            // `parent::$prop::get()` in a property hook does not call a method of a class named by a static property.
            throw new NodeException($node, 'A call of the property hook of the parent class is not a method call');
        }
        $class_node_context = new ContextNode(
            $this->code_base,
            $this->context,
            $node->children['expr']
                ?? $node->children['class']
        );
        try {
            // Fetch the list of valid classes, and warn about any undefined classes.
            // (We have more specific issue types such as PhanNonClassMethodCall below, don't emit PhanTypeExpected*)
            $class_list = $class_node_context->getClassList(
                false,
                $is_static || $is_new_expression ? self::CLASS_LIST_ACCEPT_OBJECT_OR_CLASS_NAME : self::CLASS_LIST_ACCEPT_OBJECT,
                null,
                $is_new_expression  // emit warnings about the class if this is for `new $className`
            );
        } catch (CodeBaseException $exception) {
            $exception_fqsen = $exception->getFQSEN();
            throw new IssueException(
                Issue::fromType(Issue::UndeclaredClassMethod)(
                    $this->context->getFile(),
                    $node->lineno,
                    [$method_name, (string)$exception_fqsen],
                    ($exception_fqsen instanceof FullyQualifiedClassName
                        ? IssueFixSuggester::suggestSimilarClassForMethod($this->code_base, $this->context, $exception_fqsen, $method_name, $is_static)
                        : null)
                )
            );
        }

        // If there were no classes on the left-type, figure
        // out what we were trying to call the method on
        // and send out an error.
        if (\count($class_list) === 0) {
            try {
                $union_type = UnionTypeVisitor::unionTypeFromClassNode(
                    $this->code_base,
                    $this->context,
                    $node->children['expr']
                        ?? $node->children['class']
                );
            } catch (FQSENException $e) {
                throw new IssueException(
                    Issue::fromType($e instanceof EmptyFQSENException ? Issue::EmptyFQSENInClasslike : Issue::InvalidFQSENInClasslike)(
                        $this->context->getFile(),
                        $node->lineno,
                        [$e->getFQSEN()]
                    )
                );
            }

            if (($node->kind === ast\AST_NULLSAFE_METHOD_CALL || $this->isShortCircuitedNullsafeChain($node->children['expr'] ?? $node->children['class'] ?? null))
                && self::isDefinitelyNull($union_type)) {
                // `$x?->method()` short-circuits to null when $x is null, so the method is never called.
                // (e.g. a variable that was only assigned null before the try block of the enclosing catch block)
                // The same goes for the rest of a chain of dereferences such as `$x?->method()->other()` or `$x?->method()::other()`.
                // A possibly undefined variable is still reported: the nullsafe operator checks for null, not for undefined.
                throw new NullsafeShortCircuitException(
                    $node,
                    "Nullsafe call of $method_name on null never calls the method"
                );
            }

            if ($union_type->isDefinitelyUndefined()
                || (!$union_type->isEmpty()
                    && $union_type->isNativeType()
                    // `?object` and `?mixed` may be objects: treat them like `?SomeClass` (and like `object|null` in phpdoc).
                    // The null part is checked by strict_method_checking.
                    && !$union_type->hasTypeMatchingCallback(static function (Type $type): bool {
                        return $type instanceof MixedType || $type instanceof ObjectType;
                    })
                    // reject `$stringVar->method()` but not `$stringVar::method()` and not (`new $stringVar()`
                    && !(($is_static || $is_new_expression) && $union_type->hasNonNullStringType())
                    && !(
                        Config::get_null_casts_as_any_type()
                        && $union_type->hasType(NullType::instance(false))
                ))
            ) {
                throw new IssueException(
                    Issue::fromType(Issue::NonClassMethodCall)(
                        $this->context->getFile(),
                        $node->lineno,
                        [ $method_name, (string)$union_type ]
                    )
                );
            }

            throw new NodeException(
                $node,
                "Can't figure out method call for $method_name"
            );
        }
        $class_without_method = null;
        $methods = [];
        $call_methods = [];
        $last_call_method = null;

        // Hunt to see if any of them have the method we're
        // looking for
        // Whether a plugin gave the method for one of the classes, and whether a plugin was asked for another class but did not know it:
        // then the plugin's method is not used (the method of the other class may accept the call), as for the type of the call.
        $has_magic_method_from_plugin = false;
        $has_unknown_magic_method = false;
        // getMagicMethodFromPlugins() returns null without asking when no plugin has MagicMethodCapability: skip it for every class then.
        $use_plugins_for_magic_methods = $use_plugins_for_magic_methods && ConfigPluginSet::instance()->hasMagicMethodPlugins();
        foreach ($class_list as $class) {
            $asked = false;
            $magic_method = null;
            if ($class->hasMethodWithName($this->code_base, $method_name, $is_direct)) {
                $method = $class->getMethodByName($this->code_base, $method_name);
                // A plugin may know the method that handles the call if PHP sends it to __call() or __callStatic()
                // (for a copy of a method for (at)mixin, or a method that is not accessible here)
                $asked = false;
                $magic_method = $use_plugins_for_magic_methods
                    ? self::getMagicMethodFromPlugins($this->code_base, $this->context, $class, $node, $method_name, $is_static, $method, $asked)
                    : null;
                if ($asked && !$magic_method) {
                    $has_unknown_magic_method = true;
                }
                if ($should_return_first_match && $methods) {
                    // TODO: Could favor the most generic subclass in a union type
                    continue;
                }
                if ($magic_method) {
                    $has_magic_method_from_plugin = true;
                    $methods[] = $magic_method;
                    continue;
                }
                if ($method->hasTemplateType()) {
                    try {
                        $object_union_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $node->children['expr'] ?? $node->children['class']);
                        if ($is_static && isset($node->children['class'])) {
                            // e.g. for `$class::method()` where $class is `class-string<Box<int>>`,
                            // resolve template types (e.g. T) against `Box<int>`, not against the
                            // class-string type itself (not an object with a known FQSEN, so it
                            // contributes nothing to the template parameter map) - this affects the
                            // Method object used for argument validation, separately from the
                            // equivalent expansion in UnionTypeVisitor used for return type inference.
                            $object_union_type = UnionTypeVisitor::expandClassStringTypes($object_union_type);
                        }
                        $method = $method->resolveTemplateType($this->code_base, $object_union_type);
                    } catch (RecursionDepthException) {
                    }
                }
                $methods[] = $method;
            } elseif ($use_plugins_for_magic_methods &&
                ($magic_method = self::getMagicMethodFromPlugins($this->code_base, $this->context, $class, $node, $method_name, $is_static, null, $asked))) {
                $has_magic_method_from_plugin = true;
                if ($should_return_first_match && $methods) {
                    continue;
                }
                $methods[] = $magic_method;
            } elseif (!$is_static && $class->allowsCallingUndeclaredInstanceMethod($this->code_base)) {
                $last_call_method = $class->getCallMethod($this->code_base);
                $call_methods[] = $last_call_method;
            } elseif ($is_static && $class->allowsCallingUndeclaredStaticMethod($this->code_base)) {
                $last_call_method = $class->getCallStaticMethod($this->code_base);
                $call_methods[] = $last_call_method;
            } elseif (!$class_node_context->isInterfaceWithUnknownStaticMembers($class)) {
                $class_without_method = $class->getFQSEN();
            }
            if ($asked && !$magic_method) {
                $has_unknown_magic_method = true;
            }
        }

        if ($has_magic_method_from_plugin && $has_unknown_magic_method) {
            return $this->getMethodListInternal($method_name, $is_static, $is_direct, $is_new_expression, $should_return_first_match, false);
        }

        // I don't understand what the isFakeConstructor clause is for, but I want to preserve the pre-existing
        // behavior when $should_return_first_match is true.
        if ($should_return_first_match && (!$methods || ($is_direct && $methods[0]->isFakeConstructor()))) {
            if ($last_call_method) {
                $methods[] = $last_call_method;
            } else {
                $methods = [];
            }
        } else {
            $methods = array_merge($methods, $call_methods);
        }
        if ($methods) {
            if (
                $class_without_method && Config::get_strict_method_checking() &&
                !$this->isMethodOfVariableKnownToExist($node, $method_name) &&
                !$this->isDefinitelyPossiblyUndeclaredMethod($node, $method_name, $is_direct)
            ) {
                $this->emitIssue(
                    Issue::PossiblyUndeclaredMethod,
                    $node->lineno,
                    $method_name,
                    implode('|', \array_map(static function (Clazz $class): string {
                        return $class->getFQSEN()->__toString();
                    }, $class_list)),
                    $class_without_method
                );
            }
            return $methods;
        }

        // Report the method as undeclared on the first class known to lack it - not on an
        // interface named only by a `class-string<I>`, whose implementing class may declare it.
        $first_class = null;
        foreach ($class_list as $class) {
            if (!$class_node_context->isInterfaceWithUnknownStaticMembers($class)) {
                $first_class = $class;
                break;
            }
        }
        if (!$first_class) {
            throw new NodeException(
                $node,
                "Can't determine if the class implementing the interface declares $method_name"
            );
        }
        if ($this->isMethodOfVariableKnownToExist($node, $method_name)) {
            // `if (method_exists($e, 'getResponse')) { $e->getResponse(); }`:
            // a method of a subclass, or of another version of the class than the one that is analyzed.
            throw new NodeException(
                $node,
                "The method $method_name is not declared, and method_exists() showed that the object has it"
            );
        }

        if (!$is_static && \count($class_list) === 1) {
            // `$this->foo->expects()` for a property declared as Foo that the class assigns `$this->createMock(Foo::class)` (MockObject&Foo)
            $assigned_method = AssignedPropertyIntersectionTypes::findMethod($this->code_base, $this->context, $node, $first_class->getFQSEN(), $method_name);
            if ($assigned_method) {
                return [$assigned_method];
            }
        }

        // `self::m()` in a method with `$this` can call an instance method (or `__call`).
        $kind = $is_static && !$this->context->getScope()->hasVariableWithName('this') ? TraitUsingClasses::STATIC_METHOD : TraitUsingClasses::METHOD;
        if (\count($class_list) === 1 && TraitUsingClasses::everyUsingClassHasMember($this->code_base, $this->context, $first_class, $node->children['expr'] ?? $node->children['class'] ?? null, $kind, $method_name, $members)) {
            throw new TraitHostMemberException($node, "Every class using the trait has the method $method_name", $members);
        }
        if ($is_new_expression && $first_class->isTrait()) {
            // `new static()`/`new self()` in a trait creates the class using the trait, which has a constructor (declared or implicit).
            $class_name_node = $node->children['class'] ?? null;
            if ($class_name_node instanceof Node && $class_name_node->kind === ast\AST_NAME
                && \in_array(\strtolower((string)$class_name_node->children['name']), ['self', 'static'], true)) {
                throw new NodeException($node, "The constructor of the class using the trait is unknown");
            }
        }

        // `$x->m()` for `Foo&Missing`: asClassList() skipped the undeclared class, which may be the one declaring the method.
        $missing_fqsen = $this->getUndeclaredIntersectionPartFQSEN($node->children['expr'] ?? $node->children['class']);
        if ($missing_fqsen) {
            throw new IssueException(
                Issue::fromType(Issue::UndeclaredClassMethod)(
                    $this->context->getFile(),
                    $node->lineno,
                    [$method_name, (string)$missing_fqsen],
                    IssueFixSuggester::suggestSimilarClassForMethod($this->code_base, $this->context, $missing_fqsen, $method_name, $is_static)
                )
            );
        }

        // Figure out an FQSEN for the method we couldn't find
        $method_fqsen = FullyQualifiedMethodName::make(
            $first_class->getFQSEN(),
            $method_name
        );

        if ($is_static) {
            throw new IssueException(
                Issue::fromType(Issue::UndeclaredStaticMethod)(
                    $this->context->getFile(),
                    $node->lineno,
                    [ (string)$method_fqsen ],
                    IssueFixSuggester::suggestSimilarMethod($this->code_base, $this->context, $first_class, $method_name, $is_static)
                )
            );
        }

        throw new IssueException(
            Issue::fromType(Issue::UndeclaredMethod)(
                $this->context->getFile(),
                $node->lineno,
                [ (string)$method_fqsen ],
                IssueFixSuggester::suggestSimilarMethod($this->code_base, $this->context, $first_class, $method_name, $is_static)
            )
        );
    }

    /**
     * @param Node|string|int|float|null $class_node the receiver of a method call
     * @return ?FullyQualifiedClassName the first class of an intersection type of the receiver that is not declared
     */
    private function getUndeclaredIntersectionPartFQSEN(Node|string|int|float|null $class_node): ?FullyQualifiedClassName
    {
        if (!$class_node instanceof Node) {
            return null;
        }
        try {
            $union_type = UnionTypeVisitor::unionTypeFromClassNode($this->code_base, $this->context, $class_node);
        } catch (Exception) {
            return null;
        }
        foreach ($union_type->getTypeSet() as $type) {
            if (!$type instanceof IntersectionType) {
                continue;
            }
            foreach ($type->getTypeParts() as $part) {
                if ($part->isNativeType() || $part->isStaticType() || $part->isSelfType() || $part instanceof TemplateType || !$part->isObjectWithKnownFQSEN()) {
                    continue;
                }
                $fqsen = FullyQualifiedClassName::fromType($part);
                if (!$this->code_base->hasClassWithFQSEN($fqsen)) {
                    return $fqsen;
                }
            }
        }
        return null;
    }

    /**
     * @param Node $node a call of a method
     * @return bool whether the call is on a variable that `method_exists($variable, 'name')` showed to have the method, in this context
     */
    private function isMethodOfVariableKnownToExist(Node $node, string $method_name): bool
    {
        return self::isMethodOfReceiverKnownToExist($this->code_base, $this->context, $node->children['expr'] ?? $node->children['class'] ?? null, $method_name);
    }

    /**
     * @param Node|string|int|float|null $receiver_node the object or class of a call of a method (or of an array callable `[$this, 'name']`)
     * @return bool whether `method_exists()` (or `is_callable([$obj, 'name'])`) showed the object or class to have the method, in this context
     * @internal
     */
    public static function isMethodOfReceiverKnownToExist(CodeBase $code_base, Context $context, Node|float|int|string|null $receiver_node, string $method_name): bool
    {
        $receiver = self::receiverOfMethodExists($code_base, $context, $receiver_node);
        if ($receiver === null) {
            return false;
        }
        if ($context->isVariableMethodKnownToExist($receiver, $method_name)) {
            return true;
        }
        if ($receiver === 'this' || $receiver === '::static') {
            // The class of the object has the methods of the class that it is called in:
            // `method_exists(self::class, 'boot')` is also about `static::boot()` and `$this->boot()`.
            // (And not the other way around: `self::boot()` is not a method of a subclass)
            foreach (['this', '::static', '::self'] as $other_receiver) {
                if ($other_receiver !== $receiver && $context->isVariableMethodKnownToExist($other_receiver, $method_name)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param Node|string|int|float|null $node the object or class of `method_exists()`, or of a call of a method
     * @return ?string what Context::withVariableMethodKnownToExist() records methods for:
     * the name of a variable (`$e`, `$this`), `this->name` for a property of `$this`,
     * and `::self`, `::static` or `::` and the name of the class for `self::class`, `static::class` and `Foo::class`.
     * @internal
     */
    public static function receiverOfMethodExists(CodeBase $code_base, Context $context, Node|float|int|string|null $node): ?string
    {
        if (!($node instanceof Node)) {
            return null;
        }
        switch ($node->kind) {
            case ast\AST_VAR:
                $name = $node->children['name'];
                return \is_string($name) ? $name : null;
            case ast\AST_PROP:
                $expr = $node->children['expr'];
                $name = $node->children['prop'];
                if ($expr instanceof Node && $expr->kind === ast\AST_VAR && $expr->children['name'] === 'this' && \is_string($name)) {
                    return 'this->' . $name;
                }
                return null;
            case ast\AST_CLASS_NAME:
                // `self::class`
                return self::receiverOfMethodExists($code_base, $context, $node->children['class']);
            case ast\AST_NAME:
                $name = \strtolower((string)$node->children['name']);
                if ($name === 'self' || $name === 'static') {
                    return '::' . $name;
                }
                if ($name === 'parent') {
                    return null;
                }
                try {
                    foreach (UnionTypeVisitor::unionTypeFromClassNode($code_base, $context, $node)->asClassFQSENList($context) as $class_fqsen) {
                        return '::' . \strtolower($class_fqsen->__toString());
                    }
                } catch (Exception) {
                }
                return null;
        }
        return null;
    }

    /**
     * @throws IssueException
     */
    private function isDefinitelyPossiblyUndeclaredMethod(Node $node, string $method_name, bool $is_direct): bool
    {
        try {
            $union_type = UnionTypeVisitor::unionTypeFromClassNode(
                $this->code_base,
                $this->context,
                $node->children['expr']
                    ?? $node->children['class']
            );
        } catch (FQSENException $e) {
            throw new IssueException(
                Issue::fromType($e instanceof EmptyFQSENException ? Issue::EmptyFQSENInClasslike : Issue::InvalidFQSENInClasslike)(
                    $this->context->getFile(),
                    $node->lineno,
                    [$e->getFQSEN()]
                )
            );
        }
        // Typically, this should only return false for intersection types that include a mix of types that have and don't have the method.
        foreach ($union_type->getTypeSet() as $type) {
            if ($type instanceof ClassStringType) {
                // `class-string<Foo>` isn't itself an object with a known FQSEN, but getClassList()
                // resolves it to Foo for static calls, so check the class it represents here too -
                // otherwise a union such as `A|class-string<B>` would silently suppress this
                // warning when only A declares the method.
                $class_union_type = $type->getClassUnionTypeResolvingBounds();
                if ($class_union_type->isEmpty()) {
                    continue;
                }
                // The represented type may itself be a union (`class-string<A|B>`), in which case
                // the string could name either at runtime, so *every* alternative must declare the
                // method. An individual alternative may in turn be an intersection (e.g.
                // `@template T of I&J`), where the runtime class implements all constituents, so
                // there *any* constituent supplying the method is enough - matching the
                // non-class-string handling below. asClassList() flattens an intersection into its
                // parts, the same way member lookup resolves it.
                foreach ($class_union_type->getTypeSet() as $represented_type) {
                    $alternative_has_method = false;
                    foreach ($represented_type->asPHPDocUnionType()->asClassList($this->code_base, $this->context) as $class) {
                        if ($class->hasMethodWithName($this->code_base, $method_name, $is_direct)) {
                            $alternative_has_method = true;
                            break;
                        }
                    }
                    if (!$alternative_has_method) {
                        return false;
                    }
                }
                continue;
            }
            if (!$type->hasObjectWithKnownFQSEN()) {
                continue;
            }
            foreach ($type->asPHPDocUnionType()->asClassList($this->code_base, $this->context) as $class) {
                if ($class->hasMethodWithName($this->code_base, $method_name, $is_direct)) {
                    continue 2;
                }
            }
            // Part of the union type includes a type or intersection type that does not have that method.
            return false;
        }
        return true;
    }

    /**
     * Yields a list of FunctionInterface objects for the 'expr' of an AST_CALL.
     * @param ?\Closure():bool $is_guarded_by_function_exists called if the function is undeclared, and marks the name node if it returns true
     * @return iterable<mixed, FunctionInterface>
     */
    public function getFunctionFromNode(bool $return_placeholder_for_undefined = false, bool $report_undeclared_function = true, ?\Closure $is_guarded_by_function_exists = null): iterable
    {
        if (self::$is_inferring_type_before_analysis) {
            $report_undeclared_function = false;
        }
        $this->report_undeclared_function = $report_undeclared_function;
        $this->is_guarded_by_function_exists = $is_guarded_by_function_exists;
        $expression = $this->node;
        if (!($expression instanceof Node)) {
            if (!\is_string($expression)) {
                Issue::maybeEmit(
                    $this->code_base,
                    $this->context,
                    Issue::TypeInvalidCallable,
                    $this->context->getLineNumberStart(),
                    (string)$expression
                );
            }
            // TODO: this might need to account for 'myFunction'()
            return [];
        }
        if ($expression->kind === ast\AST_NAME) {
            $name = $expression->children['name'];
            try {
                if (!\is_string($name)) {
                    // Impossible?
                    Issue::maybeEmit(
                        $this->code_base,
                        $this->context,
                        Issue::TypeInvalidCallable,
                        $this->context->getLineNumberStart(),
                        '(unexpectedly unknown name)'
                    );
                    return [];
                }
                return [
                    $this->getFunction($name, false, $return_placeholder_for_undefined),
                ];
            } catch (IssueException $exception) {
                if ((!$report_undeclared_function || isset($expression->is_guarded_by_function_exists)) && $exception->getIssueInstance()->getIssue()->getType() === Issue::UndeclaredFunction) {
                    return [];
                }
                Issue::maybeEmitInstance(
                    $this->code_base,
                    $this->context,
                    $exception->getIssueInstance()
                );
            } catch (FQSENException $exception) {
                Issue::maybeEmit(
                    $this->code_base,
                    $this->context,
                    $exception instanceof EmptyFQSENException ? Issue::EmptyFQSENInCallable : Issue::InvalidFQSENInCallable,
                    $expression->lineno,
                    $exception->getFQSEN()
                );
            }
            return [];
        }
        // The least common case: A dynamic function call such as $x(), (self::$x)(), etc.
        return UnionTypeVisitor::getFunctionLikesFromCallableNode($this->code_base, $this->context, $this->node, true);
    }

    /**
     * @throws IssueException for PhanUndeclaredFunction to be caught and reported by the caller
     */
    private function returnStubOrThrowUndeclaredFunctionIssueException(
        FullyQualifiedFunctionName $function_fqsen,
        bool $suggest_in_global_namespace,
        ?FullyQualifiedFunctionName $namespaced_function_fqsen = null,
        bool $return_placeholder_for_undefined = false
    ): Func {
        $is_guarded_by_function_exists = $this->is_guarded_by_function_exists;
        if ($is_guarded_by_function_exists) {
            // Only computed for an undeclared function. The mark is also read by the visitors that resolve this call later.
            $this->is_guarded_by_function_exists = null;
            if ($is_guarded_by_function_exists()) {
                // @phan-suppress-next-line PhanUndeclaredProperty, PhanPossiblyUndeclaredProperty read below and by getFunctionFromNode()
                $this->node->is_guarded_by_function_exists = true;
            }
        }
        if ($return_placeholder_for_undefined) {
            $functions = $this->code_base->getPlaceholdersForUndeclaredFunction($function_fqsen);
            // A function of the signature map that is not available is reported too (this is reached when ignore_undeclared_functions_with_known_signatures is false),
            // except exit()/die(): they are AST_CALL nodes in AST version 120, but only functions in PHP 8.4+.
            // Not reported: a call guarded by function_exists() (see PostOrderAnalysisVisitor::isCallGuardedByFunctionExists())
            // @phan-suppress-next-line PhanUndeclaredProperty, PhanPossiblyUndeclaredProperty set by PostOrderAnalysisVisitor::visitCall()
            if ((!$functions || !\in_array(\strtolower($function_fqsen->getNamespacedName()), ['exit', 'die'], true)) && $this->report_undeclared_function && !isset($this->node->is_guarded_by_function_exists)) {
                Issue::maybeEmitWithParameters(
                    $this->code_base,
                    $this->context,
                    Issue::UndeclaredFunction,
                    $this->node->lineno ?? $this->context->getLineNumberStart(),
                    [ "$function_fqsen()" ],
                    IssueFixSuggester::suggestSimilarGlobalFunction($this->code_base, $this->context, $namespaced_function_fqsen ?? $function_fqsen, $suggest_in_global_namespace)
                );
            }
            if ($functions) {
                return $functions[0];
            }
        }
        throw new IssueException(
            Issue::fromType(Issue::UndeclaredFunction)(
                $this->context->getFile(),
                $this->node->lineno ?? $this->context->getLineNumberStart(),
                [ "$function_fqsen()" ],
                IssueFixSuggester::suggestSimilarGlobalFunction($this->code_base, $this->context, $namespaced_function_fqsen ?? $function_fqsen, $suggest_in_global_namespace)
            )
        );
    }

    /**
     * @param string $function_name
     * The name of the function we'd like to look up
     *
     * @param bool $is_function_declaration
     * This must be set to true if we're getting a function
     * that is being declared and false if we're getting a
     * function being called.
     *
     * @param bool $return_placeholder_for_undefined
     * When this is true, Phan will create a placeholder
     * for undefined functions so that argument counts and
     * types can be checked.
     *
     * @return FunctionInterface
     * A method with the given name in the given context
     *
     * @throws IssueException
     * An exception is thrown if we can't find the given
     * function
     *
     * @throws FQSENException
     * An exception is thrown if the FQSEN being requested
     * was determined but was invalid/empty
     */
    public function getFunction(
        string $function_name,
        bool $is_function_declaration = false,
        bool $return_placeholder_for_undefined = false
    ): FunctionInterface {

        $node = $this->node;
        if (!($node instanceof Node)) {
            throw new AssertionError('$this->node must be a node');
        }
        $code_base = $this->code_base;
        $context = $this->context;
        $namespace = $context->getNamespace();
        $flags = $node->flags;
        // TODO: support namespace aliases for functions
        if ($is_function_declaration) {
            $function_fqsen = FullyQualifiedFunctionName::make($namespace, $function_name);
            if ($code_base->hasFunctionWithFQSEN($function_fqsen)) {
                return $code_base->getFunctionByFQSEN($function_fqsen);
            }
        } elseif (($flags & ast\flags\NAME_RELATIVE) !== 0) {
            // For relative functions (e.g. namespace\foo())
            $function_fqsen = FullyQualifiedFunctionName::make($namespace, $function_name);
            if (!$code_base->hasFunctionWithFQSEN($function_fqsen)) {
                return $this->returnStubOrThrowUndeclaredFunctionIssueException($function_fqsen, false, null, $return_placeholder_for_undefined);
            }
            return $code_base->getFunctionByFQSEN($function_fqsen);
        } else {
            if (($flags & ast\flags\NAME_NOT_FQ) !== 0) {
                if ($context->hasNamespaceMapFor(\ast\flags\USE_FUNCTION, $function_name)) {
                    // If we already have `use function function_name;`
                    $function_fqsen = $context->getNamespaceMapFor(\ast\flags\USE_FUNCTION, $function_name);
                    if (!($function_fqsen instanceof FullyQualifiedFunctionName)) {
                        throw new AssertionError("Expected to fetch a fully qualified function name for this namespace use");
                    }

                    // Make sure the method we're calling actually exists
                    if (!$code_base->hasFunctionWithFQSEN($function_fqsen)) {
                        // The FQSEN from 'use MyNS\function_name;' was the only possible fqsen for that function.
                        return $this->returnStubOrThrowUndeclaredFunctionIssueException($function_fqsen, false, null, $return_placeholder_for_undefined);
                    }

                    return $code_base->getFunctionByFQSEN($function_fqsen);
                }
                // For relative and non-fully qualified functions (e.g. namespace\foo(), foo())
                $function_fqsen = FullyQualifiedFunctionName::make($namespace, $function_name);

                if ($code_base->hasFunctionWithFQSEN($function_fqsen)) {
                    return $code_base->getFunctionByFQSEN($function_fqsen);
                }
                if ($namespace === '' || str_contains($function_name, '\\')) {
                    return $this->returnStubOrThrowUndeclaredFunctionIssueException($function_fqsen, false, null, $return_placeholder_for_undefined);
                }
                // If it doesn't exist in the local namespace, try it
                // in the global namespace
            }
            $function_fqsen =
                FullyQualifiedFunctionName::make(
                    '',
                    $function_name
                );
        }

        // Make sure the method we're calling actually exists
        if (!$code_base->hasFunctionWithFQSEN($function_fqsen)) {
            $not_fully_qualified = (bool)($flags & ast\flags\NAME_NOT_FQ);
            return $this->returnStubOrThrowUndeclaredFunctionIssueException(
                $function_fqsen,
                $not_fully_qualified,
                $not_fully_qualified ? FullyQualifiedFunctionName::make($namespace, $function_name) : $function_fqsen,
                $return_placeholder_for_undefined
            );
        }

        return $code_base->getFunctionByFQSEN($function_fqsen);
    }

    /**
     * @return Variable
     * A variable in scope.
     *
     * @throws NodeException
     * An exception is thrown if we can't understand the node
     *
     * @throws IssueException
     * An IssueException is thrown if the variable doesn't
     * exist
     */
    public function getVariable(): Variable
    {
        $node = $this->node;
        if (!($node instanceof Node)) {
            throw new AssertionError('$this->node must be a node');
        }

        // Get the name of the variable
        $variable_name = $this->getVariableName();

        if ($variable_name === '') {
            throw new NodeException(
                $node,
                "Variable name not found"
            );
        }

        // Check to see if the variable exists in this scope
        if (!$this->context->getScope()->hasVariableWithName($variable_name)) {
            if (Variable::isHardcodedVariableInScopeWithName($variable_name, $this->context->isInGlobalScope())) {
                // We return a clone of the global or superglobal variable
                // that can't be used to influence the type of that superglobal in other files.
                return new Variable(
                    $this->context,
                    $variable_name,
                    // @phan-suppress-next-line PhanTypeMismatchArgumentNullable
                    Variable::getUnionTypeOfHardcodedGlobalVariableWithName($variable_name),
                    0
                );
            }
            $unknown_variables_type = $this->context->getTypeOfPossiblyUnknownVariable($variable_name);
            if ($unknown_variables_type) {
                // e.g. extract($array) with keys Phan doesn't know may have defined this variable.
                return new Variable($this->context, $variable_name, $unknown_variables_type->withIsPossiblyUndefined(false), 0);
            }

            throw new IssueException(
                Issue::fromType(Variable::chooseIssueForUndeclaredVariable($this->context, $variable_name))(
                    $this->context->getFile(),
                    $node->lineno,
                    [ $variable_name ],
                    IssueFixSuggester::suggestVariableTypoFix($this->code_base, $this->context, $variable_name)
                )
            );
        }

        return $this->context->getScope()->getVariableByName(
            $variable_name
        );
    }

    /**
     * @return Variable
     * A variable in scope
     *
     * @throws NodeException
     * An exception is thrown if we can't understand the node
     *
     * @throws IssueException
     * An IssueException is thrown if the variable doesn't
     * exist
     */
    public function getVariableStrict(): Variable
    {
        $node = $this->node;
        if (!($node instanceof Node)) {
            throw new AssertionError('$this->node must be a node');
        }

        if ($node->kind === ast\AST_VAR) {
            $variable_name = $node->children['name'];

            if (!is_string($variable_name)) {
                throw new NodeException(
                    $node,
                    "Variable name not found"
                );
            }

            // Check to see if the variable exists in this scope
            $scope = $this->context->getScope();
            if (!$scope->hasVariableWithName($variable_name)) {
                if (Variable::isHardcodedVariableInScopeWithName($variable_name, $this->context->isInGlobalScope())) {
                    // We return a clone of the global or superglobal variable
                    // that can't be used to influence the type of that superglobal in other files.
                    return new Variable(
                        $this->context,
                        $variable_name,
                        // @phan-suppress-next-line PhanTypeMismatchArgumentNullable
                        Variable::getUnionTypeOfHardcodedGlobalVariableWithName($variable_name),
                        0
                    );
                }
                $unknown_variables_type = $this->context->getTypeOfPossiblyUnknownVariable($variable_name);
                if ($unknown_variables_type) {
                    // e.g. extract($array) with keys Phan doesn't know may have defined this variable.
                    return new Variable($this->context, $variable_name, $unknown_variables_type->withIsPossiblyUndefined(false), 0);
                }

                throw new IssueException(
                    Issue::fromType(Variable::chooseIssueForUndeclaredVariable($this->context, $variable_name))(
                        $this->context->getFile(),
                        $node->lineno,
                        [ $variable_name ],
                        IssueFixSuggester::suggestVariableTypoFix($this->code_base, $this->context, $variable_name)
                    )
                );
            }

            return $scope->getVariableByName(
                $variable_name
            );
        }
        throw new NodeException($node, 'Not a variable node');
    }

    /**
     * @return Variable
     * A variable in scope or a new variable
     *
     * @throws NodeException
     * An exception is thrown if we can't understand the node
     *
     * @unused
     * @suppress PhanUnreferencedPublicMethod
     * @see self::getOrCreateVariableForReferenceParameter() - That is probably what you want instead.
     */
    public function getOrCreateVariable(): Variable
    {
        try {
            return $this->getVariable();
        } catch (IssueException) {
            // Swallow it
        }

        $node = $this->node;
        if (!($node instanceof Node)) {
            throw new AssertionError('$this->node must be a node');
        }

        // Create a new variable
        $variable = Variable::fromNodeInContext(
            $node,
            $this->context,
            $this->code_base,
            false
        );

        $this->context->addScopeVariable($variable);

        return $variable;
    }

    /**
     * @param Parameter $parameter the parameter types inferred from combination of real and union type
     *
     * @param ?Parameter $real_parameter the real parameter type from the type signature
     *
     * @return Variable
     * A variable in scope for the argument to that reference parameter, or a new variable
     *
     * @throws NodeException
     * An exception is thrown if we can't understand the node
     */
    public function getOrCreateVariableForReferenceParameter(Parameter $parameter, ?Parameter $real_parameter): Variable
    {
        // Return the original variable if it existed
        try {
            $variable = $this->getVariable();
            $union_type = $variable->getUnionType();
            if ($union_type->isPossiblyUndefined()) {
                $variable->setUnionType($union_type->convertUndefinedToNullable());
            }
            return $variable;
        } catch (IssueException) {
            // Swallow exceptions fetching the variable
        }
        // Create a new variable, and set its union type to null if that wouldn't create false positives.

        $node = $this->node;
        if (!($node instanceof Node)) {
            throw new AssertionError('$this->node must be a node');
        }

        // Create a new variable
        $variable = Variable::fromNodeInContext(
            $node,
            $this->context,
            $this->code_base,
            false
        );
        if ($parameter->getReferenceType() === Parameter::REFERENCE_READ_WRITE ||
            ($real_parameter && !$real_parameter->getNonVariadicUnionType()->containsNullableOrIsEmpty())) {
            static $null_type = null;
            if ($null_type === null) {
                $null_type = NullType::instance(false)->asPHPDocUnionType();
            }
            // If this is a variable that is both read and written,
            // then set the previously undefined variable type to null instead so we can type check it
            // (e.g. arguments to array_shift())
            //
            // Also, if this has a real type signature that would make PHP throw a TypeError when passed null, then set this to null so the type checker will emit a warning (#1344)
            //
            // (TODO: read/writeable is currently only possible to annotate for internal functions in FunctionSignatureMap.php),

            // TODO: How should this handle variadic references?
            $variable->setUnionType($null_type);
        }

        $this->context->addScopeVariable($variable);

        return $variable;
    }

    /**
     * Returns only the first property found that could possibly correspond to this callsite.
     *
     * @param bool $is_static
     * True if we're looking for a static property,
     * false if we're looking for an instance property.
     *
     * @return Property
     *
     * @throws NodeException
     * An exception is thrown if we can't understand the node
     *
     * @throws IssueException
     * An exception is thrown if we can't find the given
     * class or if we don't have access to the property (its
     * private or protected)
     * or if the property is static and missing.
     *
     * @throws UnanalyzableException
     * An exception is thrown if we hit a construct in which
     * we can't determine if the property exists or not
     */
    public function getProperty(
        bool $is_static,
        bool $is_known_assignment = false
    ): Property {
        return $this->getPropertyListInternal($is_static, $is_known_assignment, true)[0];
    }

    /**
     * Returns the full list of properties that could possibly correspond to this callsite.
     *
     * @param bool $is_static
     * True if we're looking for a static property,
     * false if we're looking for an instance property.
     *
     * @return list<Property>
     * A list of properties with the given name on the classes referenced
     * from the given node.
     *
     * @throws NodeException
     * An exception is thrown if we can't understand the node
     *
     * @throws IssueException
     * An exception is thrown if we can't find the given
     * class or if we don't have access to the property (its
     * private or protected)
     * or if the property is static and missing.
     *
     * @throws UnanalyzableException
     * An exception is thrown if we hit a construct in which
     * we can't determine if the property exists or not
     */
    public function getPropertyList(
        bool $is_static,
        bool $is_known_assignment = false
    ): array {
        return $this->getPropertyListInternal($is_static, $is_known_assignment, false);
    }

    /**
     * For `$this->prop` where `$this` has been narrowed to several classes (e.g. by `assert($this instanceof Base)`):
     * if the class or trait in scope declares a private instance property `prop`, PHP accesses that property,
     * whatever other classes of `$this` have a property of that name. Returns the class in scope then, and null otherwise.
     * Only called when `$this` has more than one class.
     *
     * @param Node|string|int|float|null $expr_node
     * @return ?list<Clazz>
     */
    public static function classListForPrivatePropertyOfClassInScope(CodeBase $code_base, Context $context, Node|float|int|null|string $expr_node, string $property_name): ?array
    {
        if (!$expr_node instanceof Node || $expr_node->kind !== ast\AST_VAR || $expr_node->children['name'] !== 'this' || !$context->isInClassScope()) {
            return null;
        }
        $class_fqsen = $context->getClassFQSEN();
        if (!$code_base->hasClassWithFQSEN($class_fqsen)) {
            return null;
        }
        $class = $code_base->getClassByFQSEN($class_fqsen);
        if (!$class->hasPropertyWithName($code_base, $property_name)) {
            return null;
        }
        $property = $class->getPropertyByName($code_base, $property_name);
        return $property->isPrivate() && !$property->isStatic() && $property->getDefiningFQSEN()->getFullyQualifiedClassName() === $class_fqsen ? [$class] : null;
    }

    /**
     * @param bool $is_static
     * True if we're looking for a static property,
     * false if we're looking for an instance property.
     *
     * @param bool $should_return_first_match
     * Set to true to short circuit and return only the first method found.
     *
     * @return list<Property>
     * A list of properties with the given name on the classes referenced
     * from the given node.
     *
     * @throws NodeException
     * An exception is thrown if we can't understand the node
     *
     * @throws IssueException
     * An exception is thrown if we can't find the given
     * class or if we don't have access to the property (its
     * private or protected)
     * or if the property is static and missing.
     *
     * @throws UnanalyzableException
     * An exception is thrown if we hit a construct in which
     * we can't determine if the property exists or not
     */
    private function getPropertyListInternal(
        bool $is_static,
        bool $is_known_assignment,
        bool $should_return_first_match
    ): array {
        $node = $this->node;

        if (!($node instanceof Node)) {
            throw new AssertionError('$this->node must be a node');
        }

        $property_name = $node->children['prop'];

        // Give up for things like C::$prop_name
        if (!\is_string($property_name)) {
            if ($property_name instanceof Node) {
                $property_name = UnionTypeVisitor::anyStringLiteralForNode($this->code_base, $this->context, $property_name);
            } else {
                $property_name = (string)$property_name;
            }
            if (!\is_string($property_name)) {
                $this->throwExceptionForInvalidPropertyName($node, $is_static);
            }
        }

        $class_fqsen = null;

        $class_node_context = new ContextNode(
            $this->code_base,
            $this->context,
            $node->children['expr'] ??
                $node->children['class']
        );
        $receiver_node = $node->children['expr'] ?? $node->children['class'];
        if (($node->kind === ast\AST_NULLSAFE_PROP || $this->isShortCircuitedNullsafeChain($receiver_node))
            && self::isDefinitelyNull(UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $receiver_node))) {
            // `$x?->prop` short-circuits to null when $x is null, so the property is never accessed.
            // The same goes for the rest of a chain of dereferences such as `$x?->method()->prop` or `$x?->method()::$prop`.
            // A possibly undefined variable is still reported: the nullsafe operator checks for null, not for undefined.
            throw new NullsafeShortCircuitException(
                $node,
                "Nullsafe access of $property_name on null never accesses the property"
            );
        }
        try {
            $expected_type_categories = $is_static ? self::CLASS_LIST_ACCEPT_OBJECT_OR_CLASS_NAME : self::CLASS_LIST_ACCEPT_OBJECT;
            $expected_issue = $is_static ? Issue::TypeExpectedObjectStaticPropAccess : Issue::TypeExpectedObjectPropAccess;
            $class_list = $class_node_context->getClassList(false, $expected_type_categories, $expected_issue);
        } catch (CodeBaseException $exception) {
            $exception_fqsen = $exception->getFQSEN();
            if ($exception_fqsen instanceof FullyQualifiedClassName) {
                throw new IssueException(
                    Issue::fromType($is_static ? Issue::UndeclaredClassStaticProperty : Issue::UndeclaredClassProperty)(
                        $this->context->getFile(),
                        $node->lineno,
                        [ $property_name, $exception_fqsen ],
                        IssueFixSuggester::suggestSimilarClassForGenericFQSEN($this->code_base, $this->context, $exception_fqsen)
                    )
                );
            }
            // TODO: Is this ever used? The undeclared property issues should instead be caused by the hasPropertyWithFQSEN checks below.
            if ($is_static) {
                throw new IssueException(
                    Issue::fromType(Issue::UndeclaredStaticProperty)(
                        $this->context->getFile(),
                        $node->lineno,
                        [ $property_name, (string)$exception->getFQSEN() ]
                    )
                );
            } else {
                throw new IssueException(
                    Issue::fromType(Issue::UndeclaredProperty)(
                        $this->context->getFile(),
                        $node->lineno,
                        [ "{$exception->getFQSEN()}->$property_name" ]
                    )
                );
            }
        }

        $class_without_property = null;
        $property = null;
        $properties = [];
        $expr_node = $node->children['expr'] ?? $node->children['class'] ?? null;
        $expr_union_type = null;
        if ($expr_node instanceof Node) {
            $expr_union_type = UnionTypeVisitor::unionTypeFromNode(
                $this->code_base,
                $this->context,
                $expr_node
            );
        }
        $expr_is_this = !$is_static && $expr_node instanceof Node && $expr_node->kind === ast\AST_VAR && (($expr_node->children['name'] ?? null) === 'this');
        $expr_has_static_type = $expr_union_type ? $expr_union_type->hasStaticType() : false;
        if ($expr_is_this && \count($class_list) > 1) {
            $class_list = self::classListForPrivatePropertyOfClassInScope($this->code_base, $this->context, $expr_node, $property_name) ?? $class_list;
        }
        foreach ($class_list as $class) {
            $class_fqsen = $class->getFQSEN();

            // Keep hunting if this class doesn't have the given
            // property
            if (!$class->hasPropertyWithName(
                $this->code_base,
                $property_name
            )) {
                // (if fetching an instance property)
                // If there's a getter on properties then all
                // bets are off. However, @phan-forbid-undeclared-magic-properties
                // will make this method analyze the code as if all properties were declared or had @property annotations.
                if (
                    !$is_static && $class->hasGetMethod($this->code_base) &&
                    !$class->getForbidUndeclaredMagicProperties($this->code_base) &&
                    $should_return_first_match
                ) {
                    // Regarding the `$should_return_first_match` clause: when returning the full property list,
                    // don't let an exception handling some elements of the list prevent returning the rest.
                    // Swallow the exception.
                    throw new UnanalyzableMagicPropertyException(
                        $node,
                        $class,
                        $property_name,
                        "Can't determine if property {$property_name} exists in class {$class->getFQSEN()} with __get defined"
                    );
                }

                if (!($class->isInterface() && $expr_is_this && $expr_has_static_type)
                    && !$class_node_context->isInterfaceWithUnknownStaticMembers($class)) {
                    $class_without_property = $class;
                }
                continue;
            }
            if ($properties && $should_return_first_match) {
                continue;
            }

            try {
                $property = $class->getPropertyByNameInContext(
                    $this->code_base,
                    $property_name,
                    $this->context,
                    $is_static,
                    $node,
                    $is_known_assignment
                );
            } catch (Exception $e) {
                if ($should_return_first_match) {
                    throw $e;
                } else {
                    // When returning the full property list, don't let an exception handling
                    // some elements of the list prevent returning the rest. Swallow the
                    // exception.
                    continue;
                }
            }

            $properties[] = $property;

            if ($property->isDeprecated()) {
                $this->emitIssue(
                    Issue::DeprecatedProperty,
                    $node->lineno,
                    $property->getRepresentationForIssue(),
                    $property->getFileRef()->getFile(),
                    $property->getFileRef()->getLineNumberStart(),
                    $property->getDeprecationReason()
                );
            }

            if ($property->isNSInternal($this->code_base)
                && !$property->isNSInternalAccessFromContext(
                    $this->code_base,
                    $this->context
                )
            ) {
                // Name the property that is (at)internal (e.g. of the parent class or the trait), not the inherited copy.
                // (If only the class that it is accessed through is (at)internal, name the property of that class.)
                $defining_class_fqsen = $property->isNSInternalMember()
                    ? $property->getRealDefiningFQSEN()->getFullyQualifiedClassName()
                    : $property->getClassFQSEN();
                $this->emitIssue(
                    Issue::AccessPropertyInternal,
                    $node->lineno,
                    $defining_class_fqsen . ($property->isStatic() ? '::$' : '->') . $property->getName(),
                    $defining_class_fqsen->getNamespace() ?: '\\',
                    $property->getFileRef()->getFile(),
                    $property->getFileRef()->getLineNumberStart(),
                    $this->context->getNamespace() ?: '\\'
                );
            }
        }
        if (!$is_static && Config::get_strict_object_checking() &&
                !($node->flags & PhanAnnotationAdder::FLAG_IGNORE_UNDEF) &&
                $node->kind !== ast\AST_NULLSAFE_PROP) {
            self::checkPossiblyUndeclaredInstanceProperty($this->code_base, $this->context, $node, $property_name);
        }
        if ($properties) {
            if ($class_without_property instanceof Clazz && Config::get_strict_object_checking() &&
                    !($node->flags & PhanAnnotationAdder::FLAG_IGNORE_UNDEF) &&
                    $node->kind !== ast\AST_NULLSAFE_PROP) {
                $union_type_for_issue = $expr_union_type;
                if ($union_type_for_issue === null) {
                    $expr_or_class = $node->children['expr'] ?? $node->children['class'];
                    if ($expr_or_class instanceof Node) {
                        $union_type_for_issue = UnionTypeVisitor::unionTypeFromNode(
                            $this->code_base,
                            $this->context,
                            $expr_or_class
                        );
                    } else {
                        $union_type_for_issue = UnionType::empty();
                    }
                }
                if (!($class_without_property->isInterface() && $expr_is_this && $expr_has_static_type)) {
                    $this->emitIssue(
                        Issue::PossiblyUndeclaredPropertyOfClass,
                        $node->lineno,
                        $property_name,
                        $union_type_for_issue,
                        $class_without_property->getFQSEN()
                    );
                }
            }
            return $properties;
        }

        // Since we didn't find the property on any of the
        // possible classes, check for classes with dynamic
        // properties
        if (!$is_static) {
            foreach ($class_list as $class) {
                if (Config::getValue('allow_missing_properties')
                    || $class->hasDynamicProperties($this->code_base)
                ) {
                    $properties[] = $class->getPropertyByNameInContext(
                        $this->code_base,
                        $property_name,
                        $this->context,
                        $is_static,
                        $node,
                        $is_known_assignment
                    );
                    if ($should_return_first_match) {
                        break;
                    }
                }
            }
            if ($properties) {
                return $properties;
            }
        } else {
            // Report the static property as undeclared on the last class known to lack it - not
            // on an interface named only by a `class-string<I>`, whose implementing class may
            // declare it. If there is no such class, whether the property exists is unknown.
            $class_fqsen = null;
            foreach ($class_list as $candidate_class) {
                if (!$class_node_context->isInterfaceWithUnknownStaticMembers($candidate_class)) {
                    $class = $candidate_class;
                    $class_fqsen = $candidate_class->getFQSEN();
                }
            }
        }

        // If the class isn't found, we'll get the message elsewhere
        if ($class_fqsen) {
            $suggestion = null;
            if (isset($class)) {
                $suggestion = IssueFixSuggester::suggestSimilarProperty($this->code_base, $this->context, $class, $property_name, $is_static);
            }

            $kind = $is_static ? TraitUsingClasses::STATIC_PROPERTY : ($is_known_assignment ? TraitUsingClasses::PROPERTY_WRITE : TraitUsingClasses::PROPERTY);
            if (isset($class) && \count($class_list) === 1 && TraitUsingClasses::everyUsingClassHasMember($this->code_base, $this->context, $class, $expr_node, $kind, $property_name, $members)) {
                // Not a plain NodeException: getOrCreateProperty() still creates its placeholder for this one.
                throw new TraitHostMemberException($node, "Every class using the trait has the property $property_name", $members);
            }
            if (!($node->flags & PhanAnnotationAdder::FLAG_IGNORE_UNDEF_IN_ISSET_EMPTY)) {
                if ($is_static) {
                    throw new IssueException(
                        Issue::fromType(Issue::UndeclaredStaticProperty)(
                            $this->context->getFile(),
                            $node->lineno,
                            [ $property_name, (string)$class_fqsen ],
                            $suggestion
                        )
                    );
                } else {
                    // The name is hex-encoded because property names are case-sensitive and the record of known methods is not.
                    if (!$is_known_assignment && self::isMethodOfReceiverKnownToExist($this->code_base, $this->context, $expr_node, '$' . \bin2hex($property_name))) {
                        // `if (property_exists($this, 'name')) { return $this->name; }`: a property of a subclass or a dynamic property
                        throw new UnanalyzableException(
                            $node,
                            "The property $property_name is not declared, and property_exists() showed that the object has it"
                        );
                    }
                    throw new IssueException(
                        Issue::fromType(Issue::UndeclaredProperty)(
                            $this->context->getFile(),
                            $node->lineno,
                            [ "$class_fqsen->$property_name" ],
                            $suggestion
                        )
                    );
                }
            }
        }

        throw new NodeException(
            $node,
            "Cannot figure out property from {$this->context}"
        );
    }

    /**
     * Warn if the expression of an AST_PROP is possibly invalid for an instance property
     * (both for reading and for writing)
     */
    public static function checkPossiblyUndeclaredInstanceProperty(CodeBase $code_base, Context $context, Node $node, string $property_name): void
    {
        $union_type = UnionTypeVisitor::unionTypeFromNode(
            $code_base,
            $context,
            $node->children['expr']
        );
        $invalid = UnionType::empty();
        foreach ($union_type->getTypeSet() as $type) {
            if (!$type->isPossiblyObject()) {
                $invalid = $invalid->withType($type);
            } elseif ($type->isNullableLabeled()) {
                $invalid = $invalid->withType(NullType::instance(false));
            }
        }
        if (!$invalid->isEmpty()) {
            if ($node->flags & PhanAnnotationAdder::FLAG_IGNORE_NULLABLE) {
                $invalid = $invalid->nonNullableClone();
            }
            if (!$invalid->isEmpty()) {
                // XXX: Previously, this would only warn about null/nullable, not about scalars and arrays.
                // Probably to reduce false positives.
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::PossiblyUndeclaredProperty,
                    $node->lineno,
                    $property_name,
                    $union_type,
                    $invalid
                );
            }
        }
    }

    /**
     * @throws NodeException|IssueException
     * @return no-return
     */
    private function throwExceptionForInvalidPropertyName(Node $node, bool $is_static): void
    {
        $property_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $node->children['prop']);
        if ($property_type->canCastToUnionType(StringType::instance(false)->asPHPDocUnionType(), $this->code_base)) {
            // If we know it can be a string, throw a NodeException instead of a specific issue
            throw new NodeException(
                $node,
                "Cannot figure out property name"
            );
        }
        throw new IssueException(
            Issue::fromType($is_static ? Issue::TypeInvalidStaticPropertyName : Issue::TypeInvalidPropertyName)(
                $this->context->getFile(),
                $node->lineno,
                [$property_type]
            )
        );
    }

    /**
     * @return Property
     * A declared property or a newly created dynamic property.
     *
     * @throws NodeException
     * An exception is thrown if we can't understand the node
     *
     * @throws UnanalyzableException
     * An exception is thrown if we can't find the given
     * class
     *
     * @throws CodeBaseException
     * An exception is thrown if we can't find the given
     * class
     *
     * @throws IssueException
     * An exception is thrown if $is_static, but the property doesn't exist.
     */
    public function getOrCreateProperty(
        string $property_name,
        bool $is_static
    ): Property {

        $magic_get_class = null;
        try {
            return $this->getProperty($is_static);
        } catch (IssueException $exception) {
            if ($is_static) {
                throw $exception;
            }
            // TODO: log types of IssueException that aren't for undeclared properties?
            // (in another PR)

            // For instance properties, ignore it,
            // because we'll create our own property
        } catch (UnanalyzableException $exception) {
            if ($is_static) {
                throw $exception;
            }
            // For instance properties, ignore it,
            // because we'll create our own property
            if ($exception instanceof UnanalyzableMagicPropertyException) {
                $magic_get_class = $exception->getClass();
            }
        }
        // Post-condition: $is_static is false, because otherwise an exception would have been thrown

        $node = $this->node;
        if (!($node instanceof Node)) {
            throw new AssertionError('$this->node must be a node');
        }

        try {
            $expected_type_categories = /* $is_static ? self::CLASS_LIST_ACCEPT_OBJECT_OR_CLASS_NAME : */ self::CLASS_LIST_ACCEPT_OBJECT;
            $expected_issue = /* $is_static ? Issue::TypeExpectedObjectStaticPropAccess : */ Issue::TypeExpectedObjectPropAccess;
            $class_list = (new ContextNode(
                $this->code_base,
                $this->context,
                $node->children['expr'] ?? null
            ))->getClassList(false, $expected_type_categories, $expected_issue);
        } catch (CodeBaseException $exception) {
            throw new IssueException(
                Issue::fromType(Issue::UndeclaredClassReference)(
                    $this->context->getFile(),
                    $node->lineno,
                    [ $exception->getFQSEN() ]
                )
            );
        }

        $class = \reset($class_list);

        if (!($class instanceof Clazz)) {
            // empty list
            throw new UnanalyzableException(
                $node,
                "Could not get class name from node"
            );
        }

        $flags = 0;
        if ($node->kind === ast\AST_STATIC_PROP) {
            $flags |= ast\flags\MODIFIER_STATIC;
        }

        $property_fqsen = FullyQualifiedPropertyName::make(
            $class->getFQSEN(),
            $property_name
        );

        // Otherwise, we'll create it
        // (An undeclared property of a class with __get() is created as Clazz::getPropertyByNameInContext() creates it for a read through __get():
        // a dynamic property with the type of __get(), to which assignments add their types.
        // Otherwise the property would have only the types of the writes when a write is analyzed before any read.)
        $property = new Property(
            $this->context,
            $property_name,
            $magic_get_class === $class ? $class->getMethodByName($this->code_base, '__get')->getUnionType()->withStaticResolvedInContext($class->getInternalContext()) : UnionType::empty(),
            $flags,
            $property_fqsen,
            UnionType::empty()
        );
        if ($magic_get_class === $class) {
            $property->setIsDynamicProperty(true);
        }

        $class->addProperty($this->code_base, $property, None::instance());

        return $property;
    }

    /**
     * @return GlobalConstant
     * Get the (non-class) constant associated with this node
     * in this context
     *
     * @throws IssueException
     * should be emitted by the caller if caught.
     */
    public function getConst(): GlobalConstant
    {
        $node = $this->node;
        if (!$node instanceof Node) {
            throw new AssertionError('$node must be a node');
        }

        if ($node->kind !== ast\AST_CONST) {
            throw new AssertionError("Node must be of type ast\AST_CONST");
        }

        $constant_name = $node->children['name']->children['name'] ?? null;
        if (!\is_string($constant_name)) {
            throw new AssertionError("Can't determine constant name");
        }

        $code_base = $this->code_base;
        $context = $this->context;
        $flags = $node->children['name']->flags ?? 0;
        try {
            // Fast path for true/false/null (nearly all calls): reaches the same result as the general code below
            // without validating a namespaced FQSEN each time. Any other outcome falls through to that code.
            if (\strlen($constant_name) <= 5 && \in_array($constant_lower = \strtolower($constant_name), ['true', 'false', 'null'], true)) {
                if (($flags & (ast\flags\NAME_RELATIVE | ast\flags\NAME_NOT_FQ)) === 0) {
                    return $code_base->getGlobalConstantByFQSEN(FullyQualifiedGlobalConstantName::fromFullyQualifiedString('\\' . $constant_lower));
                }
                if (($flags & ast\flags\NAME_RELATIVE) === 0 && !$context->hasNamespaceMapFor(\ast\flags\USE_CONST, $constant_name)) {
                    $namespace = $context->getNamespace();
                    // FQSENs are interned, so this returns the same object as make().
                    $fqsen = self::$special_constant_fqsen_in_namespace[$namespace . '\\' . $constant_name] ??= FullyQualifiedGlobalConstantName::make($namespace, $constant_name);
                    if ($code_base->hasGlobalConstantWithFQSEN($fqsen)
                        ? $fqsen->getNamespace() === '\\'
                        : !$context->getScope()->getVariableByNameOrNull(ConditionVisitor::CONSTANT_EXISTS_PREFIX . \ltrim($fqsen->__toString(), '\\'))) {
                        return $code_base->getGlobalConstantByFQSEN(FullyQualifiedGlobalConstantName::fromFullyQualifiedString('\\' . $constant_lower));
                    }
                }
            }
            if (($flags & ast\flags\NAME_RELATIVE) !== 0) {
                $fqsen = FullyQualifiedGlobalConstantName::make($context->getNamespace(), $constant_name);
            } elseif (($flags & ast\flags\NAME_NOT_FQ) !== 0) {
                if ($context->hasNamespaceMapFor(\ast\flags\USE_CONST, $constant_name)) {
                    // If we already have `use const CONST_NAME;`
                    $fqsen = $context->getNamespaceMapFor(\ast\flags\USE_CONST, $constant_name);
                    if (!($fqsen instanceof FullyQualifiedGlobalConstantName)) {
                        throw new AssertionError("expected to fetch a fully qualified const name for this namespace use");
                    }

                    // the fqsen from 'use myns\const_name;' was the only possible fqsen for that const.
                } else {
                    $fqsen = FullyQualifiedGlobalConstantName::make(
                        $context->getNamespace(),
                        $constant_name
                    );

                    if (!$code_base->hasGlobalConstantWithFQSEN($fqsen)) {
                        if (str_contains($constant_name, '\\')) {
                            $this->throwUndeclaredGlobalConstantIssueException($code_base, $context, $fqsen);
                        }
                        $constant_exists_variable = $context->getScope()->getVariableByNameOrNull(ConditionVisitor::CONSTANT_EXISTS_PREFIX . \ltrim($fqsen->__toString(), '\\'));
                        if ($constant_exists_variable &&
                            !$constant_exists_variable->getUnionType()->isPossiblyUndefined() &&
                            $constant_exists_variable->getFileRef()->getFile() === $context->getFile()) {
                            return $this->createPlaceholderGlobalConstant($fqsen);
                        }
                        $fqsen = FullyQualifiedGlobalConstantName::fromFullyQualifiedString(
                            $constant_name
                        );
                    }
                }
            } else {
                // This is a fully qualified constant
                $fqsen = FullyQualifiedGlobalConstantName::fromFullyQualifiedString(
                    $constant_name
                );
            }
        } catch (FQSENException $e) {
            throw new AssertionError("Impossible FQSENException: " . $e->getMessage());
        }

        // Handle true/false/null, even for edge cases such as `use const null as somethingelse;`
        $fqsen_lower = \strtolower($fqsen->__toString());
        if (\in_array($fqsen_lower, ['\true', '\false', '\null'], true)) {
            return $code_base->getGlobalConstantByFQSEN(
                // @phan-suppress-next-line PhanThrowTypeMismatchForCall
                FullyQualifiedGlobalConstantName::fromFullyQualifiedString(
                    $fqsen_lower
                )
            );
        }

        // This is either a fully qualified constant,
        // or a relative constant for which nothing was found in the namespace

        if (!$code_base->hasGlobalConstantWithFQSEN($fqsen)) {
            $constant_exists_variable = $context->getScope()->getVariableByNameOrNull(ConditionVisitor::CONSTANT_EXISTS_PREFIX . \ltrim($fqsen->__toString(), '\\'));
            if ($constant_exists_variable && !$constant_exists_variable->getUnionType()->isPossiblyUndefined() && $constant_exists_variable->getFileRef()->getFile() === $context->getFile()) {
                return $this->createPlaceholderGlobalConstant($fqsen);
            }
            $this->throwUndeclaredGlobalConstantIssueException($code_base, $context, $fqsen);
        }

        $constant = $code_base->getGlobalConstantByFQSEN($fqsen);

        if ($constant->isNSInternal($code_base)
            && !$constant->isNSInternalAccessFromContext(
                $code_base,
                $context
            )
        ) {
            // TODO: Refactor and also check namespaced constants
            $this->emitIssue(
                Issue::AccessConstantInternal,
                $node->lineno,
                (string)$constant->getFQSEN(),
                $constant->getElementNamespace(),
                $constant->getFileRef()->getFile(),
                $constant->getFileRef()->getLineNumberStart(),
                $context->getNamespace()
            );
        }

        return $constant;
    }

    private function createPlaceholderGlobalConstant(
        FullyQualifiedGlobalConstantName $fqsen
    ): GlobalConstant {
        return new GlobalConstant(
            $this->context,
            $fqsen->getName(),
            // The value is unknown. A nullable union here would make every use of the constant
            // look nullable, e.g. `intdiv(\SOME_CONST, 2)` after `if (defined('SOME_CONST'))`.
            UnionType::fromFullyQualifiedRealString('mixed'),
            0,
            $fqsen
        );
    }

    /**
     * @throws IssueException
     * @return never
     */
    private function throwUndeclaredGlobalConstantIssueException(CodeBase $code_base, Context $context, FullyQualifiedGlobalConstantName $fqsen): void
    {
        throw new IssueException(
            Issue::fromType(Issue::UndeclaredConstant)(
                $this->context->getFile(),
                $this->node->lineno ?? $context->getLineNumberStart(),
                [ $fqsen ],
                IssueFixSuggester::suggestSimilarGlobalConstant($code_base, $context, $fqsen)
            )
        );
    }

    /**
     * Returns only the first class constant found that could
     * possibly correspond to this callsite.
     *
     * @return ClassConstant
     * Get the first class constant associated with this node
     * in this context
     *
     * @throws NodeException
     * An exception is thrown if we can't understand the node
     *
     * @throws CodeBaseException
     * An exception is thrown if we can't find the given
     * class
     *
     * @throws UnanalyzableException
     * An exception is thrown if we hit a construct in which
     * we can't determine if the property exists or not
     *
     * @throws IssueException
     * An exception is thrown if an issue is found while getting
     * the list of possible classes.
     */
    public function getClassConst(): ClassConstant {
        return $this->getClassConstListInternal(true)[0];
    }

    /**
     * Returns the full list of class constants that could
     * possibly correspond to this callsite.
     *
     * @return list<ClassConstant>
     * Get the list of class constants associated with this node
     * in this context
     *
     * @throws NodeException
     * An exception is thrown if we can't understand the node
     *
     * @throws CodeBaseException
     * An exception is thrown if we can't find the given
     * class
     *
     * @throws UnanalyzableException
     * An exception is thrown if we hit a construct in which
     * we can't determine if the property exists or not
     *
     * @throws IssueException
     * An exception is thrown if an issue is found while getting
     * the list of possible classes.
     */
    public function getClassConstList(): array {
        return $this->getClassConstListInternal(false);
    }

    /**
     * @param bool $should_return_first_match
     * Set to true to short circuit and return only the first method found.
     *
     * @return list<ClassConstant>
     * Get the list of class constants associated with this node
     * in this context
     *
     * @throws NodeException
     * An exception is thrown if we can't understand the node
     *
     * @throws CodeBaseException
     * An exception is thrown if we can't find the given
     * class
     *
     * @throws UnanalyzableException
     * An exception is thrown if we hit a construct in which
     * we can't determine if the property exists or not
     *
     * @throws IssueException
     * An exception is thrown if an issue is found while getting
     * the list of possible classes.
     */
    public function getClassConstListInternal(bool $should_return_first_match): array
    {
        $node = $this->node;
        if (!($node instanceof Node)) {
            throw new AssertionError('$this->node must be a node');
        }

        $constant_name = $node->children['const'];

        if (PHP_VERSION_ID < 80300) {
            // Only string is allowed in PHP 8.2 and earlier
            if (!is_string($constant_name)) {
                throw new AssertionError('$constant_name must be a string in PHP < 8.3');
            }
        } else {
            // String and string type variables are allowed in PHP 8.3 and later
            if ($constant_name instanceof Node) {
                $constant_name = UnionTypeVisitor::anyStringLiteralForNode($this->code_base, $this->context, $constant_name);
            }
            if (!is_string($constant_name)) {
                $const_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $node->children['const']);
                if (!$const_type->canCastToUnionType(StringType::instance(false)->asPHPDocUnionType(), $this->code_base)) {
                    // If we know the name node can't be a string, throw an IssueException
                    throw new IssueException(
                        Issue::fromType(Issue::TypeInvalidConstantName)(
                            $this->context->getFile(),
                            $node->lineno,
                            [$const_type]
                        )
                    );
                }
                // Unable to infer type
                throw new NodeException(
                    $node,
                    'Cannot infer type of const name'
                );
            }
        }
        if (!\strcasecmp($constant_name, 'class')) {
            $constant_name = 'class';
        }

        $class_fqsen = null;

        $class_node_context = new ContextNode(
            $this->code_base,
            $this->context,
            $node->children['class']
        );
        try {
            $class_list = $class_node_context->getClassList(false, self::CLASS_LIST_ACCEPT_OBJECT_OR_CLASS_NAME);
        } catch (CodeBaseException $exception) {
            $exception_fqsen = $exception->getFQSEN();
            if ($constant_name === 'class') {
                throw new IssueException(
                    Issue::fromType(Issue::UndeclaredClassReference)(
                        $this->context->getFile(),
                        $node->lineno,
                        [(string)$exception_fqsen],
                        IssueFixSuggester::suggestSimilarClassForGenericFQSEN($this->code_base, $this->context, $exception_fqsen)
                    )
                );
            }
            throw new IssueException(
                Issue::fromType(Issue::UndeclaredClassConstant)(
                    $this->context->getFile(),
                    $node->lineno,
                    [$constant_name, (string)$exception_fqsen],
                    IssueFixSuggester::suggestSimilarClassForGenericFQSEN($this->code_base, $this->context, $exception_fqsen)
                )
            );
        }

        $constants = [];
        foreach ($class_list as $class) {
            // Check to see if the class has the constant
            if (!$class->hasConstantWithName(
                $this->code_base,
                $constant_name
            )) {
                // Remember the last class lacking the constant for the next issue message - but
                // not an interface named only by a `class-string<I>`, whose implementing class
                // may declare it.
                if (!$class_node_context->isInterfaceWithUnknownStaticMembers($class)) {
                    $class_fqsen = $class->getFQSEN();
                }
                continue;
            }

            $constant = $class->getConstantByNameInContext(
                $this->code_base,
                $constant_name,
                $this->context
            );
            $constants[] = $constant;

            if ($constant->isNSInternal($this->code_base)
                && !$constant->isNSInternalAccessFromContext(
                    $this->code_base,
                    $this->context
                )
            ) {
                $this->emitIssue(
                    Issue::AccessClassConstantInternal,
                    $node->lineno,
                    (string)($constant->isNSInternalMember() ? $constant->getRealDefiningFQSEN() : $constant->getFQSEN()),
                    $constant->getFileRef()->getFile(),
                    $constant->getFileRef()->getLineNumberStart()
                );
            }
            if ($constant->isDeprecated()) {
                $this->emitIssue(
                    Issue::DeprecatedClassConstant,
                    $node->lineno,
                    (string)$constant->getFQSEN(),
                    $constant->getFileRef()->getFile(),
                    $constant->getFileRef()->getLineNumberStart(),
                    $constant->getDeprecationReason()
                );
            }

            if ($should_return_first_match) {
                return $constants;
            }
        }

        if ($constants) {
            return $constants;
        }

        // If no class is found, we'll emit the error elsewhere
        if ($class_fqsen) {
            if (\count($class_list) === 1 && TraitUsingClasses::everyUsingClassHasMember($this->code_base, $this->context, $class_list[0], $node->children['class'], TraitUsingClasses::CONSTANT, $constant_name, $members)) {
                throw new TraitHostMemberException($node, "Every class using the trait has the constant $constant_name", $members);
            }
            $class_constant_fqsen = FullyQualifiedClassConstantName::make($class_fqsen, $constant_name);
            throw new IssueException(
                Issue::fromType(Issue::UndeclaredConstantOfClass)(
                    $this->context->getFile(),
                    $node->lineno,
                    [ "$class_fqsen::$constant_name" ],
                    IssueFixSuggester::suggestSimilarClassConstant($this->code_base, $this->context, $class_constant_fqsen)
                )
            );
        }

        throw new NodeException(
            $node,
            "Can't figure out constant {$constant_name} in node"
        );
    }

    /**
     * @return string
     * A unique and stable name for an anonymous class
     */
    public function getUnqualifiedNameForAnonymousClass(): string
    {
        if (!($this->node instanceof Node)) {
            throw new AssertionError('$this->node must be a node');
        }

        if (!($this->node->flags & ast\flags\CLASS_ANONYMOUS)) {
            throw new AssertionError('Node must be an anonymous class node');
        }

        $hash_material =
            $this->context->getFile() . '|' .
            $this->node->lineno . '|' .
            $this->node->children['__declId'];

        $class_name = 'anonymous_class_' . \substr(\md5($hash_material), 0, 8);

        return $class_name;
    }

    /**
     * @throws CodeBaseException if the closure could not be found
     */
    public function getClosure(): Func
    {
        if (!$this->node instanceof Node) {
            throw new CodeBaseException(
                null,
                "Could not find closure - invalid node. This should not happen."
            );
        }
        $closure_fqsen =
            FullyQualifiedFunctionName::fromClosureInContext(
                $this->context,
                $this->node
            );

        if (!$this->code_base->hasFunctionWithFQSEN($closure_fqsen)) {
            throw new CodeBaseException(
                $closure_fqsen,
                "Could not find closure $closure_fqsen"
            );
        }

        return $this->code_base->getFunctionByFQSEN($closure_fqsen);
    }

    /**
     * @throws IssueException if the list of possible classes couldn't be determined.
     */
    public function resolveClassNameInContext(): ?FullyQualifiedClassName
    {
        // A function argument to resolve into an FQSEN
        $arg = $this->node;

        try {
            if (\is_string($arg)) {
                // Class_alias treats arguments as fully qualified strings.
                return FullyQualifiedClassName::fromFullyQualifiedString($arg);
            }
            if ($arg instanceof Node
                && $arg->kind === ast\AST_CLASS_NAME) {
                $class_type = UnionTypeVisitor::unionTypeFromClassNode(
                    $this->code_base,
                    $this->context,
                    $arg->children['class']
                );

                // If we find a class definition, then return it. There should be 0 or 1.
                // (Expressions such as 'int::class' are syntactically valid, but would have 0 results).
                foreach ($class_type->asClassFQSENList($this->context) as $class_fqsen) {
                    return $class_fqsen;
                }
            }

            $class_name = $this->getEquivalentPHPScalarValue();
            // TODO: Emit
            if (\is_string($class_name)) {
                return FullyQualifiedClassName::fromFullyQualifiedString($class_name);
            }
        } catch (FQSENException $e) {
            throw new IssueException(
                Issue::fromType($e instanceof EmptyFQSENException ? Issue::EmptyFQSENInClasslike : Issue::InvalidFQSENInClasslike)(
                    $e instanceof EmptyFQSENException ? Issue::EmptyFQSENInClasslike : Issue::InvalidFQSENInClasslike,
                    $this->node->lineno ?? $this->context->getLineNumberStart(),
                    [$e->getFQSEN()]
                )
            );
        }

        return null;
    }

    // Flags for getEquivalentPHPValue

    // Should this attempt to resolve arrays?
    public const RESOLVE_ARRAYS = (1 << 0);
    // Should this attempt to resolve array keys?
    public const RESOLVE_ARRAY_KEYS = (1 << 1);
    // Should this attempt to resolve array values?
    public const RESOLVE_ARRAY_VALUES = (1 << 2);
    // Should this attempt to resolve accesses to constants?
    public const RESOLVE_CONSTANTS = (1 << 3);
    // If resolving array keys fails, should this use a placeholder?
    public const RESOLVE_KEYS_USE_FALLBACK_PLACEHOLDER = (1 << 4);
    // Skip unknown keys
    public const RESOLVE_KEYS_SKIP_UNKNOWN_KEYS = (1 << 5);
    // Resolve unary and binary operations.
    public const RESOLVE_OPS = (1 << 6);
    // Resolve calls to is_int, is_null, isset/empty, etc.
    public const RESOLVE_TYPE_CHECKS = (1 << 6);
    // Resolve variables, but only if this was defined as a constant AST.
    // This currently only supports static variables.
    // When disabled, all variables will be resolved.
    public const RESOLVE_ONLY_CONSTANT_VARS = (1 << 7);
    // Don't use variables.
    public const RESOLVE_DONT_USE_VARS = (1 << 8);

    public const RESOLVE_DEFAULT =
        self::RESOLVE_ARRAYS |
        self::RESOLVE_ARRAY_KEYS |
        self::RESOLVE_ARRAY_VALUES |
        self::RESOLVE_CONSTANTS |
        self::RESOLVE_KEYS_USE_FALLBACK_PLACEHOLDER;

    public const RESOLVE_SCALAR_DEFAULT =
        self::RESOLVE_CONSTANTS |
        self::RESOLVE_KEYS_USE_FALLBACK_PLACEHOLDER;

    /**
     * @param int $flags - See self::RESOLVE_*
     * @return ?array<mixed,mixed> - returns an array if elements could be resolved.
     */
    private function getEquivalentPHPArrayElements(Node $node, int $flags): ?array
    {
        $elements = [];
        foreach ($node->children as $child_node) {
            if (!($child_node instanceof Node)) {
                self::warnAboutEmptyArrayElements($this->code_base, $this->context, $node);
                continue;
            }
            $key_node = ($flags & self::RESOLVE_ARRAY_KEYS) !== 0 ? ($child_node->children['key'] ?? null) : null;
            $value_node = $child_node->children['value'] ?? null;
            if (self::RESOLVE_ARRAY_VALUES) {
                $value_node = $this->getEquivalentPHPValueForNode($value_node, $flags);
            }
            // NOTE: this has some overlap with DuplicateKeyPlugin
            if ($key_node === null) {
                $elements[] = $value_node;
            } elseif (\is_scalar($key_node)) {
                $elements[$key_node] = $value_node;  // Check for float?
            } else {
                $key = $this->getEquivalentPHPValueForNode($key_node, $flags);
                if (\is_scalar($key)) {
                    $elements[$key] = $value_node;
                } else {
                    if (($flags & self::RESOLVE_KEYS_USE_FALLBACK_PLACEHOLDER) !== 0) {
                        $elements[] = $value_node;
                    } else {
                        // TODO: Alternate strategies?
                        return null;
                    }
                }
            }
        }
        return $elements;
    }

    /**
     * @param Node $node a node of kind AST_ARRAY
     * @suppress PhanUndeclaredProperty this adds a dynamic property
     */
    public static function warnAboutEmptyArrayElements(CodeBase $code_base, Context $context, Node $node): void
    {
        if (isset($node->didWarnAboutEmptyArrayElements)) {
            return;
        }
        $node->didWarnAboutEmptyArrayElements = true;

        $lineno = $node->lineno;
        foreach ($node->children as $child_node) {
            if (!$child_node instanceof Node) {
                // Emit the line number of the nearest Node before this empty element
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::SyntaxError,
                    $lineno,
                    "Cannot use empty array elements in arrays"
                );
                continue;
            }
            // Update the line number of the nearest Node
            $lineno = $child_node->lineno;
        }
    }
    /**
     * This converts an AST node in context to the value it represents.
     * This is useful for plugins, etc, and will gradually improve.
     *
     * @see self::getEquivalentPHPValue()
     *
     * @param ?(Node|array|resource|float|int|string) $node
     * @return Node|string[]|int[]|float[]|string|float|int|bool|resource|null -
     *         If this could be resolved and we're certain of the value, this gets a raw PHP value for $node.
     *         Otherwise, this returns $node.
     */
    public function getEquivalentPHPValueForNode($node, int $flags, bool $should_catch_issue_exception = true)
    {
        if (!($node instanceof Node)) {
            return $node;
        }
        $kind = $node->kind;
        switch ($kind) {
            case ast\AST_ARRAY:
                if (($flags & self::RESOLVE_ARRAYS) === 0 || ASTSimplifier::isTrimmedArray($node)) {
                    // A trimmed array does not have all of the elements of the array in the code (see ast_trim_max_elements_per_level)
                    return $node;
                }
                $elements = $this->getEquivalentPHPArrayElements($node, $flags);
                if ($elements === null) {
                    // Attempted to resolve elements but failed at one or more elements.
                    return $node;
                }
                return $elements;
            case ast\AST_CONST:
                $name = $node->children['name']->children['name'] ?? null;
                if (\is_string($name)) {
                    switch (\strtolower($name)) {
                        case 'false':
                            return false;
                        case 'true':
                            return true;
                        case 'null':
                            return null;
                    }
                }
                if (($flags & self::RESOLVE_CONSTANTS) === 0) {
                    return $node;
                }
                try {
                    $constant = (new ContextNode($this->code_base, $this->context, $node))->getConst();
                } catch (Exception) {
                    // Is there a need to catch IssueException as well?
                    return $node;
                }
                // TODO: Recurse, but don't try to resolve constants again
                $new_node = $constant->getNodeForValue();
                if (is_object($new_node)) {
                    // Avoid infinite recursion, only resolve once
                    $recursiveFlags = $flags & ~(self::RESOLVE_CONSTANTS | self::RESOLVE_ONLY_CONSTANT_VARS | self::RESOLVE_DONT_USE_VARS);
                    $new_node = (new ContextNode($this->code_base, $constant->getContext(), $new_node))
                        ->getEquivalentPHPValueForNode($new_node, $recursiveFlags, $should_catch_issue_exception);
                }
                return $new_node;
            case ast\AST_CLASS_CONST:
                if (($flags & self::RESOLVE_CONSTANTS) === 0) {
                    return $node;
                }
                try {
                    $constant = (new ContextNode($this->code_base, $this->context, $node))->getClassConst();
                } catch (\Exception) {
                    return $node;
                }
                // TODO: Recurse, but don't try to resolve constants again
                $new_node = $constant->getNodeForValue();
                if (is_object($new_node)) {
                    // Avoid infinite recursion, only resolve once
                    $new_node = (new ContextNode($this->code_base, $constant->getContext(), $new_node))
                        ->getEquivalentPHPValueForNode($new_node, $flags & ~self::RESOLVE_CONSTANTS, $should_catch_issue_exception);
                }
                return $new_node;
            case ast\AST_CLASS_NAME:
                try {
                    return UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $node, false)->asSingleScalarValueOrNull() ?? $node;
                } catch (\Exception) {
                    return $node;
                }
            case ast\AST_MAGIC_CONST:
                // TODO: Look into eliminating this
                return $this->getValueForMagicConstByNode($node);
            case ast\AST_BINARY_OP:
                if ($flags & self::RESOLVE_OPS) {
                    return $this->getValueForBinaryOp($node, $flags);
                }
                break;
            case ast\AST_UNARY_OP:
                if ($flags & self::RESOLVE_OPS) {
                    return $this->getValueForUnaryOp($node, $flags);
                }
                break;
            case ast\AST_EMPTY:
                if ($flags & self::RESOLVE_TYPE_CHECKS) {
                    return $this->getValueForEmptyCheck($node, $flags);
                }
                break;
            case ast\AST_ISSET:
                if ($flags & self::RESOLVE_TYPE_CHECKS) {
                    // fprintf(STDERR, "Computing isset for %s\n", \Phan\Debug::nodeToString($node));
                    return $this->getValueForIssetCheck($node, $flags);
                }
                break;
            case ast\AST_CALL:
                if ($flags & self::RESOLVE_TYPE_CHECKS) {
                    // fprintf(STDERR, "Computing isset for %s\n", \Phan\Debug::nodeToString($node));
                    return $this->getValueForCall($node, $flags);
                }
                break;
            case ast\AST_VAR:
                if ($flags & self::RESOLVE_ONLY_CONSTANT_VARS) {
                    if (!$this->isVarWithConstantDefinition($node)) {
                        return $node;
                    }
                    // fall through.
                }
                break;
            default:
                if ($flags & self::RESOLVE_ONLY_CONSTANT_VARS) {
                    // Don't resolve other node kinds not in this list.
                    return $node;
                }
                break;
        }
        $node_type = UnionTypeVisitor::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node,
            $should_catch_issue_exception
        );
        $value = $node_type->asValueOrNullOrSelf();
        if (\is_object($value)) {
            return $node;
        }
        return $value;
    }

    /**
     * Check if this variable is one which Phan has inferred to be likely
     * to have a definition that was constant at this point in the codebase.
     * (This is a heuristic)
     */
    public function isVarWithConstantDefinition(Node $node): bool
    {
        if ($node->kind !== ast\AST_VAR) {
            return false;
        }
        $name = $node->children['name'];
        if (!is_string($name)) {
            return false;
        }
        $scope = $this->context->getScope();
        if ($scope->hasVariableWithName($name)) {
            return ($scope->getVariableByName($name)->getPhanFlags() & \Phan\Language\Element\Flags::IS_CONSTANT_DEFINITION) !== 0;
        }
        return false;
    }

    /**
     * @return Node|string[]|int[]|float[]|string|float|int|bool|null -
     *         If this could be resolved and we're certain of the value,
     *         this gets a raw PHP value for the binary operation represented by $node.
     *         Otherwise, this returns $node.
     */
    private function getValueForBinaryOp(Node $node, int $flags): Node|array|bool|float|int|null|string
    {
        $left_value = $this->getEquivalentPHPValueForNode($node->children['left'], $flags);
        if ($left_value instanceof Node) {
            return $node;
        }
        $right_value = $this->getEquivalentPHPValueForNode($node->children['right'], $flags);
        if ($right_value instanceof Node) {
            return $node;
        }
        try {
            return InferValue::computeBinaryOpResult($left_value, $right_value, $node->flags);
        } catch (Error $e) {
            self::handleErrorInOperation($node, $e);
            return $node;
        }
    }

    private function handleErrorInOperation(Node $node, Error $e): void
    {
        $this->emitIssue(
            Issue::TypeErrorInOperation,
            $node->lineno,
            ASTReverter::toShortString($node),
            $e->getMessage()
        );
    }

    /**
     * @return Node|string[]|int[]|float[]|string|float|int|bool|null -
     *         If this could be resolved and we're certain of the value,
     *         then this gets a raw PHP value for the unary operation represented by $node.
     *         Otherwise, this returns $node.
     */
    private function getValueForUnaryOp(Node $node, int $flags): Node|array|bool|float|int|null|string
    {
        $operand_value = $this->getEquivalentPHPValueForNode($node->children['expr'], $flags);
        // fprintf(STDERR, "Computing unary op for %s : operand = %s\n", \Phan\Debug::nodeToString($node), json_encode($operand_value));
        if ($operand_value instanceof Node) {
            return $node;
        }

        try {
            // @phan-suppress-next-line PhanPartialTypeMismatchArgument throwing an Error is caught
            return InferValue::computeUnaryOpResult($operand_value, $node->flags);
        } catch (Error $e) {
            self::handleErrorInOperation($node, $e);
            return $node;
        }
    }

    /**
     * @param Node $node a node of kind AST_EMPTY
     * @return Node|bool
     *         If this could be resolved and we're certain of the value, this gets a raw PHP boolean for $node.
     *         Otherwise, this returns $node.
     */
    private function getValueForEmptyCheck(Node $node, int $flags): Node|bool
    {
        $expr_value = $this->getEquivalentPHPValueForNode($node->children['expr'], $flags);
        if ($expr_value instanceof Node) {
            return $node;
        }

        return !$expr_value;
    }

    /**
     * @param Node $node a node of kind AST_ISSET
     * @return Node|bool
     *         If this could be resolved and we're certain of the result returned by isset,
     *         this gets a raw PHP boolean for $node.
     *         Otherwise, this returns $node.
     */
    private function getValueForIssetCheck(Node $node, int $flags): Node|bool
    {
        $var_value = $this->getEquivalentPHPValueForNode($node->children['var'], $flags);
        if ($var_value instanceof Node) {
            return $node;
        }

        return $var_value !== null;
    }

    // Type checks that can act on a single argument
    private const TYPE_CHECK_SET = [
        'is_array' => true,
        'is_bool' => true,
        'is_callable' => true,
        'is_double' => true,
        'is_float' => true,
        'is_int' => true,
        'is_integer' => true,
        'is_iterable' => true,
        'is_long' => true,
        'is_null' => true,
        'is_numeric' => true,
        'is_object' => true,
        'is_real' => true,
        'is_resource' => true,
        'is_scalar' => true,
        'is_string' => true,
    ];

    /**
     * @param Node $node a node of kind AST_CALL
     * @return Node|bool
     *         If this could be resolved and we're certain of the return value of the call,
     *         this gets a raw result for $node (currently limited to booleans, e.g. is_string($var).
     *         Otherwise, this returns $node.
     */
    private function getValueForCall(Node $node, int $flags): Node|bool
    {
        $arg_list = $node->children['args']->children;
        // arg_list[0] should always be set.
        if (\count($arg_list) !== 1 || !isset($arg_list[0])) {
            return $node;
        }
        $raw_function_name = ConditionVisitor::getGlobalFunctionName($node, $this->context, $this->code_base);
        if (!is_string($raw_function_name)) {
            return $node;
        }
        if (!isset(self::TYPE_CHECK_SET[$raw_function_name])) {
            return $node;
        }
        $arg_value = $this->getEquivalentPHPValueForNode($arg_list[0], $flags);
        if ($arg_value instanceof Node) {
            return $node;
        }

        // Given some known function name and the resolved value of the argument to the function,
        // evaluate what the result is.
        // e.g. `is_null($someStaticValue)`
        return $raw_function_name($arg_value);
    }

    /**
     * @return array|string|int|float|bool|null|Node the value of the corresponding PHP constant,
     * or the original node if that could not be determined
     * @suppress PhanUnreferencedPublicMethod
     */
    public function getValueForMagicConst(): Node|array|bool|float|int|null|string
    {
        $node = $this->node;
        if (!($node instanceof Node && $node->kind === ast\AST_MAGIC_CONST)) {
            throw new AssertionError(__METHOD__ . ' expected AST_MAGIC_CONST');
        }
        return $this->getValueForMagicConstByNode($node);
    }

    /**
     * @return array|string|int|float|bool|null|Node the value of the corresponding PHP magic constant (e.g. __FILE__),
     * or the original node if that could not be determined
     */
    public function getValueForMagicConstByNode(Node $node): Node|array|bool|float|int|null|string
    {
        $result = (new UnionTypeVisitor($this->code_base, $this->context))->visitMagicConst($node)->asSingleScalarValueOrNullOrSelf();
        return is_object($result) ? $node : $result;
    }

    /**
     * This converts an AST node in context to the value it represents.
     * This is useful for plugins, etc, and will gradually improve.
     *
     * This does not create new object instances.
     *
     * @return Node|string[]|int[]|float[]|string|float|int|bool|resource|null -
     *   If this could be resolved and we're certain of the value, this gets an equivalent definition.
     *   Otherwise, this returns $node.
     */
    public function getEquivalentPHPValue(int $flags = self::RESOLVE_DEFAULT, bool $should_catch_issue_exception = true)
    {
        return $this->getEquivalentPHPValueForNode($this->node, $flags, $should_catch_issue_exception);
    }

    /**
     * @return Node|string[]|int[]|float[]|string|float|int|bool|resource|null -
     *   If this could be resolved and we're certain of the value, this gets an equivalent definition.
     *   Otherwise, this returns $node.
     */
    public function getEquivalentPHPValueForControlFlowAnalysis()
    {
        return $this->getEquivalentPHPValueForNode(
            $this->node,
            self::RESOLVE_ARRAYS |
            self::RESOLVE_ARRAY_KEYS |
            self::RESOLVE_ARRAY_VALUES |
            self::RESOLVE_OPS |
            self::RESOLVE_ONLY_CONSTANT_VARS |
            self::RESOLVE_TYPE_CHECKS
        );
    }

    /**
     * This converts an AST node (of any kind) in context to the value it represents.
     * This is useful for plugins, etc, and will gradually improve.
     *
     * This does not create new object instances.
     *
     * @return Node|string|float|int|bool|null|resource -
     *         If this could be resolved and we're certain of the value, this gets an equivalent definition.
     *         Otherwise, if this would be an array or an object, this returns $node.
     *
     * @suppress PhanPartialTypeMismatchReturn the flags prevent this from returning an array
     */
    public function getEquivalentPHPScalarValue(bool $should_catch_issue_exception = true)
    {
        return $this->getEquivalentPHPValueForNode(
            $this->node,
            self::RESOLVE_SCALAR_DEFAULT,
            $should_catch_issue_exception
        );
    }
}

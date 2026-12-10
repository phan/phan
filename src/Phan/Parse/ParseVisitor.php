<?php

declare(strict_types=1);

namespace Phan\Parse;

use AssertionError;
use ast;
use ast\Node;
use InvalidArgumentException;
use Phan\Analysis\MagicMethodSignatureAnalyzer;
use Phan\Analysis\ScopeVisitor;
use Phan\AST\ASTHasher;
use Phan\AST\ASTReverter;
use Phan\AST\ContextNode;
use Phan\AST\InlineVarComments;
use Phan\AST\PartialApplication;
use Phan\AST\UnionTypeVisitor;
use Phan\CodeBase;
use Phan\Config;
use Phan\Daemon;
use Phan\Exception\FQSENException;
use Phan\Exception\IssueException;
use Phan\Exception\UnanalyzableException;
use Phan\Issue;
use Phan\Language\Context;
use Phan\Language\Element\AddressableElementInterface;
use Phan\Language\Element\Attribute;
use Phan\Language\Element\ClassConstant;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\Comment;
use Phan\Language\Element\Comment\Builder;
use Phan\Language\Element\EnumCase;
use Phan\Language\Element\Flags;
use Phan\Language\Element\Func;
use Phan\Language\Element\FunctionFactory;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Element\GlobalConstant;
use Phan\Language\Element\Method;
use Phan\Language\Element\Parameter;
use Phan\Language\Element\Property;
use Phan\Language\Element\PropertyHook;
use Phan\Language\ElementContext;
use Phan\Language\FQSEN\FullyQualifiedClassConstantName;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedFunctionName;
use Phan\Language\FQSEN\FullyQualifiedGlobalConstantName;
use Phan\Language\FQSEN\FullyQualifiedMethodName;
use Phan\Language\FQSEN\FullyQualifiedPropertyName;
use Phan\Language\FutureUnionType;
use Phan\Language\Scope\BranchScope;
use Phan\Language\Type;
use Phan\Language\Type\ArrayShapeType;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\MixedType;
use Phan\Language\Type\NeverType;
use Phan\Language\Type\NullType;
use Phan\Language\UnionType;
use Phan\Library\FileCache;
use Phan\Library\IncrementalAnalysis\DependencyTracker;
use Phan\Library\None;
use Phan\Plugin\ConfigPluginSet;
use WeakMap;

use function count;

/**
 * The class is a visitor for AST nodes that does parsing. Each
 * visitor populates the $code_base with any
 * globally accessible structural elements and will return a
 * possibly new context as modified by the given node.
 *
 * @property-read CodeBase $code_base
 *
 * @phan-file-suppress PhanUnusedPublicMethodParameter implementing faster no-op methods for common visit*
 * @phan-file-suppress PhanPartialTypeMismatchArgument
 * @phan-file-suppress PhanPartialTypeMismatchArgumentInternal
 *
 * @method Context __invoke(Node $node)
 */
class ParseVisitor extends ScopeVisitor
{

    /**
     * @param Context $context
     * The context of the parser at the node for which we'd
     * like to determine a type
     *
     * @param CodeBase $code_base
     * The global code base in which we store all
     * state
     */
    /*
    public function __construct(
        CodeBase $code_base,
        Context $context
    ) {
        parent::__construct($code_base, $context);
    }
     */

    /**
     * @return bool whether this is the name `self`, `parent` or `static`, which php does not allow after `extends` or `implements`
     */
    private static function isReservedClassReference(Node $node): bool
    {
        if ($node->kind !== ast\AST_NAME || $node->flags !== ast\flags\NAME_NOT_FQ) {
            return false;
        }
        return \in_array(\strtolower((string)$node->children['name']), ['self', 'parent', 'static'], true);
    }

    /**
     * Visit a node with kind `\ast\AST_CLASS`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     * @throws FQSENException if the node has invalid names
     */
    public function visitClass(Node $node): Context
    {
        if ($node->flags & \ast\flags\CLASS_ANONYMOUS) {
            $class_name = (new ContextNode(
                $this->code_base,
                $this->context,
                $node
            ))->getUnqualifiedNameForAnonymousClass();
        } else {
            $class_name = (string)$node->children['name'];
        }

        // This happens now and then and I have no idea
        // why.
        if ($class_name === '') {
            return $this->context;
        }
        if (!($node->flags & \ast\flags\CLASS_ANONYMOUS)) {
            $class_kind = ($node->flags & \ast\flags\CLASS_INTERFACE) ? 'an interface' : (($node->flags & \ast\flags\CLASS_TRAIT) ? 'a trait' : (($node->flags & \ast\flags\CLASS_ENUM) ? 'an enum' : 'a class'));
            $this->warnAboutNameReservedInFutureVersion($class_name, ['let', 'is'], $class_kind, $node->lineno);
            // "_" is deprecated as the name of a class since PHP 8.4
            $this->warnAboutNameReservedInFutureVersion($class_name, ['_'], $class_kind, $node->lineno, 80400);
            if (FullyQualifiedClassName::isReservedName($class_name)) {
                // `class int {}`, `enum self {}`
                $this->emitIssue(Issue::ReservedClassName, $node->lineno, $class_name, $class_kind . ' name');
            }
        }

        $class_fqsen = FullyQualifiedClassName::fromStringInContext(
            $class_name,
            $this->context
        );

        // Hunt for an available alternate ID if necessary
        $alternate_id = 0;
        while ($this->code_base->hasClassWithFQSEN($class_fqsen)) {
            $class_fqsen = $class_fqsen->withAlternateId(++$alternate_id);
        }

        $class_fqsen->setPreferredName($class_name);

        if ($alternate_id > 0) {
            Daemon::debugf("Using an alternate for %s: %d\n", $class_fqsen, $alternate_id);
        }

        // Build the class from what we know so far
        $class_context = $this->context
            ->withLineNumberStart($node->lineno)
            ->withLineNumberEnd($node->endLineno ?? 0);

        $class = new Clazz(
            $class_context,
            $class_name,
            $class_fqsen->asRealUnionType(),
            $node->flags,
            $class_fqsen
        );
        $class->setDeclId($node->children['__declId']);
        if (self::$guarded_declarations !== null && isset(self::$guarded_declarations[$node])) {
            $class->setPhanFlags($class->getPhanFlags() | Flags::IS_GUARDED_DECLARATION);
        }
        if (self::$if_branch_declarations !== null && isset(self::$if_branch_declarations[$node])) {
            $class->setIfBranches(self::$if_branch_declarations[$node]);
        }
        $class->setDidFinishParsing(false);
        $class->setAttributeList(Attribute::fromNodeForAttributeList(
            $this->code_base,
            $class_context,
            $node->children['attributes'] ?? null
        ));
        if ($class->hasDeprecatedAttribute()) {
            $class->setIsDeprecated(true);
        }
        if ($node->flags & ast\flags\CLASS_ENUM) {
            $this->populateEnumClass($class, $class_context, $node);
        }
        if (($node->flags & ast\flags\CLASS_READONLY) && Config::get_closest_target_php_version_id() < 80200) {
            $this->emitIssue(
                Issue::CompatibleReadonlyClass,
                $node->lineno,
                (string)$class_fqsen
            );
        }

        try {
            // Set the scope of the class's context to be the
            // internal scope of the class
            $class_context = $class_context->withScope(
                $class->getInternalScope()
            );

            $doc_comment = $node->children['docComment'] ?? '';
            $class->setDocComment($doc_comment);
            // (Before the statements of the class are visited)
            $this->attachDocCommentsOfTraitUses($node);

            // Add the class to the code base as a globally
            // accessible object
            // This must be done before Comment::fromStringInContext
            // so that the class definition is available there.
            $this->code_base->addClass($class);

            // Track class declaration for incremental analysis
            DependencyTracker::track($class_fqsen->__toString(), 'declares');

            // Get a comment on the class declaration
            $comment = Comment::fromStringInContext(
                InlineVarComments::withoutStatementVarTags($this->context->getFile(), $doc_comment, $node->lineno),
                $this->code_base,
                $class_context,
                $node->lineno,
                Comment::ON_CLASS
            );

            // Add any template types parameterizing a generic class
            foreach ($comment->getTemplateTypeList() as $template_type) {
                $class->getInternalScope()->addTemplateType($template_type);
            }
            $template_type_default_map = $comment->getTemplateTypeDefaultMap();
            if ($template_type_default_map) {
                $class->setTemplateTypeDefaultMap($template_type_default_map);
            }

            // Handle @phan-immutable, @deprecated, @internal,
            // @phan-forbid-undeclared-magic-properties, and @phan-forbid-undeclared-magic-methods
            $class->setPhanFlags($class->getPhanFlags() | $comment->getPhanFlagsForClass());

            $class->setSuppressIssueSet(
                $comment->getSuppressIssueSet()
            );

            // Depends on code_base for checking existence of __get and __set.
            // TODO: Add a check in analyzeClasses phase that magic @property declarations
            // are limited to classes with either __get or __set declared (or interface/abstract
            $class->setMagicPropertyMap(
                $comment->getMagicPropertyMap(),
                $this->code_base
            );

            // Depends on code_base for checking existence of __call or __callStatic.
            // TODO: Add a check in analyzeClasses phase that magic @method declarations
            // are limited to classes with either __get or __set declared (or interface/abstract)
            $class->setMagicMethodMap(
                $comment->getMagicMethodMap(),
                $this->code_base
            );

            // Look to see if we have a parent class
            $extends_node = $node->children['extends'] ?? null;
            $parent_class_name = '';
            if ($extends_node instanceof Node && self::isReservedClassReference($extends_node)) {
                // `class A extends parent {}`
                $this->emitIssue(Issue::ReservedClassName, $extends_node->lineno, (string)$extends_node->children['name'], 'a class name');
            } elseif ($extends_node instanceof Node) {
                try {
                    $parent_class_name = UnionTypeVisitor::unionTypeFromClassNode($this->code_base, $this->context, $extends_node)->__toString();
                } catch (IssueException $e) {
                    // E.g. `class A extends parent {}`
                    Issue::maybeEmitInstance($this->code_base, $this->context, $e->getIssueInstance());
                }
            }
            if ($extends_node instanceof Node && $parent_class_name !== '') {
                // The name is fully qualified.
                // This will throw an FQSENException if php-ast or the polyfill unexpectedly parsed an invalid class name.
                $parent_fqsen = FullyQualifiedClassName::fromFullyQualifiedString(
                    $parent_class_name
                );

                // Set the parent for the class
                $class->setParentType($parent_fqsen->asType(), $extends_node->lineno);

                // Track parent class dependency for incremental analysis
                DependencyTracker::track($parent_fqsen->__toString(), 'extends');
            }

            // If the class explicitly sets its overriding extension type,
            // set that on the class
            $inherited_type_option = $comment->getInheritedTypeOption();
            // Ignore `@extends` with a type that is not a class, e.g. `@extends class-string<C>`
            if ($inherited_type_option->isDefined() && $inherited_type_option->get()->isObjectWithKnownFQSEN()) {
                if ($class->isClass()) {
                    // TODO: Emit issue if this does not match `class ... extends`
                    $class->setParentType($inherited_type_option->get());
                } elseif ($class->isTrait()) {
                    // This seems to work only by accident; traits are not supposed to have parent classes.
                    // However, users rely on it, and it's kind of neat to have. See discussion on #5002.
                    // TODO: Emit issue if this does not match the `use` on the referenced class
                    // TODO: Emit issue if there is a `use` on any other class (and not a subclass)
                    $class->setParentType($inherited_type_option->get());
                }
                // For an interface, the (at)extends annotations are read below, after the interfaces that it extends.
            }

            $class->setMixinTypes($comment->getMixinTypes());

            // Add any implemented interfaces
            foreach ($node->children['implements']->children ?? [] as $name_node) {
                if (!$name_node instanceof Node) {
                    throw new AssertionError('Expected list of AST_NAME nodes');
                }
                if (self::isReservedClassReference($name_node)) {
                    // `class A implements self {}`, `interface I extends static {}`
                    $this->emitIssue(Issue::ReservedClassName, $name_node->lineno, (string)$name_node->children['name'], 'an interface name');
                    continue;
                }
                try {
                    $name = (string)UnionTypeVisitor::unionTypeFromClassNode($this->code_base, $this->context, $name_node);
                } catch (IssueException $e) {
                    // E.g. `class A implements parent {}`
                    Issue::maybeEmitInstance($this->code_base, $this->context, $e->getIssueInstance());
                    continue;
                }
                $interface_fqsen = FullyQualifiedClassName::fromFullyQualifiedString($name);
                $class->addInterfaceClassFQSEN(
                    $interface_fqsen,
                    $name_node->lineno
                );

                // Track interface dependency for incremental analysis
                DependencyTracker::track($interface_fqsen->__toString(), 'implements');
            }

            if ($class->isInterface()) {
                $this->addExtendedInterfaceTypes($class, $comment);
            }

            // Process @implements annotations to provide template parameters for interfaces
            foreach ($comment->getImplementedTypes() as $implemented_type) {
                if (!$implemented_type->isObjectWithKnownFQSEN()) {
                    // e.g. `@implements class-string<T>`
                    continue;
                }
                // Extract the FQSEN from the type (e.g., Iterator<int, T> -> Iterator)
                $interface_fqsen = FullyQualifiedClassName::fromType($implemented_type);
                $class->setInterfaceType($interface_fqsen, $implemented_type);
            }

            // Process @use annotations to provide template parameters for traits
            foreach ($comment->getUsedTraitTypes() as $used_trait_type) {
                if (!$used_trait_type->isObjectWithKnownFQSEN()) {
                    // e.g. `@use class-string<T>`
                    continue;
                }
                // Extract the FQSEN from the type (e.g., Repository<User> -> Repository)
                $trait_fqsen = FullyQualifiedClassName::fromType($used_trait_type);
                $class->setTraitType($trait_fqsen, $used_trait_type);
            }

            foreach ($comment->getRequiredExtendsTypes() as $required_type) {
                if (!$required_type->isObjectWithKnownFQSEN()) {
                    continue;
                }
                $class->addRequiredExtendsFQSEN(FullyQualifiedClassName::fromType($required_type));
            }

            foreach ($comment->getRequiredImplementsTypes() as $required_type) {
                if (!$required_type->isObjectWithKnownFQSEN()) {
                    continue;
                }
                $class->addRequiredImplementsFQSEN(FullyQualifiedClassName::fromType($required_type));
            }

            $custom_annotations = $comment->getCustomAnnotations();
            if ($custom_annotations) {
                $class->setCustomAnnotations($custom_annotations);
                // The members of the class are parsed after this.
                $this->handleCustomAnnotations($class, $comment);
            }
        } finally {
            $class->setDidFinishParsing(true);
        }

        return $class_context;
    }

    /**
     * Use the `(at)extends Interface<T>` annotations of an interface (one for each interface that it extends)
     * as the template parameters of the interfaces that it extends.
     */
    private function addExtendedInterfaceTypes(Clazz $class, Comment $comment): void
    {
        $extended_types = $comment->getExtendedTypes();
        if (!$extended_types) {
            return;
        }
        $extended_interface_set = [];
        foreach ($class->getInterfaceFQSENList() as $interface_fqsen) {
            $extended_interface_set[\strtolower($interface_fqsen->__toString())] = $interface_fqsen;
        }
        foreach ($extended_types as $extended_type) {
            if (!$extended_type->isObjectWithKnownFQSEN()) {
                // e.g. `@extends class-string<T>`
                continue;
            }
            $interface_fqsen = FullyQualifiedClassName::fromType($extended_type);
            $extended_interface_fqsen = $extended_interface_set[\strtolower($interface_fqsen->__toString())] ?? null;
            if (!$extended_interface_fqsen) {
                $this->emitIssue(
                    Issue::CommentExtendsUnrelatedInterface,
                    $class->getFileRef()->getLineNumberStart(),
                    (string)$extended_type,
                    (string)$class->getFQSEN()
                );
                continue;
            }
            $class->setInterfaceType($extended_interface_fqsen, $extended_type);
        }
    }

    private function populateEnumClass(Clazz $class, Context $class_context, Node $node): void
    {
        $type_node = $node->children['type'] ?? null;
        $class_fqsen = $class->getFQSEN();
        $case_union_type = $class_fqsen->asType()->asRealUnionType();
        $case_field_types = [];
        foreach ($node->children['stmts']->children ?? [] as $case) {
            if ($case instanceof Node && $case->kind === ast\AST_ENUM_CASE) {
                // TODO: If individual enum cases get distinct types in the type system, replace this with that
                $case_field_types[] = $case_union_type;
            }
        }
        $case_count = count($case_field_types);
        if ($type_node) {
            $enum_type = UnionTypeVisitor::unionTypeFromNode(
                $this->code_base,
                $class_context,
                $type_node
            );
            $class->setEnumType($enum_type);

            $from_type = $case_count ? $case_union_type : NeverType::instance(false)->asRealUnionType();
            $value_parameter = new Parameter(
                $class_context,
                'value',
                $enum_type,
                0
            );
            // Note: The Method constructor will clone these parameters for us
            $from_parameters = [$value_parameter];
            $from_method = new Method(
                $class_context,
                'from',
                $from_type,
                ast\flags\MODIFIER_STATIC | ast\flags\MODIFIER_PUBLIC,
                FullyQualifiedMethodName::make($class->getFQSEN(), 'from'),
                $from_parameters
            );
            $from_method->setNumberOfRequiredParameters(1);
            $from_method->setRealParameterList($from_parameters);
            $from_method->setRealReturnType($from_type);
            $from_method->setPhanFlags(Flags::IS_PHP_INTERNAL | Flags::IS_SIDE_EFFECT_FREE);
            $class->addMethod($this->code_base, $from_method, None::instance());

            $try_from_type = $case_count ? $from_type->withIsNullable(true) : NullType::instance(false)->asRealUnionType();
            $try_from_method = new Method(
                $class_context,
                'tryFrom',
                $try_from_type->withIsNullable(true),
                ast\flags\MODIFIER_STATIC | ast\flags\MODIFIER_PUBLIC,
                FullyQualifiedMethodName::make($class->getFQSEN(), 'tryFrom'),
                $from_parameters
            );
            $try_from_method->setNumberOfRequiredParameters(1);
            $try_from_method->setRealParameterList($from_parameters);
            $try_from_method->setRealReturnType($try_from_type);
            $try_from_method->setPhanFlags(Flags::IS_PHP_INTERNAL | Flags::IS_SIDE_EFFECT_FREE);
            $class->addMethod($this->code_base, $try_from_method, None::instance());
        }
        $cases_type = ArrayShapeType::fromFieldTypes($case_field_types, false)->asRealUnionType();
        $cases_method = new Method(
            $class_context,
            'cases',
            $cases_type,
            ast\flags\MODIFIER_STATIC | ast\flags\MODIFIER_PUBLIC,
            FullyQualifiedMethodName::make($class->getFQSEN(), 'cases'),
            []
        );
        $cases_method->setRealReturnType($cases_type);
        $cases_method->setPhanFlags(Flags::IS_PHP_INTERNAL | Flags::IS_SIDE_EFFECT_FREE);
        $class->addMethod($this->code_base, $cases_method, None::instance());

        // @phan-suppress-next-line PhanThrowTypeAbsentForCall
        $base_enum_fqsen = FullyQualifiedClassName::fromFullyQualifiedString(
            $type_node ? '\BackedEnum' : '\UnitEnum'
        );
        $class->addInterfaceClassFQSEN($base_enum_fqsen, $node->lineno);
    }

    /**
     * Visit a node with kind `\ast\AST_USE_TRAIT`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     *
     * @throws UnanalyzableException if saw an invalid AST node (e.g. from polyfill)
     */
    public function visitUseTrait(Node $node): Context
    {
        // Bomb out if we're not in a class context
        $class = $this->getContextClass();

        // @phan-suppress-next-line PhanThrowTypeMismatchForCall should be impossible
        $trait_fqsen_list = (new ContextNode(
            $this->code_base,
            $this->context,
            $node->children['traits']
        ))->getTraitFQSENList();

        // Add each trait to the class
        foreach ($trait_fqsen_list as $trait_fqsen) {
            $class->addTraitFQSEN($trait_fqsen, $node->children['traits']->lineno ?? 0);
        }

        // `/** @use Repository<User> */` above the statement gives the template parameters of the trait,
        // like `@use` in the doc comment of the class (see attachDocCommentsOfTraitUses()).
        $doc_comment = self::$doc_comment_of_trait_use[$node] ?? '';
        if ($doc_comment !== '') {
            // (Only the `@use` annotations are read. Building the comment of a class from this text would do more:
            // it replaces the type aliases that the class declares, for example.)
            foreach ($this->usedTraitTypesOfDocComment($doc_comment) as $used_trait_type) {
                if (!$used_trait_type->isObjectWithKnownFQSEN()) {
                    continue;
                }
                $used_trait_fqsen = FullyQualifiedClassName::fromType($used_trait_type);
                // (Only for a trait of this statement)
                if (\in_array($used_trait_fqsen, $trait_fqsen_list, true)) {
                    $class->setTraitType($used_trait_fqsen, $used_trait_type);
                }
            }
        }

        // Get the adaptations for those traits
        // Pass in the corresponding FQSENs for those traits.
        $trait_adaptations_map = (new ContextNode(
            $this->code_base,
            $this->context,
            $node->children['adaptations']
        ))->getTraitAdaptationsMap($trait_fqsen_list);

        foreach ($trait_adaptations_map as $trait_adaptations) {
            $class->addTraitAdaptations($trait_adaptations);
        }

        return $this->context;
    }

    /** Matches `(at)use Trait<T>` and the forms with a prefix */
    private const USE_ANNOTATION_REGEX = '/@(?:phan-|phpstan-|psalm-|template-)?use\s/i';

    /** Matches such an annotation at the start of a line of a doc comment */
    private const USE_ANNOTATION_LINE_REGEX = '/(?:^|\n)[\s\/*]*@(?:phan-|phpstan-|psalm-|template-)?use\s/i';

    /**
     * @return list<Type> the types of the `(at)use` annotations of a doc comment above a `use Trait;` statement.
     * As in the doc comment of a class, `(at)phan-use` annotations are used instead of the others if there are any.
     */
    private function usedTraitTypesOfDocComment(string $doc_comment): array
    {
        if (!Config::getValue('generic_types_enabled') || !Config::getValue('read_type_annotations')) {
            return [];
        }
        // (`@use A<` and then `int>` on the next line)
        $doc_comment = Builder::withMultilineTypesJoined($doc_comment);
        // (As in the doc comment of a class, an annotation starts a line: not `Example: @use A<string>`)
        if (!\preg_match_all('/(?:^|\n)[\s\/*]*@(phan-|phpstan-|psalm-|template-)?use\s+(' . Type::type_regex . ')/i', $doc_comment, $matches, \PREG_SET_ORDER)) {
            return [];
        }
        $types = [];
        $phan_types = [];
        foreach ($matches as $match) {
            try {
                $type = Type::fromStringInContext($match[2], $this->context, Type::FROM_PHPDOC, $this->code_base);
            } catch (\Throwable) {
                // (Not a type that Phan can parse)
                continue;
            }
            if (\strtolower($match[1]) === 'phan-') {
                $phan_types[] = $type;
            } else {
                $types[] = $type;
            }
        }
        return $phan_types ?: $types;
    }

    /**
     * Finds the doc comment above each `use Trait;` statement of a class, and records it in the node of that statement.
     *
     * PHPStan and Psalm read the template parameters of a trait from a comment above the statement:
     *
     *     /** (at)use Repository<User> *\/
     *     use Repository;
     *
     * php-ast has no doc comment for the node of that statement. What it does with the comment is to give it
     * to the next method, property or constant that has no doc comment of its own, where it is not valid.
     * So the comment is taken from the tokens of the file, and removed from the member that got it.
     * (Only a file that has `(at)use` is tokenized.)
     */
    private function attachDocCommentsOfTraitUses(Node $class_node): void
    {
        $stmts = $class_node->children['stmts'] ?? null;
        if (!($stmts instanceof Node)) {
            return;
        }
        $class_name = $class_node->children['name'] ?? null;
        if (\is_string($class_name)) {
            // (With the namespace: `namespace X { class C {...} } namespace Y { class C {...} }` can be in one line)
            $class_key = \strtolower(\ltrim($this->context->getNamespace() . '\\' . $class_name, '\\'));
            $comments_of_line = null;
        } else {
            // An anonymous class is found by the line of its `class` keyword, and its number among the anonymous classes of that line.
            // (Not by a number among all anonymous classes of the file: the classes in the arguments of `new class(...) {...}`
            // come before the classes in its body in the file, and are visited after them.)
            // So every anonymous class of a file that has `(at)use` is counted, also one without trait uses.
            $comments_of_class = $this->docCommentsOfTraitUseTokens();
            if ($comments_of_class === []) {
                return;
            }
            $class_lineno = $class_node->lineno;
            $index = self::$anonymous_class_index[$class_lineno] ?? 0;
            if ($index >= (self::$anonymous_class_count[$class_lineno] ?? 0)) {
                // (The file is visited again)
                $index = 0;
            }
            self::$anonymous_class_index[$class_lineno] = $index + 1;
            $class_key = "\0" . $class_lineno . ':' . $index;
            $comments_of_line = $comments_of_class[$class_key] ?? [];
        }
        $comment_of_last_use = null;
        // The number of `use` statements of this class that were seen in a line so far
        $count_in_line = [];
        foreach ($stmts->children as $stmt) {
            if (!($stmt instanceof Node)) {
                continue;
            }
            if ($stmt->kind === ast\AST_USE_TRAIT) {
                $comments_of_line ??= $this->docCommentsOfTraitUseTokens()[$class_key] ?? [];
                if ($comments_of_line === []) {
                    return;
                }
                $lineno = $stmt->lineno;
                $index = $count_in_line[$lineno] ?? 0;
                $count_in_line[$lineno] = $index + 1;
                $doc_comment = $comments_of_line[$lineno][$index] ?? null;
                if ($doc_comment !== null) {
                    // (Not in the children of the node, which php-ast defines)
                    self::$doc_comment_of_trait_use ??= new \WeakMap();
                    self::$doc_comment_of_trait_use[$stmt] = $doc_comment;
                    $comment_of_last_use = $doc_comment;
                }
                continue;
            }
            if ($comment_of_last_use !== null) {
                self::removeDocComment($stmt, \preg_replace('/\s+/', '', $comment_of_last_use) ?? '', 2);
                $comment_of_last_use = null;
            }
        }
    }

    /** @var ?\WeakMap<Node,string> the doc comment above a `use Trait;` statement, for the node of the statement */
    private static $doc_comment_of_trait_use = null;

    /** @var ?\Phan\Library\FileCacheEntry the contents that $doc_comments_of_trait_use_tokens was computed for */
    private static $file_of_trait_use_tokens = null;

    /** @var array<string,array<int,list<?string>>> the result of docCommentsOfTraitUseTokens() for that file */
    private static $doc_comments_of_trait_use_tokens = [];

    /** @var array<int,int> the number of anonymous classes of that file, for the line of the `class` keyword */
    private static $anonymous_class_count = [];

    /** @var array<int,int> the number of anonymous classes of that file that were visited, for the line of the `class` keyword */
    private static $anonymous_class_index = [];

    /**
     * @return array<string,array<int,list<?string>>> for each class of the current file
     * (its name with the namespace, in lower case; for an anonymous class, a NUL byte, the line of its `class` keyword,
     * and its number among the anonymous classes of that line)
     * and each line with `use` tokens of trait uses of that class: for each of those tokens,
     * the doc comment with `(at)use` that comes right before it, or null.
     * Empty if the file has no `(at)use` annotation.
     */
    private function docCommentsOfTraitUseTokens(): array
    {
        try {
            $entry = FileCache::getOrReadEntry(Config::projectPath($this->context->getFile()));
        } catch (\Throwable) {
            return [];
        }
        // (The daemon and the language server have a new entry for new contents of a file)
        if (self::$file_of_trait_use_tokens === $entry) {
            return self::$doc_comments_of_trait_use_tokens;
        }
        self::$file_of_trait_use_tokens = $entry;
        self::$doc_comments_of_trait_use_tokens = [];
        self::$anonymous_class_count = [];
        self::$anonymous_class_index = [];
        $contents = $entry->getContents();
        if (!\preg_match(self::USE_ANNOTATION_REGEX, $contents)) {
            return [];
        }
        try {
            $tokens = \PhpToken::tokenize($contents);
        } catch (\Throwable) {
            return [];
        }
        $result = [];
        $doc_comment = null;
        $depth = 0;
        // The classes that are open: the brace depth of the body (a `use` at that depth is a trait use) and the name
        $class_body_depths = [];
        $class_names = [];
        // The classes of which the body has not started yet: the name, and the number of parentheses that were open at the keyword
        // (the body of `new class(function () {}) {...}` is the brace after its arguments, and an argument can be `new class {}`)
        $pending_class_names = [];
        $pending_paren_depths = [];
        $paren_depth = 0;
        $anonymous_class_count = [];
        $class_keyword_line = 0;
        $namespace = '';
        $is_after_namespace_keyword = false;
        $previous_id = 0;
        foreach ($tokens as $token) {
            $id = $token->id;
            if ($id === \T_WHITESPACE || $id === \T_COMMENT) {
                continue;
            }
            if ($id === \T_DOC_COMMENT) {
                $doc_comment = $token->text;
                continue;
            }
            $is_after_class_keyword = $pending_class_names && \end($pending_class_names) === '';
            if ($is_after_class_keyword && $id !== \T_STRING) {
                // An anonymous class has no name after the keyword.
                $index = $anonymous_class_count[$class_keyword_line] ?? 0;
                $anonymous_class_count[$class_keyword_line] = $index + 1;
                $pending_class_names[\count($pending_class_names) - 1] = "\0" . $class_keyword_line . ':' . $index;
            }
            if ($id === \T_USE) {
                if ($class_body_depths && \end($class_body_depths) === $depth) {
                    $result[(string)\end($class_names)][$token->line][] = $doc_comment !== null && \preg_match(self::USE_ANNOTATION_LINE_REGEX, $doc_comment) ? $doc_comment : null;
                }
            } elseif ($id === \T_CLASS || $id === \T_TRAIT || $id === \T_INTERFACE || $id === \T_ENUM) {
                // (Not `Foo::class`)
                if ($previous_id !== \T_DOUBLE_COLON) {
                    $pending_class_names[] = '';
                    $pending_paren_depths[] = $paren_depth;
                    $class_keyword_line = $token->line;
                }
            } elseif ($id === \T_NAMESPACE) {
                // (`namespace\foo()` is another token)
                $namespace = '';
                $is_after_namespace_keyword = true;
                $previous_id = $id;
                $doc_comment = null;
                continue;
            } elseif ($is_after_namespace_keyword && ($id === \T_STRING || $id === \T_NAME_QUALIFIED)) {
                $namespace = \strtolower($token->text) . '\\';
            } elseif ($id === \T_STRING && $is_after_class_keyword) {
                $pending_class_names[\count($pending_class_names) - 1] = $namespace . \strtolower($token->text);
            } elseif ($id === 40) {
                // `(`
                $paren_depth++;
            } elseif ($id === 41) {
                // `)`
                $paren_depth--;
            } elseif ($id === \T_CURLY_OPEN || $id === \T_DOLLAR_OPEN_CURLY_BRACES || $id === 123) {
                // A `{` of the code, or the start of an interpolation, which ends with a `}` token.
                // (The id of a token of one character is its character code. A `}` that is text of a string is not such a token.)
                $depth++;
                if ($pending_class_names && $id === 123 && $paren_depth === \end($pending_paren_depths)) {
                    $class_body_depths[] = $depth;
                    $class_names[] = \array_pop($pending_class_names);
                    \array_pop($pending_paren_depths);
                }
            } elseif ($id === 125) {
                // `}`
                if ($class_body_depths && \end($class_body_depths) === $depth) {
                    \array_pop($class_body_depths);
                    \array_pop($class_names);
                }
                $depth--;
            } elseif ($id === 59 && $pending_class_names && $paren_depth === \end($pending_paren_depths)) {
                // (`enum` or `class` as something else than a declaration)
                \array_pop($pending_class_names);
                \array_pop($pending_paren_depths);
            }
            // (A doc comment belongs to the token after it)
            $doc_comment = null;
            $previous_id = $id;
            $is_after_namespace_keyword = false;
        }
        self::$doc_comments_of_trait_use_tokens = $result;
        self::$anonymous_class_count = $anonymous_class_count;
        return $result;
    }

    /**
     * Removes the doc comment of $node, or of the elements of a property or constant declaration, if it is $comment_without_whitespace.
     */
    private static function removeDocComment(Node $node, string $comment_without_whitespace, int $depth): void
    {
        $doc_comment = $node->children['docComment'] ?? null;
        if (\is_string($doc_comment) && \preg_replace('/\s+/', '', $doc_comment) === $comment_without_whitespace) {
            // (Not an assignment of null: the readers use `?? ''`)
            unset($node->children['docComment']);
        }
        if ($depth > 0 && \in_array($node->kind, [ast\AST_PROP_GROUP, ast\AST_PROP_DECL, ast\AST_CLASS_CONST_GROUP, ast\AST_CLASS_CONST_DECL], true)) {
            foreach ($node->children as $child) {
                if ($child instanceof Node) {
                    self::removeDocComment($child, $comment_without_whitespace, $depth - 1);
                }
            }
        }
    }

    /**
     * Visit a node with kind `\ast\AST_METHOD`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitMethod(Node $node): Context
    {
        // Bomb out if we're not in a class context
        $class = $this->getContextClass();
        $context = $this->context;
        $code_base = $this->code_base;

        $method_name = (string)$node->children['name'];

        $method_fqsen = FullyQualifiedMethodName::make(
            $class->getFQSEN(),
            $method_name
        );

        // Hunt for an available alternate ID if necessary
        $alternate_id = 0;
        while ($code_base->hasMethodWithFQSEN($method_fqsen)) {
            $method_fqsen =
                $method_fqsen->withAlternateId(++$alternate_id);
        }

        $method = Method::fromNode(
            clone $context,
            $code_base,
            $node,
            $method_fqsen,
            $class
        );

        if ($context->isPHPInternal()) {
            // only for stubs
            foreach (FunctionFactory::functionListFromFunction($method) as $method_variant) {
                if (!($method_variant instanceof Method)) {
                    throw new AssertionError("Expected variants of Method to be Method");
                }
                $class->addMethod($code_base, $method_variant, None::instance());
                $this->handleCustomAnnotations($method_variant, $method_variant->getComment());
            }
        } else {
            $class->addMethod($code_base, $method, None::instance());
            $this->handleCustomAnnotations($method, $method->getComment());
            MagicMethodSignatureAnalyzer::analyzeMagicMethodSignature($code_base, $method, $node);
        }

        $this->emitOverrideAttributeCompatibility(
            $method->getAttributeList(),
            $node->lineno,
            $method->getRepresentationForIssue(),
            80300,
            '8.3+'
        );

        $method_name_lower = \strtolower($method_name);
        if ('__construct' === $method_name_lower) {
            $class->setIsParentConstructorCalled(false);

            // Handle constructor property promotion of __construct parameters
            foreach ($method->getParameterList() as $i => $parameter) {
                if ($parameter->getFlags() & Parameter::PARAM_MODIFIER_FLAGS) {
                    // @phan-suppress-next-line PhanTypeMismatchArgumentNullable kind is AST_PARAM
                    $this->addPromotedConstructorPropertyFromParam($class, $method, $parameter, $node->children['params']->children[$i]);
                }
            }
        } elseif ('__tostring' === $method_name_lower) {
            // Having a __toString method automatically adds the Stringable interface, #4476
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall should not happen, built in type
            $class->addAdditionalType(Type::fromFullyQualifiedString('\Stringable'));
        }


        // Create a new context with a new scope
        return $this->context->withScope($method->getInternalScope());
    }

    /**
     * Add an instance property from constructor property promotion
     * (`__construct(public int $param)`)
     *
     * This heavily duplicates parts of visitPropGroup
     */
    private function addPromotedConstructorPropertyFromParam(
        Clazz $class,
        Method $method,
        Parameter $parameter,
        Node $parameter_node
    ): void {
        $lineno = $parameter_node->lineno;
        $context = (clone $this->context)->withLineNumberStart($lineno);
        if ($parameter_node->flags & ast\flags\PARAM_VARIADIC) {
            $this->emitIssue(
                Issue::InvalidNode,
                $lineno,
                "Cannot declare variadic promoted property"
            );
            return;
        }
        // TODO: this should probably use FutureUnionType instead.
        $doc_comment = $parameter_node->children['docComment'] ?? '';
        $name = $parameter->getName();
        $method_comment = $method->getComment();
        $variable_comment = $method_comment ? ($method_comment->getParameterMap()[$name] ?? null) : null;
        $property_comment = Comment::fromStringInContext(
            $doc_comment,
            $this->code_base,
            $this->context,
            $lineno,
            Comment::ON_PROPERTY
        );
        $attributes = Attribute::fromNodeForAttributeList(
            $this->code_base,
            $this->context,
            $parameter_node->children['attributes']
        );

        $property_variable_comment = null;
        foreach ($property_comment->getVariableList() as $var_comment) {
            $var_name = $var_comment->getName();
            if ($var_name === '' || $var_name === '$' . $name || $var_name === $name) {
                $property_variable_comment = $var_comment;
                break;
            }
        }
        $parameter_union_type = $parameter->getUnionType();
        if ($property_variable_comment && !$property_variable_comment->getUnionType()->isEmpty()) {
            $variable_comment = $property_variable_comment;
            $parameter->setUnionType(
                $property_variable_comment->getUnionType()->withRealTypeSet($parameter_union_type->getRealTypeSet())
            );
            // An explicit phpdoc type of the parameter, like an (at)param (see ParameterTypesAnalyzer::inheritPHPDoc())
            $parameter->enablePhanFlagBits(Flags::HAS_PROMOTED_PROPERTY_PHPDOC_TYPE);
        } elseif ($variable_comment && !$variable_comment->getUnionType()->isEmpty()) {
            $parameter->setUnionType(
                $variable_comment->getUnionType()->withRealTypeSet($parameter_union_type->getRealTypeSet())
            );
        }

        $property = $this->addProperty(
            $class,
            $parameter->getName(),
            $parameter_node->children['default'],
            $parameter->getUnionType()->getRealUnionType(),
            $variable_comment,
            $lineno,
            $parameter_node->flags & (Parameter::PARAM_MODIFIER_FLAGS | ast\flags\MODIFIER_FINAL),
            $doc_comment,
            $property_comment,
            $attributes,
            true
        );
        if (!$property) {
            // Might be added via PHP doc comments, in which case we still want
            // to handle it
            $property = $this->getPHPDocPropertyDeclaredByClass($class, $parameter->getName());
        }
        if (!$property) {
            return;
        }
        $property->setAttributeList($parameter->getAttributeList());
        // Ensure the IS_PROMOTED_PROPERTY flag is set even when merging with an existing @property PHPDoc
        $property->setPhanFlags($property->getPhanFlags() | Flags::IS_PROMOTED_PROPERTY);
        // Get a comment on the property declaration
        $property->setHasWriteReference(); // Assigned from within constructor
        $property->addReference($context); // Assigned from within constructor
        if ($class->isImmutable()) {
            if (!$property->isStatic() && !$property->isWriteOnly()) {
                $property->setIsReadOnly(true);
            }
        }
        $default_node = $parameter_node->children['default'];
        if ($default_node instanceof Node) {
            $parameter->setDefaultValueFutureType(new FutureUnionType(
                $this->code_base,
                new ElementContext($property),
                $default_node
            ));
        }
        $this->handlePropertyCustomAnnotations($class, $property, $property_comment);
        $hooks_node = $parameter_node->children['hooks'] ?? null;
        if ($hooks_node instanceof Node) {
            $this->parsePropertyHooks($property, $hooks_node);
        }
    }

    /**
     * Visit a node with kind `\ast\AST_PROP_GROUP`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitPropGroup(Node $node): Context
    {
        // Bomb out if we're not in a class context
        ['attributes' => $attributes_node, 'props' => $props_node, 'type' => $type_node] = $node->children;
        if (!$props_node instanceof Node) {
            throw new AssertionError('Expected list of properties to be a node');
        }
        if ($type_node) {
            try {
                // Normalize to normalize php8 union types such as int|false|null to ?int|?false
                $real_union_type = (new UnionTypeVisitor($this->code_base, $this->context))->fromTypeInSignature($type_node)->asNormalizedTypes();
            } catch (IssueException $e) {
                Issue::maybeEmitInstance($this->code_base, $this->context, $e->getIssueInstance());
                $real_union_type = UnionType::empty();
            }
        } else {
            $real_union_type = UnionType::empty();
        }

        $class = $this->getContextClass();
        $doc_comment = '';
        $first_child_node = $props_node->children[0] ?? null;
        if ($first_child_node instanceof Node) {
            $doc_comment = $first_child_node->children['docComment'] ?? '';
        }
        // Get a comment on the property declaration
        $comment = Comment::fromStringInContext(
            $doc_comment,
            $this->code_base,
            $this->context,
            $props_node->lineno ?? 0,
            Comment::ON_PROPERTY
        );
        $attributes = Attribute::fromNodeForAttributeList(
            $this->code_base,
            $this->context,
            $attributes_node
        );

        foreach ($props_node->children as $i => $child_node) {
            // Ignore children which are not property elements
            if (!($child_node instanceof Node)
                || $child_node->kind !== \ast\AST_PROP_ELEM
            ) {
                continue;
            }
            $variable = $comment->getVariableList()[$i] ?? null;
            $default_node = $child_node->children['default'];
            $property_name = $child_node->children['name'];
            if (!\is_string($property_name)) {
                throw new AssertionError(
                    'Property name must be a string. '
                    . 'Got '
                    . \print_r($property_name, true)
                    . ' at '
                    . (clone $this->context)->withLineNumberStart($child_node->lineno)
                );
            }
            $hooks_node = $child_node->children['hooks'] ?? null;
            $property = $this->addProperty(
                $class,
                $property_name,
                $default_node,
                $real_union_type,
                $variable,
                $child_node->lineno,
                $node->flags,
                $doc_comment,
                $comment,
                $attributes,
                false
            );
            if (!$property) {
                // The doc comment of the class declared the property with (at)property, which takes precedence:
                // the custom annotations of this declaration are recorded for that property.
                // (Not for a second declaration of the same property, which is PhanRedefineProperty.)
                $phpdoc_property = $this->getPHPDocPropertyDeclaredByClass($class, $property_name);
                if ($phpdoc_property) {
                    $this->handlePropertyCustomAnnotations($class, $phpdoc_property, $comment);
                }
                continue;
            }
            // Parse property hooks (PHP 8.4+)
            if ($hooks_node instanceof Node) {
                $this->parsePropertyHooks($property, $hooks_node);
            }
            // A comment shared by several properties (`public $a, $b;`) is handled for each of them.
            $this->handlePropertyCustomAnnotations($class, $property, $comment);
        }

        return $this->context;
    }

    /**
     * Returns the property $property_name that the doc comment of $class declared with (at)property, if there is one.
     * addProperty() returns null for a declaration of such a property in the class: the property from the doc comment
     * takes precedence.
     */
    private function getPHPDocPropertyDeclaredByClass(Clazz $class, string $property_name): ?Property
    {
        $property_fqsen = FullyQualifiedPropertyName::make(
            $class->getFQSEN(),
            $property_name
        );
        if (!$this->code_base->hasPropertyWithFQSEN($property_fqsen)) {
            return null;
        }
        $property = $this->code_base->getPropertyByFQSEN($property_fqsen);
        if ($property->getDefiningFQSEN() !== $property_fqsen || !$property->isFromPHPDoc()) {
            return null;
        }
        return $property;
    }

    /**
     * Calls the plugins that declared the annotations of $comment (CustomAnnotationCapability), once $element
     * (the element that $comment belongs to) has been added to the code base.
     */
    private function handleCustomAnnotations(AddressableElementInterface $element, ?Comment $comment): void
    {
        if ($comment && $comment->getCustomAnnotations()) {
            ConfigPluginSet::instance()->handleCustomAnnotations($this->code_base, $element, $comment);
        }
    }

    /**
     * Records the annotations that plugins declared in the doc comment of $property in $class, which declares it,
     * and calls the plugins (CustomAnnotationCapability).
     */
    private function handlePropertyCustomAnnotations(Clazz $class, Property $property, Comment $comment): void
    {
        $custom_annotations = $comment->getCustomAnnotations();
        if ($custom_annotations) {
            if ($property->isFromPHPDoc()) {
                // $comment belongs to a declaration of a property that the doc comment of the class declared with
                // (at)property, which takes precedence: addProperty() did not give the suppressions of $comment to it.
                // Add them, so that they apply to the issues that the plugins emit for the property.
                $suppress_issue_set = $comment->getSuppressIssueSet();
                if ($suppress_issue_set) {
                    $property->setSuppressIssueSet($property->getSuppressIssueList() + $suppress_issue_set);
                }
            }
            $class->setCustomAnnotationsOfProperty($property->getName(), $custom_annotations);
            ConfigPluginSet::instance()->handleCustomAnnotations($this->code_base, $property, $comment);
        }
    }

    /**
     * Emit compatibility warning if #[Override] is used but the target PHP version does not support it.
     *
     * @param list<Attribute> $attributes
     */
    private function emitOverrideAttributeCompatibility(array $attributes, int $lineno, string $element_name, int $minimum_version_id, string $version_label): void
    {
        if (Config::get_closest_target_php_version_id() >= $minimum_version_id) {
            return;
        }
        foreach ($attributes as $attribute) {
            if ($attribute->getFQSEN()->__toString() === '\\Override') {
                $this->emitIssue(
                    Issue::CompatibleOverrideAttribute,
                    $lineno,
                    $element_name,
                    $version_label
                );
                break;
            }
        }
    }

    /**
     * Parse property hooks (PHP 8.4+) and attach them to the property
     *
     * @param Property $property The property to attach hooks to
     * @param Node $hooks_node The AST_STMT_LIST containing property hooks
     */
    private function parsePropertyHooks(Property $property, Node $hooks_node): void
    {
        if ($hooks_node->kind !== \ast\AST_STMT_LIST) {
            return;
        }

        // A property is backed if a hook uses `$this->name`, or is declared without a body or as `set => expr`.
        // Otherwise it is virtual, and cannot have a default value.
        $is_backed = false;
        foreach ($hooks_node->children as $hook_node) {
            if ($hook_node instanceof Node && $hook_node->kind === \ast\AST_PROPERTY_HOOK && self::isHookUsingBackingValue($hook_node, $property->getName())) {
                $is_backed = true;
                break;
            }
        }
        $property->setIsVirtual(!$is_backed);
        // PropertyHookAnalyzer checks if a virtual property has a default: that is allowed if a parent class has a backed property.
        $class = $this->context->getClassInScope($this->code_base);
        $is_abstract_property = ($property->getFlags() & \ast\flags\MODIFIER_ABSTRACT) !== 0 || $class->isInterface();

        // Check for readonly property with set hook
        if ($property->isReadOnly()) {
            foreach ($hooks_node->children as $hook_node) {
                if ($hook_node instanceof Node
                    && $hook_node->kind === \ast\AST_PROPERTY_HOOK
                    && $hook_node->children['name'] === 'set'
                ) {
                    $this->emitIssue(
                        Issue::ReadonlyPropertyHasSetHook,
                        $hook_node->lineno,
                        $property->asPropertyFQSENString()
                    );
                }
            }
        }

        foreach ($hooks_node->children as $hook_node) {
            if (!($hook_node instanceof Node) || $hook_node->kind !== \ast\AST_PROPERTY_HOOK) {
                continue;
            }

            $hook_name = $hook_node->children['name'];
            if (!\is_string($hook_name) || !in_array($hook_name, ['get', 'set'], true)) {
                continue;
            }

            // Extract hook parameters (typically only 'set' has params)
            $params_node = $hook_node->children['params'];
            $parameter_list = [];
            if ($params_node instanceof Node) {
                $parameter_list = Parameter::listFromNode(
                    $this->context,
                    $this->code_base,
                    $params_node
                );
            }

            // Extract hook body (can be short-form `get => expr` or full `get { stmts }`)
            $stmts_node = $hook_node->children['stmts'];
            $body_node = $stmts_node instanceof Node ? $stmts_node : null;

            // Create PropertyHook object
            $hook = new PropertyHook(
                $hook_name,
                $property->getFQSEN(),
                $parameter_list,
                $body_node,
                $hook_node->flags,
                (clone $this->context)->withLineNumberStart($hook_node->lineno)
            );

            $hook->setAttributeList(Attribute::fromNodeForAttributeList(
                $this->code_base,
                $this->context,
                $hook_node->children['attributes'] ?? null
            ));
            if (!$body_node && !$is_abstract_property && (Config::getValue('disable_suppression') || !$property->checkHasSuppressIssueAndIncrementCount(Issue::InvalidNode))) {
                $this->emitIssue(
                    Issue::InvalidNode,
                    $hook_node->lineno,
                    "Non-abstract property hook {$property->asPropertyFQSENString()}::$hook_name must have a body"
                );
            }

            // Attach hook to property
            if ($hook_name === 'get') {
                $property->setGetHook($hook);
            } else {
                // The type of its parameter is checked in PropertyHookAnalyzer, when all classes are known.
                $property->setSetHook($hook);
            }
        }
    }

    /**
     * @param Node $hook_node a node of kind ast\AST_PROPERTY_HOOK
     * @return bool whether the hook makes the property $name a backed property:
     * it has no body, is of the form `set => expr`, or uses `$this->name` outside of closures.
     */
    private static function isHookUsingBackingValue(Node $hook_node, string $name): bool
    {
        $stmts_node = $hook_node->children['stmts'];
        if (!($stmts_node instanceof Node)) {
            return true;
        }
        if ($stmts_node->kind === \ast\AST_PROPERTY_HOOK_SHORT_BODY && $hook_node->children['name'] === 'set') {
            return true;
        }
        return self::containsThisProperty($stmts_node, $name);
    }

    private static function containsThisProperty(Node $node, string $name): bool
    {
        switch ($node->kind) {
            case \ast\AST_PROP:
            case \ast\AST_NULLSAFE_PROP:
                $expr = $node->children['expr'];
                if ($node->children['prop'] === $name && $expr instanceof Node && $expr->kind === \ast\AST_VAR && $expr->children['name'] === 'this') {
                    return true;
                }
                break;
            case \ast\AST_CLOSURE:
            case \ast\AST_ARROW_FUNC:
            case \ast\AST_CLASS:
            case \ast\AST_FUNC_DECL:
                return false;
        }
        foreach ($node->children as $child_node) {
            if ($child_node instanceof Node && self::containsThisProperty($child_node, $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if $union_type refers to any class (including in generics, array shapes, closures, etc.)
     */
    private static function referencesClasses(UnionType $union_type): bool
    {
        foreach ($union_type->getReferencedClasses() as $_) {
            return true;
        }
        return false;
    }

    /**
     * @param Node|string|float|int|null $default_node
     * @param list<Attribute> $attributes
     */
    private function addProperty(Clazz $class, string $property_name, Node|float|int|null|string $default_node, UnionType $real_union_type, ?Comment\Parameter $variable, int $lineno, int $flags, ?string $doc_comment, Comment $property_comment, array $attributes, bool $from_parameter): ?Property
    {
        if ($class->getFlags() & ast\flags\CLASS_READONLY) {
            $flags |= ast\flags\MODIFIER_READONLY;
        }
        if ($flags & ast\flags\MODIFIER_READONLY) {
            if ($real_union_type->isEmpty()) {
                $this->emitIssue(
                    Issue::ReadonlyPropertyMissingType,
                    $lineno,
                    $property_name
                );
            }
        }
        $variable_has_literals = $variable && $variable->getUnionType()->hasLiterals();

        // If something goes wrong will getting the type of
        // a property, we'll store it as a future union
        // type and try to figure it out later
        $future_union_type_node = null;

        $context_for_property = (clone $this->context)->withLineNumberStart($lineno);
        $real_type_set = $real_union_type->getTypeSet();

        if ($default_node === null) {
            // This is a declaration such as `public $x;` with no $default_node
            // (we don't assume the property is always null, to reduce false positives)
            // We don't need to compare this to the real union type
            $union_type = $real_union_type;
            $default_type = NullType::instance(false)->asRealUnionType();
        } else {
            if ($default_node instanceof Node) {
                $this->checkNodeIsConstExprOrWarn(
                    $default_node,
                    $from_parameter ? self::CONSTANT_EXPRESSION_IN_PARAMETER : self::CONSTANT_EXPRESSION_IN_PROPERTY
                );
                $union_type = $this->resolveDefaultPropertyNode($default_node);
                if (!$union_type) {
                    // We'll type check this union type against the real union type when the future union type is resolved
                    $future_union_type_node = $default_node;
                    $union_type = UnionType::empty();
                }
            } else {
                // Get the type of the default (not a literal)
                // The literal value needs to be known to warn about incompatible composition of traits
                $union_type = Type::fromObject($default_node)->asPHPDocUnionType();
            }
            $default_type = $union_type;
            // Erase the corresponding real type set to avoid false positives such as `$x->prop['field'] === null` is redundant/impossible.
            $union_type = $union_type->asNonLiteralType()->eraseRealTypeSetRecursively();
            if ($real_union_type->isEmpty()) {
                if ($union_type->isType(NullType::instance(false))) {
                    $union_type = UnionType::empty();
                }
            } else {
                if (!$union_type->canCastToUnionType($real_union_type, $this->code_base)) {
                    $this->emitIssue(
                        Issue::TypeMismatchPropertyDefaultReal,
                        $lineno,
                        $real_union_type,
                        $property_name,
                        ASTReverter::toShortString($default_node),
                        $union_type
                    );
                    $union_type = $real_union_type;
                } else {
                    $original_union_type = $union_type;
                    foreach ($real_union_type->getTypeSet() as $type) {
                        if (!$type->asPHPDocUnionType()->isStrictSubtypeOf($this->code_base, $original_union_type)) {
                            $union_type = $union_type->withType($type);
                        }
                    }
                }
                $union_type = $union_type->withRealTypeSet($real_union_type->getTypeSet())->asNormalizedTypes();
            }
        }

        $property_fqsen = FullyQualifiedPropertyName::make(
            $class->getFQSEN(),
            $property_name
        );
        if ($this->code_base->hasPropertyWithFQSEN($property_fqsen)) {
            $old_property = $this->code_base->getPropertyByFQSEN($property_fqsen);
            if ($old_property->getDefiningFQSEN() === $property_fqsen
                && !($old_property->isMagicPropertyFromClassDocComment()
                    && ($flags & (ast\flags\MODIFIER_PRIVATE | ast\flags\MODIFIER_PROTECTED | ast\flags\MODIFIER_STATIC)))
            ) {
                // Note: PHPDoc properties are parsed by Phan before real properties, so they take precedence (e.g. they are more visible)
                // PhanRedefineMagicProperty is a separate check.
                // (A real private or protected instance property takes precedence over the magic property within the scopes
                // where it is accessible, and the magic property is kept for the other scopes: see Clazz::addProperty().
                // Likewise, a real static property is used for static accesses, and the magic property for instance accesses.)
                if ($old_property->isFromPHPDoc()) {
                    // The annotation hides this real (public instance) declaration, which may e.g. add a set hook.
                    $old_property->setHidesRealDeclaration();
                    return null;
                }
                $this->emitIssue(
                    Issue::RedefineProperty,
                    $lineno,
                    $property_name,
                    $this->context->getFile(),
                    $lineno,
                    $this->context->getFile(),
                    $old_property->getContext()->getLineNumberStart()
                );
                return null;
            }
        }

        $property = new Property(
            $context_for_property,
            $property_name,
            $union_type,
            $flags,
            $property_fqsen,
            $real_union_type
        );
        $property->setAttributeList($attributes);
        $this->emitOverrideAttributeCompatibility(
            $attributes,
            $lineno,
            $property->getRepresentationForIssue(),
            80500,
            '8.5+'
        );
        if ($variable) {
            $property->setPHPDocUnionType($variable->getUnionType());
        } else {
            $property->setPHPDocUnionType($real_union_type);
        }
        $property->setDefaultType($default_type);

        $phan_flags = $property_comment->getPhanFlagsForProperty();
        if ($flags & ast\flags\MODIFIER_READONLY) {
            $phan_flags |= Flags::IS_READ_ONLY;
        }
        if ($from_parameter) {
            $phan_flags |= Flags::IS_PROMOTED_PROPERTY;
        }
        // Check for #[Override] attribute (PHP 8.5+) in addition to @override PHPDoc
        if ($property->hasOverrideAttribute()) {
            $phan_flags |= Flags::IS_OVERRIDE_INTENDED;
        }
        $property->setPhanFlags($phan_flags);
        if ($default_node !== null && !$from_parameter) {
            $property->setHasDefaultValue(true);
            if (($flags & ast\flags\MODIFIER_READONLY) && Config::get_closest_minimum_target_php_version_id() < 80600) {
                $this->emitIssue(
                    Issue::CompatibleReadonlyPropertyDefault,
                    $lineno,
                    $property->getRepresentationForIssue()
                );
            }
        }
        $property->setDocComment($doc_comment);

        // Add the property to the class
        $class->addProperty($this->code_base, $property, None::instance());

        $property->setSuppressIssueSet($property_comment->getSuppressIssueSet());

        if ($future_union_type_node instanceof Node) {
            $future_union_type = new FutureUnionType(
                $this->code_base,
                new ElementContext($property),
                //new ElementContext($property),
                $future_union_type_node
            );
        } else {
            $future_union_type = null;
        }
        // Look for any @var declarations
        if ($variable) {
            $original_union_type = $union_type;
            // We try to avoid resolving $future_union_type except when necessary,
            // to avoid issues such as https://github.com/phan/phan/issues/311 and many more.
            if ($future_union_type) {
                try {
                    $original_union_type = $future_union_type->get()->eraseRealTypeSetRecursively();
                    if (!$variable_has_literals) {
                        $original_union_type = $original_union_type->asNonLiteralType();
                    }
                    // We successfully resolved the union type. We no longer need $future_union_type
                    $future_union_type = null;
                } catch (IssueException) {
                    // Do nothing
                }
                if ($future_union_type === null) {
                    if ($original_union_type->isType(ArrayShapeType::empty())) {
                        $union_type = ArrayType::instance(false)->asPHPDocUnionType();
                    } elseif ($original_union_type->isType(NullType::instance(false))) {
                        $union_type = UnionType::empty();
                    } else {
                        $union_type = $original_union_type;
                    }
                    // Replace the empty union type with the resolved union type.
                    $property->setUnionType($union_type->withRealTypeSet($real_type_set));
                }
            }

            if ($default_node !== null &&
                !$original_union_type->isType(NullType::instance(false)) &&
                !$variable->getUnionType()->canCastToUnionType($original_union_type, $this->code_base) &&
                !$original_union_type->canCastToUnionType($variable->getUnionType(), $this->code_base)
            ) {
                if (self::referencesClasses($original_union_type) || self::referencesClasses($variable->getUnionType())) {
                    // During the parse phase, classes referenced by either type (and their parents, interfaces
                    // and __invoke methods) may not have been parsed yet, so the failed check is repeated by
                    // PropertyTypesAnalyzer once all classes are known (issue #5578).
                    $property->setPendingDefaultTypeCheck(
                        $variable->getUnionType(),
                        $original_union_type,
                        ASTReverter::toShortString($default_node),
                        $lineno
                    );
                } elseif (!$property->checkHasSuppressIssueAndIncrementCount(Issue::TypeMismatchPropertyDefault)) {
                    $this->emitIssue(
                        Issue::TypeMismatchPropertyDefault,
                        $lineno,
                        (string)$variable->getUnionType(),
                        $property->getName(),
                        ASTReverter::toShortString($default_node),
                        (string)$original_union_type
                    );
                }
            }

            $original_property_type = $property->getUnionType();
            $original_variable_type = $variable->getUnionType();
            $variable_type = $original_variable_type->withStaticResolvedInContext($this->context);
            if ($variable_type !== $original_variable_type) {
                // Instance properties with (at)var static will have the same type as the class they're in
                // TODO: Support `static[]` as well when inheriting
                if ($property->isStatic()) {
                    $this->emitIssue(
                        Issue::StaticPropIsStaticType,
                        $variable->getLineno(),
                        $property->getRepresentationForIssue(),
                        $original_variable_type,
                        $variable_type
                    );
                } else {
                    $property->setHasStaticInUnionType(true);
                }
            }
            if ($variable_type->hasGenericArray() && !$original_property_type->hasTypeMatchingCallback(static function (Type $type): bool {
                return \get_class($type) !== ArrayType::class;
            })) {
                // Don't convert `/** @var T[] */ public $x = []` to union type `T[]|array`
                $property->setUnionType($variable_type->withRealTypeSet($real_type_set));
            } elseif ($variable_type->isEmpty()) {
                $property->setUnionType($original_property_type->withRealTypeSet($real_type_set));
            } else {
                // Set the declared type to the doc-comment type and add
                // |null if the default value is null.
                // Drop declared types (derived from the native type) that the doc-comment type
                // already describes more precisely, e.g. `/** @var Box<A> */ private Box $b;`
                // should be `Box<A>`, not `Box|Box<A>` (which would lose the template parameter
                // when resolving method calls on $b). The real type set is unaffected by this,
                // it is always overwritten below with $real_type_set.
                $merged = $variable_type;
                $doc_type_set = $variable_type->getTypeSet();
                $doc_contains_nullable = $variable_type->containsNullable();
                $lost_nullable = false;
                foreach ($original_property_type->getTypeSet() as $type) {
                    $is_redundant = false;
                    foreach ($doc_type_set as $doc_type) {
                        if ($doc_type->isSubtypeOf($type, $this->code_base)) {
                            $is_redundant = true;
                            break;
                        }
                    }
                    if ($is_redundant) {
                        // Don't let dropping this type silently drop nullability that the
                        // doc-comment type doesn't otherwise account for,
                        // e.g. `/** @var Box<A> */ private ?Box $b = null;` should stay nullable.
                        // Only an explicitly nullable native type (`?Box`) counts: `mixed` includes null
                        // but says nothing about the property, so `/** @var int */ public mixed $x;`
                        // is `int`, like `/** @var int */ public $x;`, not `?int`.
                        if ($type->isNullableLabeled() && !$doc_contains_nullable) {
                            $lost_nullable = true;
                        }
                    } else {
                        $merged = $merged->withType($type);
                    }
                }
                if ($lost_nullable && !$merged->containsNullable()) {
                    $merged = $merged->withIsNullable(true);
                }
                $property->setUnionType($merged->withRealTypeSet($real_type_set));
            }
        }

        // Wait until after we've added the (at)var type
        // before setting the future so that calling
        // $property->getUnionType() doesn't force the
        // future to be reified.
        if ($future_union_type instanceof FutureUnionType) {
            $property->setFutureUnionType($future_union_type);
        }
        if ($class->isImmutable()) {
            if (!$property->isStatic() && !$property->isWriteOnly()) {
                $property->setIsReadOnly(true);
            }
        }
        return $property;
    }

    /**
     * Resolve the union type of a property's default node.
     * This is being done to resolve the most common cases - e.g. `null`, `false`, and `true`
     */
    private function resolveDefaultPropertyNode(Node $node): ?UnionType
    {
        if ($node->kind === ast\AST_CONST) {
            try {
                return (new ContextNode(
                    $this->code_base,
                    $this->context,
                    $node
                ))->getConst()->getUnionType()->eraseRealTypeSetRecursively();
            } catch (IssueException) {
                // ignore
            }
        }
        return null;
    }

    /**
     * Visit a node with kind `\ast\AST_CLASS_CONST_GROUP`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     *
     */
    public function visitClassConstGroup(Node $node): Context
    {
        $class = $this->getContextClass();
        $attributes = Attribute::fromNodeForAttributeList(
            $this->code_base,
            $this->context,
            $node->children['attributes']
        );
        if ($node->flags & (ast\flags\MODIFIER_STATIC | ast\flags\MODIFIER_ABSTRACT)) {
            $this->emitIssue(
                Issue::InvalidNode,
                $node->lineno,
                "Invalid modifiers for class constant group"
            );
        }

        // Extract declared type for typed class constants (PHP 8.3+)
        $type_node = $node->children['type'] ?? null;
        if ($type_node) {
            try {
                // Parse the declared type and normalize union types
                $real_union_type = (new UnionTypeVisitor($this->code_base, $this->context))
                    ->fromTypeInSignature($type_node)
                    ->asNormalizedTypes();
            } catch (IssueException $e) {
                Issue::maybeEmitInstance($this->code_base, $this->context, $e->getIssueInstance());
                $real_union_type = UnionType::empty();
            }
        } else {
            $real_union_type = UnionType::empty();
        }
        // Used by Clazz::areConstantsCompatible(). In a class or an interface, the union type has `self` replaced by the class or interface.
        $has_self_in_declared_type = $type_node instanceof Node && self::typeNodeContainsSelf($type_node);

        foreach ($node->children['const']->children ?? [] as $child_node) {
            if (!$child_node instanceof Node) {
                throw new AssertionError('expected class const element to be a Node');
            }
            $name = $child_node->children['name'];
            if (!\is_string($name)) {
                throw new AssertionError('expected class const name to be a string');
            }
            $this->warnAboutNameReservedInFutureVersion($name, ['namespace'], 'a class constant', $child_node->lineno);

            $fqsen = FullyQualifiedClassConstantName::make(
                $class->getFQSEN(),
                $name
            );
            // Don't warn about typed constants in internal PHP classes - these work fine across PHP versions
            // even though PHP 8.4's reflection may show them as typed
            if (!$real_union_type->isEmpty() && Config::get_closest_target_php_version_id() < 80300 && !$class->isPHPInternal()) {
                $this->emitIssue(
                    Issue::CompatibleTypedClassConstant,
                    $child_node->lineno,
                    (string)$fqsen
                );
            }
            if ($this->code_base->hasClassConstantWithFQSEN($fqsen)) {
                $old_constant = $this->code_base->getClassConstantByFQSEN($fqsen);
                if ($old_constant->getDefiningFQSEN() === $fqsen) {
                    $this->emitIssue(
                        Issue::RedefineClassConstant,
                        $child_node->lineno,
                        $name,
                        $this->context->getFile(),
                        $child_node->lineno,
                        $this->context->getFile(),
                        $old_constant->getContext()->getLineNumberStart()
                    );
                    continue;
                }
            }

            // Get a comment on the declaration
            $doc_comment = $child_node->children['docComment'] ?? '';
            $comment = Comment::fromStringInContext(
                $doc_comment,
                $this->code_base,
                $this->context,
                $child_node->lineno,
                Comment::ON_CONST
            );

            $line_number_start = $child_node->lineno;
            $flags = $node->flags;

            $constant = new ClassConstant(
                $this->context
                    ->withLineNumberStart($line_number_start)
                    ->withLineNumberEnd($child_node->endLineno ?? $line_number_start),
                $name,
                UnionType::empty(),
                $flags,
                $fqsen
            );
            $constant->setHasDeclaredType(!$real_union_type->isEmpty());
            $constant->setHasSelfInDeclaredType($has_self_in_declared_type);

            $constant->setDocComment($doc_comment);
            $constant->setAttributeList($attributes);

            $this->handleClassConstantComment($constant, $comment);

            $value_node = $child_node->children['value'];

            // Infer type from value for PHPDoc union type (backward compatibility)
            if ($value_node instanceof Node) {
                if ($this->checkNodeIsConstExprOrWarn($value_node, self::CONSTANT_EXPRESSION_IN_CLASS_CONSTANT)) {
                    // TODO: Avoid using this when it only contains literals (nothing depending on the CodeBase),
                    $future_type = new FutureUnionType(
                        $this->code_base,
                        new ElementContext($constant),
                        $value_node
                    );
                    $constant->setFutureUnionType($future_type);
                    // If there's a declared type, we'll set the real type after FutureUnionType resolves
                    // For now, store the real_union_type in a way that can be used later
                    if (!$real_union_type->isEmpty()) {
                        // Set an initial union type with the real type set
                        $constant->setUnionType(UnionType::empty()->withRealTypeSet($real_union_type->getTypeSet()));
                    }
                } else {
                    if (!$real_union_type->isEmpty()) {
                        $constant->setUnionType(MixedType::instance(false)->asPHPDocUnionType()->withRealTypeSet($real_union_type->getTypeSet()));
                    } else {
                        $constant->setUnionType(MixedType::instance(false)->asPHPDocUnionType());
                    }
                }
            } else {
                // This is a literal scalar value.
                // Assume that this is the only definition of the class constant and that it's not a stub for something that depends on configuration.
                //
                // TODO: What about internal stubs (isPHPInternal()) - if Phan would treat those like being from phpdoc,
                // it should do the same for FutureUnionType
                if ($real_union_type->isEmpty()) {
                    // No declared type - infer from value as real type (preserves literal types for narrowing)
                    $constant->setUnionType(Type::fromObject($value_node)->asRealUnionType());
                } else {
                    // Has declared type - use it as real type, value type as PHPDoc type
                    $inferred_type = Type::fromObject($value_node)->asPHPDocUnionType();
                    $constant->setUnionType($inferred_type->withRealTypeSet($real_union_type->getTypeSet()));
                }
            }
            $constant->setNodeForValue($value_node);

            $class->addConstant($this->code_base, $constant);
            $this->handleCustomAnnotations($constant, $comment);
        }

        return $this->context;
    }

    /**
     * Returns true if the name `self` appears in $node, the node of a declared type.
     */
    private static function typeNodeContainsSelf(Node $node): bool
    {
        if ($node->kind === ast\AST_NAME) {
            $name = $node->children['name'];
            return \is_string($name) && \strcasecmp($name, 'self') === 0;
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node && self::typeNodeContainsSelf($child)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Visit a node with kind `\ast\AST_ENUM_CASE`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitEnumCase(Node $node): Context
    {
        $class = $this->getContextClass();
        $attributes = Attribute::fromNodeForAttributeList(
            $this->code_base,
            $this->context,
            $node->children['attributes']
        );

        $name = $node->children['name'];
        if (!\is_string($name)) {
            throw new AssertionError('expected enum case name to be a string');
        }
        $fqsen = FullyQualifiedClassConstantName::make($class->getFQSEN(), $name);
        $lineno = $node->lineno;
        $this->warnAboutNameReservedInFutureVersion($name, ['namespace'], 'an enum case', $lineno);

        if (!$class->isEnum()) {
            $this->emitIssue(Issue::InvalidNode, $lineno, 'Cannot declare an enum case statement in a non-enum');
            return $this->context;
        }

        if ($this->code_base->hasClassConstantWithFQSEN($fqsen)) {
            $old_constant = $this->code_base->getClassConstantByFQSEN($fqsen);
            if ($old_constant->getDefiningFQSEN() === $fqsen) {
                $this->emitIssue(
                    Issue::RedefineClassConstant,
                    $lineno,
                    $name,
                    $this->context->getFile(),
                    $lineno,
                    $this->context->getFile(),
                    $old_constant->getContext()->getLineNumberStart()
                );
                return $this->context;
            }
        }

        // Get a comment on the declaration
        $doc_comment = $node->children['docComment'] ?? '';
        $comment = Comment::fromStringInContext(
            $doc_comment,
            $this->code_base,
            $this->context,
            $lineno,
            Comment::ON_CONST
        );

        $constant = new EnumCase(
            $this->context
                ->withLineNumberStart($lineno)
                ->withLineNumberEnd($node->endLineno ?? $lineno),
            $name,
            UnionType::empty(),
            $node->flags,
            $fqsen
        );

        $constant->setDocComment($doc_comment);
        $constant->setAttributeList($attributes);

        $this->handleClassConstantComment($constant, $comment);

        $value_node = $node->children['expr'];
        if ($value_node instanceof Node) {
            // NOTE: In php itself, the same types of operations are allowed as other constant expressions (i.e. isConstExpr is the correct check).
            //
            // However, const expressions for enum cases are evaluated when compiling an enum,
            // including looking up global constants and class constants,
            // and if that can't be evaluated then it's a fatal compile error.
            $this->checkNodeIsConstExprOrWarn($value_node, self::CONSTANT_EXPRESSION_IN_CLASS_CONSTANT);
        }
        $constant->setUnionType($class->getFQSEN()->asType()->asRealUnionType());
        $constant->setNodeForValue($value_node);
        $constant->setHasDeclaredType(true);

        $class->addEnumCase($this->code_base, $constant);
        $this->handleCustomAnnotations($constant, $comment);

        foreach ($comment->getVariableList() as $var) {
            if ($var->getUnionType()->hasTemplateTypeRecursive()) {
                $this->emitIssue(
                    Issue::TemplateTypeConstant,
                    $constant->getFileRef()->getLineNumberStart(),
                    (string)$constant->getFQSEN()
                );
                break;
            }
        }

        return $this->context;
    }

    private function handleClassConstantComment(ClassConstant $constant, Comment $comment): void
    {
        $constant->setIsDeprecated($comment->isDeprecated());
        // Check for #[Deprecated] attribute (PHP 8.4+)
        if ($constant->hasDeprecatedAttribute()) {
            $constant->setIsDeprecated(true);
        }
        $constant->setIsNSInternal($comment->isNSInternal());
        // #[Override] on a class constant or an enum case (PHP 8.6+) is checked the same way as (at)override
        $constant->setIsOverrideIntended($comment->isOverrideIntended() || $constant->hasOverrideAttribute());
        $this->emitOverrideAttributeCompatibility(
            $constant->getAttributeList(),
            $constant->getFileRef()->getLineNumberStart(),
            (string)$constant->getFQSEN(),
            80600,
            '8.6+'
        );
        $constant->setIsPHPDocAbstract($comment->isPHPDocAbstract());
        $constant->setSuppressIssueSet($comment->getSuppressIssueSet());
        $constant->setComment($comment);
        foreach ($comment->getVariableList() as $var) {
            if ($var->getUnionType()->hasTemplateTypeRecursive()) {
                $this->emitIssue(
                    Issue::TemplateTypeConstant,
                    $constant->getFileRef()->getLineNumberStart(),
                    (string)$constant->getFQSEN()
                );
                break;
            }
        }
    }

    /**
     * @var ?WeakMap<Node,true> the declarations of functions and classes that cannot redefine anything (see markGuardedDeclarations)
     */
    private static $guarded_declarations = null;

    /**
     * @var ?WeakMap<Node,list<array{0:int,1:int}>> the class-likes declared in branches of `if` statements (outside of functions),
     * mapped to the ids of those `if` statements and the indexes of the branches (see markIfBranchDeclarations)
     */
    private static $if_branch_declarations = null;

    /** @var int the id of the last `if` statement seen by markIfBranchDeclarations */
    private static $if_statement_id = 0;

    /**
     * @var ?WeakMap<Node,true> the `if` statements in loops outside of functions (see markIfStatementsInLoop)
     */
    private static $if_statements_in_loops = null;

    /**
     * Records the `if` statements in the body of this loop (outside of functions and classes),
     * so that markIfBranchDeclarations() does not treat their branches as mutually exclusive.
     *
     * @param Node $node an AST_FOR, AST_FOREACH, AST_WHILE or AST_DO_WHILE node outside of a function
     */
    public static function markIfStatementsInLoop(Node $node): void
    {
        foreach ($node->children as $child) {
            if (!($child instanceof Node)) {
                continue;
            }
            switch ($child->kind) {
                case ast\AST_CLASS:
                case ast\AST_FUNC_DECL:
                case ast\AST_CLOSURE:
                case ast\AST_ARROW_FUNC:
                    continue 2;
                case ast\AST_IF:
                    self::$if_statements_in_loops ??= new WeakMap();
                    self::$if_statements_in_loops[$child] = true;
                    break;
            }
            self::markIfStatementsInLoop($child);
        }
    }

    /**
     * Records the static properties that this node writes (see CodeBase::recordStaticPropertyWrite()):
     * the target of an assignment, `++`/`--` or `unset()`, both sides of `=&`, the key and value of a `foreach`,
     * and what a `foreach` iterates over or an assignment destructures by reference.
     * (By-reference arguments of calls are not recognized here.)
     *
     * @param Node $node a node of a kind in NO_OP_NODE_KINDS_TO_RECORD
     */
    public static function markStaticPropertyWrites(CodeBase $code_base, Context $context, Node $node): void
    {
        switch ($node->kind) {
            case ast\AST_ASSIGN:
                $var = $node->children['var'];
                if ($var instanceof Node && $var->kind === ast\AST_ARRAY && self::hasReferenceElement($var)) {
                    // `['k' => &$ref] = X::$p;`
                    self::markStaticPropertyWriteTarget($code_base, $context, $node->children['expr']);
                }
                self::markStaticPropertyWriteTarget($code_base, $context, $var);
                return;
            case ast\AST_ASSIGN_OP:
            case ast\AST_PRE_INC:
            case ast\AST_PRE_DEC:
            case ast\AST_POST_INC:
            case ast\AST_POST_DEC:
            case ast\AST_UNSET:
                self::markStaticPropertyWriteTarget($code_base, $context, $node->children['var']);
                return;
            case ast\AST_ASSIGN_REF:
                self::markStaticPropertyWriteTarget($code_base, $context, $node->children['var']);
                self::markStaticPropertyWriteTarget($code_base, $context, $node->children['expr']);
                return;
            case ast\AST_FOREACH:
                $value = $node->children['value'];
                if ($value instanceof Node) {
                    if ($value->kind === ast\AST_REF) {
                        // `foreach (X::$p as &$v)`
                        self::markStaticPropertyWriteTarget($code_base, $context, $node->children['expr']);
                        $value = $value->children['var'];
                    } elseif ($value->kind === ast\AST_ARRAY && self::hasReferenceElement($value)) {
                        // `foreach (X::$p as ['k' => &$v])`
                        self::markStaticPropertyWriteTarget($code_base, $context, $node->children['expr']);
                    }
                }
                self::markStaticPropertyWriteTarget($code_base, $context, $value);
                self::markStaticPropertyWriteTarget($code_base, $context, $node->children['key']);
                return;
        }
    }

    /**
     * Returns true if the destructuring target $node (an AST_ARRAY) takes an element by reference, at any depth.
     */
    private static function hasReferenceElement(Node $node): bool
    {
        foreach ($node->children as $elem) {
            if (!($elem instanceof Node) || $elem->kind !== ast\AST_ARRAY_ELEM) {
                continue;
            }
            if ($elem->flags & ast\flags\ARRAY_ELEM_REF) {
                return true;
            }
            $value = $elem->children['value'];
            if ($value instanceof Node && $value->kind === ast\AST_ARRAY && self::hasReferenceElement($value)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Records a write to the static property at the root of $node (`X::$p`, `X::$p['k']`, `X::$p[]`, ...),
     * or to those in the elements of a destructuring target (`[X::$p['a'], $b]`, `['k' => X::$p]`).
     */
    private static function markStaticPropertyWriteTarget(CodeBase $code_base, Context $context, Node|string|int|float|null $node): void
    {
        while ($node instanceof Node && $node->kind === ast\AST_DIM) {
            $node = $node->children['expr'];
        }
        if (!($node instanceof Node)) {
            return;
        }
        if ($node->kind === ast\AST_STATIC_PROP) {
            $name = $node->children['prop'];
            $class_fqsen = self::classOfStaticPropertyWrite($context, $node->children['class']);
            if ($class_fqsen || \is_string($name)) {
                // (`$class::$$name = ...` names neither the class nor the property, and is not recorded)
                $code_base->recordStaticPropertyWrite($class_fqsen, \is_string($name) ? $name : null, $context->getFile());
            }
        } elseif ($node->kind === ast\AST_ARRAY) {
            foreach ($node->children as $elem) {
                if ($elem instanceof Node && $elem->kind === ast\AST_ARRAY_ELEM) {
                    self::markStaticPropertyWriteTarget($code_base, $context, $elem->children['value']);
                }
            }
        }
    }

    /**
     * @param Node|string|int|float|null $class_node the class of an AST_STATIC_PROP node
     * @return ?FullyQualifiedClassName the class named by $class_node (the class in scope for `self`, `static` and `parent`),
     * or null if it cannot be determined in the parse phase (`$class::$p`, or `self::$p` outside of a class)
     */
    private static function classOfStaticPropertyWrite(Context $context, Node|string|int|float|null $class_node): ?FullyQualifiedClassName
    {
        if (!($class_node instanceof Node) || $class_node->kind !== ast\AST_NAME) {
            return null;
        }
        $name = $class_node->children['name'];
        if (!\is_string($name)) {
            return null;
        }
        try {
            if ($class_node->flags === ast\flags\NAME_FQ) {
                return FullyQualifiedClassName::fromFullyQualifiedString('\\' . $name);
            }
            if ($class_node->flags === ast\flags\NAME_RELATIVE) {
                return FullyQualifiedClassName::fromFullyQualifiedString(\rtrim($context->getNamespace(), '\\') . '\\' . $name);
            }
            if (\in_array(\strtolower($name), ['self', 'static', 'parent'], true)) {
                return $context->isInClassScope() ? $context->getClassFQSEN() : null;
            }
            return FullyQualifiedClassName::fromNameInContext($name, $context);
        } catch (FQSENException) {
            return null;
        }
    }

    /**
     * Records the class-likes that are declared in the branches of this `if`/`elseif`/`else` statement
     * (directly, or in nested `if` statements of the branch: `elseif` is parsed as an `if` in the `else` branch).
     *
     * Only one branch runs, so declarations of the same class-like in two different branches do not redefine it
     * (e.g. a compatibility shim `if (interface_exists(Dep::class)) { trait H {...} } else { trait H {...} }`).
     * The condition is not evaluated. A declaration of a class-like whose existence is checked
     * by the condition of its branch or of an earlier branch (`class_exists('C')` etc.) is not recorded:
     * the class-like may already exist in that branch
     * (e.g. the `else` of `if (!class_exists('C')) { class C {} } else { class C {} }`), see markGuardedDeclarations() for those.
     */
    private static function markIfBranchDeclarations(Context $context, Node $node): void
    {
        if (\count($node->children) < 2) {
            return;
        }
        if (self::$if_statements_in_loops !== null && isset(self::$if_statements_in_loops[$node])) {
            // In a loop, more than one branch can run (on different iterations).
            return;
        }
        $if_id = ++self::$if_statement_id;
        $namespace = \strtolower(\ltrim($context->getNamespace(), '\\'));
        // The class-likes whose existence is checked by the conditions seen so far.
        $checked = [];
        foreach ($node->children as $i => $if_elem) {
            if (!($if_elem instanceof Node)) {
                continue;
            }
            self::addNamesFromAllExistenceChecks($context, $if_elem->children['cond'], $checked);
            self::markClassDeclarationsInBranch($if_elem->children['stmts'], $namespace, $checked, $if_id, $i);
        }
    }

    /**
     * Adds the names of all calls to `class_exists()`, `function_exists()`, etc. anywhere in $node, whether negated or not.
     * @param array<string,true> $names
     */
    private static function addNamesFromAllExistenceChecks(Context $context, Node|string|int|float|null $node, array &$names): void
    {
        if (!($node instanceof Node)) {
            return;
        }
        if ($node->kind === ast\AST_CALL) {
            self::addNamesFromExistenceChecks($context, $node, false, $names);
        }
        foreach ($node->children as $child) {
            self::addNamesFromAllExistenceChecks($context, $child, $names);
        }
    }

    /**
     * @param array<string,true> $checked the class-likes whose existence is checked by the conditions of this branch or earlier branches
     */
    private static function markClassDeclarationsInBranch(Node|string|int|float|null $node, string $namespace, array $checked, int $if_id, int $branch): void
    {
        if (!($node instanceof Node)) {
            return;
        }
        switch ($node->kind) {
            case ast\AST_CLASS:
                if (!($node->flags & ast\flags\CLASS_ANONYMOUS) && !self::isClassDeclarationInSet($node, $namespace, $checked)) {
                    self::$if_branch_declarations ??= new WeakMap();
                    $list = self::$if_branch_declarations[$node] ?? [];
                    $list[] = [$if_id, $branch];
                    self::$if_branch_declarations[$node] = $list;
                }
                return;
            case ast\AST_STMT_LIST:
            case ast\AST_IF:
                foreach ($node->children as $child) {
                    self::markClassDeclarationsInBranch($child, $namespace, $checked, $if_id, $branch);
                }
                return;
            case ast\AST_IF_ELEM:
                self::markClassDeclarationsInBranch($node->children['stmts'], $namespace, $checked, $if_id, $branch);
                return;
        }
    }

    /**
     * @param Node $node an AST_CLASS node
     * @param array<string,true> $names keys such as 'c:ns\name' (see addNamesFromExistenceChecks)
     */
    private static function isClassDeclarationInSet(Node $node, string $namespace, array $names): bool
    {
        if (!$names) {
            return false;
        }
        $declarations = [];
        self::collectDeclarations($node, $namespace, true, $declarations);
        foreach ($declarations as [$key, $unused_declaration]) {
            if (isset($names[$key])) {
                return true;
            }
        }
        return false;
    }

    /**
     * The functions that check if a class-like exists (in lowercase), and the prefixes of the kinds of declarations that they find.
     * (`class_exists()` is also true for an enum, and false for an interface or a trait)
     */
    private const CLASS_EXISTS_FUNCTIONS = [
        'class_exists' => ['c:', 'e:'],
        'interface_exists' => ['i:'],
        'trait_exists' => ['t:'],
        'enum_exists' => ['e:'],
    ];

    /**
     * Records the function and class declarations in this `if` statement that cannot redefine anything:
     *
     * - `if (!function_exists('f')) { function f() {} }`, and the same for `class_exists` etc.
     * - `if (function_exists('f')) { ... } else { function f() {} }`
     *
     * Phan would otherwise report PhanRedefineFunction, PhanRedefineFunctionInternal, PhanRedefineClass, etc. for these.
     *
     * The name that is checked must be the fully qualified name of the declaration,
     * and the declaration must be the only one of that name in the branch.
     *
     * (Declarations of a function of the same name in different branches of an `if` are still reported:
     * Phan analyzes the code with only one of them, and they may differ.
     * For class-likes, see markIfBranchDeclarations().)
     *
     * @param Node $node an AST_IF node outside of a function
     */
    public static function markGuardedDeclarations(Context $context, Node $node): void
    {
        self::markIfBranchDeclarations($context, $node);
        // The functions and classes that are known not to exist in the branch, from the conditions seen so far.
        $missing = [];
        $missing_by_branch = [];
        foreach ($node->children as $i => $if_elem) {
            if (!($if_elem instanceof Node)) {
                continue;
            }
            $cond = $if_elem->children['cond'];
            $missing_in_branch = $missing;
            if ($cond instanceof Node) {
                self::addNamesFromExistenceChecks($context, $cond, true, $missing_in_branch);
                // In the branches after this one, what this condition checks for with a plain `function_exists('f')` does not exist.
                self::addNamesFromExistenceChecks($context, $cond, false, $missing);
            }
            if ($missing_in_branch) {
                $missing_by_branch[$i] = $missing_in_branch;
            }
        }
        if (!$missing_by_branch) {
            return;
        }
        // Collect the declarations of all branches: a name that is declared more than once in this statement is not guarded.
        // (`if (!class_exists('C')) { class C {} } else { class C {} }` declares C when it exists)
        $namespace = \strtolower(\ltrim($context->getNamespace(), '\\'));
        $declarations_by_branch = [];
        $counts = [];
        foreach ($node->children as $i => $if_elem) {
            if (!($if_elem instanceof Node)) {
                continue;
            }
            $declarations = [];
            self::collectDeclarations($if_elem->children['stmts'], $namespace, true, $declarations);
            foreach ($declarations as [$key, $unused_declaration]) {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
            $declarations_by_branch[$i] = $declarations;
        }
        foreach ($missing_by_branch as $i => $missing_in_branch) {
            foreach ($declarations_by_branch[$i] as [$key, $declaration]) {
                if ($declaration !== null && $counts[$key] === 1 && isset($missing_in_branch[$key])) {
                    self::$guarded_declarations ??= new WeakMap();
                    self::$guarded_declarations[$declaration] = true;
                }
            }
        }
    }

    /**
     * Adds 'f:name' for `!function_exists('name')` and 'c:name' etc. for `!class_exists('name')` in $cond (also as an operand of `&&`),
     * or, if $negated is false, for the same calls without `!` (also as an operand of `||`).
     * The names are fully qualified, in lowercase, without a leading backslash.
     *
     * @param array<string,true> $names
     */
    private static function addNamesFromExistenceChecks(Context $context, Node $cond, bool $negated, array &$names): void
    {
        if ($cond->kind === ast\AST_BINARY_OP) {
            if ($cond->flags === ($negated ? ast\flags\BINARY_BOOL_AND : ast\flags\BINARY_BOOL_OR)) {
                foreach ($cond->children as $operand) {
                    if ($operand instanceof Node) {
                        self::addNamesFromExistenceChecks($context, $operand, $negated, $names);
                    }
                }
            }
            return;
        }
        if ($negated) {
            if ($cond->kind !== ast\AST_UNARY_OP || $cond->flags !== ast\flags\UNARY_BOOL_NOT) {
                return;
            }
            $call = $cond->children['expr'];
        } else {
            $call = $cond;
        }
        if (!($call instanceof Node) || $call->kind !== ast\AST_CALL) {
            return;
        }
        $function_name_node = $call->children['expr'];
        if (!($function_name_node instanceof Node) || $function_name_node->kind !== ast\AST_NAME) {
            return;
        }
        $function_name = $function_name_node->children['name'];
        // Only `\function_exists()` or `function_exists()`: `namespace\function_exists()` and `NS\function_exists()` are other functions.
        if (!\is_string($function_name) || $function_name_node->flags === ast\flags\NAME_RELATIVE || \strpos($function_name, '\\') !== false) {
            return;
        }
        if ($function_name_node->flags !== ast\flags\NAME_FQ && $context->hasNamespaceMapFor(ast\flags\USE_FUNCTION, $function_name)) {
            // `use function NS\my_check as function_exists;` is another function, `use function function_exists;` is not.
            $function_name = \ltrim($context->getNamespaceMapFor(ast\flags\USE_FUNCTION, $function_name)->__toString(), '\\');
            if (\strpos($function_name, '\\') !== false) {
                return;
            }
        }
        $function_name = \strtolower($function_name);
        if ($function_name === 'function_exists') {
            $prefixes = ['f:'];
        } else {
            $prefixes = self::CLASS_EXISTS_FUNCTIONS[$function_name] ?? null;
            if ($prefixes === null) {
                return;
            }
        }
        $name = self::nameFromExistenceCheckArgument($context, $call->children['args']->children[0] ?? null);
        if ($name === null) {
            return;
        }
        foreach ($prefixes as $prefix) {
            $names[$prefix . $name] = true;
        }
    }

    /**
     * @param Node|string|int|float|null $arg the first argument of `function_exists()`, `class_exists()`, etc.
     * @return ?string the fully qualified name that is checked for (in lowercase, without a leading backslash), for a string literal or `Name::class`
     */
    private static function nameFromExistenceCheckArgument(Context $context, Node|string|int|float|null $arg): ?string
    {
        if (\is_string($arg)) {
            // A name in a string is always fully qualified.
            return \strtolower(\ltrim($arg, '\\'));
        }
        // `Name::class`
        if (!($arg instanceof Node) || $arg->kind !== ast\AST_CLASS_NAME) {
            return null;
        }
        $class_node = $arg->children['class'];
        if (!($class_node instanceof Node) || $class_node->kind !== ast\AST_NAME || !\is_string($class_node->children['name'])) {
            return null;
        }
        $class_name = $class_node->children['name'];
        if ($class_node->flags === ast\flags\NAME_FQ) {
            return \strtolower($class_name);
        }
        if ($class_node->flags !== ast\flags\NAME_NOT_FQ || \in_array(\strtolower($class_name), ['self', 'static', 'parent'], true)) {
            return null;
        }
        try {
            return \strtolower(\ltrim(FullyQualifiedClassName::fromStringInContext($class_name, $context)->__toString(), '\\'));
        } catch (FQSENException) {
            return null;
        }
    }

    /**
     * Collects the functions and classes that are declared in $node, outside of the functions and classes in it.
     *
     * @param Node|string|int|float|null $node
     * @param string $namespace the namespace of the declarations, in lowercase, without a leading backslash
     * @param bool $is_direct whether $node is only inside of statement lists and `if` statements.
     * A declaration in a loop, `try`, `switch` etc. is collected to be counted, but not to be marked as guarded.
     * @param list<array{0:string,1:?Node}> $declarations pairs of a key and the declaration (null if it is not direct).
     * The key is 'f:name' (function), 'c:name' (class), 'i:name' (interface), 't:name' (trait) or 'e:name' (enum),
     * where the name is fully qualified.
     */
    private static function collectDeclarations(Node|string|int|float|null $node, string $namespace, bool $is_direct, array &$declarations): void
    {
        if (!($node instanceof Node)) {
            return;
        }
        switch ($node->kind) {
            case ast\AST_FUNC_DECL:
                $prefix = 'f:';
                break;
            case ast\AST_CLASS:
                $flags = $node->flags;
                if ($flags & ast\flags\CLASS_ANONYMOUS) {
                    return;
                }
                if ($flags & ast\flags\CLASS_INTERFACE) {
                    $prefix = 'i:';
                } elseif ($flags & ast\flags\CLASS_TRAIT) {
                    $prefix = 't:';
                } elseif ($flags & ast\flags\CLASS_ENUM) {
                    $prefix = 'e:';
                } else {
                    $prefix = 'c:';
                }
                break;
            case ast\AST_CLOSURE:
            case ast\AST_ARROW_FUNC:
                return;
            case ast\AST_STMT_LIST:
            case ast\AST_IF:
            case ast\AST_IF_ELEM:
                foreach ($node->children as $child) {
                    self::collectDeclarations($child, $namespace, $is_direct, $declarations);
                }
                return;
            default:
                foreach ($node->children as $child) {
                    self::collectDeclarations($child, $namespace, false, $declarations);
                }
                return;
        }
        $name = \strtolower((string)$node->children['name']);
        $declarations[] = [$prefix . ($namespace === '' ? $name : $namespace . '\\' . $name), $is_direct ? $node : null];
    }

    /**
     * Visit a node with kind `\ast\AST_STATIC` (a static variable)
     */
    public function visitStatic(Node $node): Context
    {
        $default = $node->children['default'];
        if ($default instanceof Node) {
            // PHP 8.3+ allows any expression as the initializer of a static variable.
            // Older versions only allow the constant expressions of PHP 8.2, without the forms added in PHP 8.5.
            $is_target_before_83 = Config::get_closest_target_php_version_id() < 80300;
            if ($is_target_before_83 || Config::get_closest_minimum_target_php_version_id() < 80300) {
                $is_const_expr = self::isConstExpr($default, self::CONSTANT_EXPRESSION_IN_STATIC_VARIABLE);
                if ($is_const_expr ? !self::containsConstExprFormAddedInPhp85($default) : $is_target_before_83) {
                    $this->checkNodeIsConstExprOrWarn($default, self::CONSTANT_EXPRESSION_IN_STATIC_VARIABLE);
                } else {
                    $this->emitIssue(
                        Issue::CompatibleStaticVariableInitializer,
                        $default->lineno,
                        ASTReverter::toShortString($default)
                    );
                }
            }
        }
        $context = $this->context;
        // Make sure we're actually returning from a method.
        if ($context->isInFunctionLikeScope()) {
            // Get the method/function/closure we're in
            $method = $context->getFunctionLikeInScope($this->code_base);

            // Mark the method as having a static variable
            $method->setHasStaticVariable(true);
        }

        return $context;
    }

    /**
     * Visit a node with kind `\ast\AST_CONST`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitConstDecl(Node $node): Context
    {
        foreach ($node->children as $child_node) {
            if (!$child_node instanceof Node) {
                throw new AssertionError("Expected global constant element to be a Node");
            }
            if ($child_node->kind === ast\AST_ATTRIBUTE_LIST) {
                // Skip attribute lists appended to AST_CONST_DECL
                continue;
            }

            $this->warnAboutNameReservedInFutureVersion((string)$child_node->children['name'], ['let', 'is', '_'], 'a constant', $child_node->lineno);
            $value_node = $child_node->children['value'];
            if ($value_node instanceof Node && !$this->checkNodeIsConstExprOrWarn($value_node, self::CONSTANT_EXPRESSION_IN_CONSTANT)) {
                // Note: Global constants with invalid value expressions aren't declared.
                // However, class constants are declared with placeholders to make inheritance checks, etc. easier.
                // Both will emit PhanInvalidConstantExpression
                continue;
            }
            self::addConstant(
                $this->code_base,
                $this->context,
                $child_node->lineno,
                $child_node->children['name'],
                $value_node,
                $child_node->flags ?? 0,
                $child_node->children['docComment'] ?? '',
                true
            );
        }

        return $this->context;
    }

    /**
     * Visit a node with kind `\ast\AST_FUNC_DECL`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitFuncDecl(Node $node): Context
    {
        $function_name = (string)$node->children['name'];
        $this->warnAboutNameReservedInFutureVersion($function_name, ['let', 'is', 'readonly'], 'a function', $node->lineno);
        $context = $this->context;
        $code_base = $this->code_base;

        // Hunt for an un-taken alternate ID
        $alternate_id = 0;
        do {
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall this is valid
            $function_fqsen = FullyQualifiedFunctionName::fromFullyQualifiedString(
                \rtrim($context->getNamespace(), '\\') . '\\' . $function_name
            )->withAlternateId($alternate_id++);
        } while ($code_base->hasFunctionWithFQSEN($function_fqsen));

        $func = Func::fromNode(
            $context
                ->withLineNumberStart($node->lineno ?? 0)
                ->withLineNumberEnd($node->endLineno ?? 0),
            $code_base,
            $node,
            $function_fqsen
        );

        if (self::$guarded_declarations !== null && isset(self::$guarded_declarations[$node])) {
            $func->setPhanFlags($func->getPhanFlags() | Flags::IS_GUARDED_DECLARATION);
        }

        if ($context->isPHPInternal()) {
            // only for stubs
            foreach (FunctionFactory::functionListFromFunction($func) as $func_variant) {
                if (!($func_variant instanceof Func)) {
                    throw new AssertionError("Expecteded variant of Func to be a Func");
                }
                $code_base->addFunction($func_variant);
                // Notify plugins about the stub-loaded function (e.g., for CallableParamPlugin)
                $code_base->notifyPluginsOnInternalFunctionLoad($func_variant);
                $this->handleCustomAnnotations($func_variant, $func_variant->getComment());
            }
        } else {
            $code_base->addFunction($func);
            $this->handleCustomAnnotations($func, $func->getComment());
        }

        // Track function declaration for incremental analysis
        DependencyTracker::track($function_fqsen->__toString(), 'declares');

        // Send the context into the function and reset the scope
        $context = $this->context->withScope(
            $func->getInternalScope()
        );

        return $context;
    }

    /**
     * Visit a node with kind `\ast\AST_CLOSURE`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitClosure(Node $node): Context
    {
        $closure_fqsen = FullyQualifiedFunctionName::fromClosureInContext(
            $this->context->withLineNumberStart($node->lineno),
            $node
        );

        $func = Func::fromNode(
            $this->context,
            $this->code_base,
            $node,
            $closure_fqsen
        );

        $this->code_base->addFunction($func);
        $this->handleCustomAnnotations($func, $func->getComment());

        // Send the context into the function and reset the scope
        // (E.g. to properly check for the presence of `return` statements.
        $context = $this->context->withScope(
            $func->getInternalScope()
        );

        return $context;
    }

    /**
     * Visit a node with kind `\ast\AST_ARROW_FUNC`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitArrowFunc(Node $node): Context
    {
        return $this->visitClosure($node);
    }

    /**
     * Visit a node with kind `\ast\AST_CALL`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitCall(Node $node): Context
    {
        // If this is a call to a method that indicates that we
        // are treating the method in scope as a varargs method,
        // then set its optional args to something very high so
        // it can be called with anything.
        $expression = $node->children['expr'];

        if ($expression instanceof Node && $expression->kind === \ast\AST_NAME) {
            $function_name = \strtolower($expression->children['name']);
            if (\in_array($function_name, [
                'func_get_args', 'func_get_arg', 'func_num_args'
            ], true)) {
                if ($this->context->isInFunctionLikeScope()) {
                    $this->context->getFunctionLikeInScope($this->code_base)
                                  ->setNumberOfOptionalParameters(FunctionInterface::INFINITE_PARAMETERS);
                }
            } elseif ($function_name === 'define') {
                $this->analyzeDefine($node);
            } elseif ($function_name === 'class_alias') {
                if ($this->context->isInGlobalScope()) {
                    if (Config::getValue('enable_class_alias_support')) {
                        $this->recordClassAlias($node);
                    } else {
                        $this->recordIgnoredClassAlias($node);
                    }
                }
            }
        }
        return $this->context;
    }

    private function analyzeDefine(Node $node): void
    {
        $args = $node->children['args']->children ?? [];
        if (\count($args) < 2) {
            // Ignore first-class callables and calls with too few arguments.
            return;
        }
        $name = $args[0];
        if ($name instanceof Node) {
            try {
                $name_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $name, false);
            } catch (IssueException) {
                // If this is really an issue, we'll emit it in the analysis phase when we have all of the element definitions.
                return;
            }
            $name = $name_type->asSingleScalarValueOrNull();
        }

        if (!\is_string($name)) {
            return;
        }
        self::addConstant(
            $this->code_base,
            $this->context,
            $node->lineno,
            $name,
            $args[1],
            0,
            '',
            true,
            true
        );
    }

    /**
     * Visit a node with kind `\ast\AST_STATIC_CALL`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitStaticCall(Node $node): Context
    {
        $call = $node->children['class'];

        if ($call instanceof Node && $call->kind === \ast\AST_NAME) {
            $func_name = \strtolower($call->children['name']);
            if ($func_name === 'parent') {
                // Make sure it is not a crazy dynamic parent method call
                if (!($node->children['method'] instanceof Node)) {
                    $meth = \strtolower($node->children['method']);

                    if ($meth === '__construct' && $this->context->isInClassScope()) {
                        $class = $this->getContextClass();
                        $class->setIsParentConstructorCalled(true);
                    }
                }
            }
        }

        return $this->context;
    }

    /**
     * Visit a node with kind `\ast\AST_RETURN`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     *
     * TODO: Defer analysis of the inside of methods until the class gets hydrated.
     */
    public function visitReturn(Node $node): Context
    {
        // Make sure we're actually returning from a method.
        if (!$this->context->isInFunctionLikeScope()) {
            return $this->context;
        }

        // Get the method/function/closure we're in
        $method = $this->context->getFunctionLikeInScope(
            $this->code_base
        );

        // Mark the method as returning something if expr is not null
        if (isset($node->children['expr'])) {
            $method->setHasReturn(true);
        }

        return $this->context;
    }

    /**
     * Visit a node with kind `\ast\AST_YIELD`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     *
     * TODO: Defer analysis of the inside of methods until the method/function gets hydrated.
     */
    public function visitYield(Node $node): Context
    {
        return $this->analyzeYield();
    }

    /**
     * Visit a node with kind `\ast\AST_YIELD_FROM`
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitYieldFrom(Node $node): Context
    {
        return $this->analyzeYield();
    }


    /**
     * Visit a node with kind `\ast\AST_YIELD_FROM` or kind `\ast_YIELD`
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    private function analyzeYield(): Context
    {
        // Make sure we're actually returning from a method.
        if (!$this->context->isInFunctionLikeScope()) {
            return $this->context;
        }

        // Get the method/function/closure we're in
        $method = $this->context->getFunctionLikeInScope(
            $this->code_base
        );

        // Mark the method as yielding something (and returning a generator)
        $method->setHasYield(true);
        $method->setHasReturn(true);

        return $this->context;
    }

    /**
     * Add a constant to the codebase
     *
     * @param CodeBase $code_base
     * The global code base in which we store all
     * state
     *
     * @param Context $context
     * The context of the parser at the node which declares the constant
     *
     * @param int $lineno
     * The line number where the node declaring the constant was found
     *
     * @param string $name
     * The name of the constant
     *
     * @param Node|mixed $value
     * Either a node or a constant to be used as the value of
     * the constant.
     *
     * @param int $flags
     * Any flags on the definition of the constant
     *
     * @param string $comment_string
     * A possibly empty comment string on the declaration
     *
     * @param bool $use_future_union_type
     * Should this lazily resolve the value of the constant declaration?
     *
     * @param bool $is_fully_qualified
     * Is the provided $name already fully qualified?
     */
    public static function addConstant(
        CodeBase $code_base,
        Context $context,
        int $lineno,
        string $name,
        mixed $value,
        int $flags,
        string $comment_string,
        bool $use_future_union_type,
        bool $is_fully_qualified = false
    ): void {
        $i = \strrpos($name, '\\');
        if ($i !== false) {
            $name_fragment = \substr($name, $i + 1);
        } else {
            $name_fragment = $name;
        }
        if (\in_array(\strtolower($name_fragment), ['true', 'false', 'null'], true)) {
            Issue::maybeEmit(
                $code_base,
                $context,
                Issue::ReservedConstantName,
                $lineno,
                $name
            );
            return;
        }
        try {
            // Give it a fully-qualified name
            if ($is_fully_qualified) {
                $fqsen = FullyQualifiedGlobalConstantName::fromFullyQualifiedString(
                    $name
                );
            } else {
                $fqsen = FullyQualifiedGlobalConstantName::fromStringInContext(
                    $name,
                    $context
                );
            }
        } catch (InvalidArgumentException | FQSENException) {
            Issue::maybeEmit(
                $code_base,
                $context,
                Issue::InvalidConstantFQSEN,
                $lineno,
                $name
            );
            return;
        }

        // Create the constant
        $constant = new GlobalConstant(
            $context->withLineNumberStart($lineno),
            $name,
            // NOTE: With enums, global constants can be assigned to enums,
            // so this can be any valid type.
            UnionType::fromFullyQualifiedRealString('mixed'),
            $flags,
            $fqsen
        );
        // $is_fully_qualified is true for define('name', $value)
        // define() is typically used to conditionally set constants or to set them to variable values.
        // TODO: Could add 'configuration_constant_set' to add additional constants to treat as dynamic such as PHP_OS, PHP_VERSION_ID, etc. (convert literals to non-literal types?)
        $constant->setIsDynamicConstant($is_fully_qualified);
        if ($is_fully_qualified) {
            // Include a hash of the value so that multiple define() calls on the same line get distinct keys,
            // while the analysis phase re-registering the same call (with the same value) gets the same key.
            $constant->setDeclarationKey($context->getFile() . ':' . $lineno . ':' . self::hashDefineValue($value));
        }

        // The constant with the same name which is already declared, if this is an additional define() call for it.
        $primary_constant = null;
        if ($code_base->hasGlobalConstantWithFQSEN($fqsen)) {
            $other_constant = $code_base->getGlobalConstantByFQSEN($fqsen);
            $is_other_define = $is_fully_qualified && $other_constant->isDynamicConstant() && !$other_constant->isPHPInternal();
            if ($is_other_define) {
                $is_same_declaration = $other_constant->getDeclarationKey() === $constant->getDeclarationKey();
            } else {
                $is_same_declaration = $other_constant->getContext()->equals($context);
            }
            if (!$is_same_declaration) {
                if (!$is_other_define) {
                    // Only track the first declaration seen when parsing (or redeclarations of it in the analysis phase).
                    // Note that global constants don't have alternates.
                    return;
                }
                // This is a different define() call for a constant that was already declared with define()
                // (e.g. in the other branch of an if/else, or in a different config file).
                // Any of the define() calls may be the one that runs, so union the types of all of them.
                $primary_constant = $other_constant;
            } else {
                // Keep track of old references to the new constant
                $constant->copyReferencesFrom($other_constant);
                $constant->copyAlternateDeclarationsFrom($other_constant);
            }

            // Otherwise, add the constant now that we know about all of the elements in the codebase
        }

        // Get a comment on the declaration
        $comment = Comment::fromStringInContext(
            $comment_string,
            $code_base,
            $context,
            $lineno,
            Comment::ON_CONST
        );

        if ($use_future_union_type) {
            if ($value instanceof Node) {
                // TODO: Avoid using this when it only contains literals (nothing depending on the CodeBase),
                // e.g. `['key' => 'value']`
                $constant->setFutureUnionType(
                    new FutureUnionType(
                        $code_base,
                        $context,
                        $value
                    )
                );
            } else {
                $constant->setUnionType(Type::fromObject($value)->asRealUnionType());
            }
        } else {
            $constant->setUnionType(UnionTypeVisitor::unionTypeFromNode($code_base, $context, $value));
        }

        $constant->setNodeForValue($value);
        $constant->setDocComment($comment_string);

        $constant->setIsDeprecated($comment->isDeprecated());
        $constant->setIsNSInternal($comment->isNSInternal());
        $custom_annotations = $comment->getCustomAnnotations();
        if ($custom_annotations) {
            $constant->setCustomAnnotations($custom_annotations);
        }

        if ($primary_constant) {
            $primary_constant->addAlternateDeclaration($constant);
            $undo_tracker = $code_base->getUndoTracker();
            if ($undo_tracker) {
                $key = $constant->getDeclarationKey();
                $undo_tracker->recordUndo(static function (CodeBase $inner) use ($fqsen, $key): void {
                    $inner->removeGlobalConstantDeclaration($fqsen, $key);
                });
            }
        } else {
            $code_base->addGlobalConstant(
                $constant
            );
        }
        if ($custom_annotations) {
            ConfigPluginSet::instance()->handleCustomAnnotations($code_base, $constant, $comment);
        }

        // Track constant declaration for incremental analysis
        DependencyTracker::track($fqsen->__toString(), 'declares');
    }

    /**
     * @param Node|mixed $value the value passed to define()
     * @return string a hash of the value expression, ignoring line numbers
     */
    private static function hashDefineValue(mixed $value): string
    {
        if ($value instanceof Node || \is_int($value) || \is_float($value) || \is_string($value) || $value === null) {
            return ASTHasher::hash($value);
        }
        // bool or resource (only for internal constants, which are not merged)
        return \is_bool($value) ? ($value ? 'true' : 'false') : \gettype($value);
    }

    /**
     * @return Clazz
     * Get the class on this scope or fail real hard
     */
    private function getContextClass(): Clazz
    {
        // throws AssertionError if not in class scope
        return $this->context->getClassInScope($this->code_base);
    }

    /**
     * Return the existence of a class_alias from one FQSEN to the other.
     * Modifies $this->codebase if successful.
     *
     * Supports 'MyClass' and MyClass::class
     *
     * @param Node $node - An AST_CALL node with name 'class_alias' to attempt to resolve
     */
    private function recordClassAlias(Node $node): void
    {
        $args = $node->children['args']->children ?? [];
        if (\count($args) < 2 || \count($args) > 3) {
            return;
        }
        $code_base = $this->code_base;
        $context = $this->context;
        try {
            $original_fqsen = (new ContextNode($code_base, $context, $args[0]))->resolveClassNameInContext();
            $alias_fqsen = (new ContextNode($code_base, $context, $args[1]))->resolveClassNameInContext();
        } catch (IssueException $exception) {
            Issue::maybeEmitInstance(
                $code_base,
                $context,
                $exception->getIssueInstance()
            );
            return;
        }

        if ($original_fqsen === null || $alias_fqsen === null) {
            return;
        }

        // Add the class alias during parse phase.
        // Figure out if any of the aliases are wrong after analysis phase.
        $this->code_base->addClassAlias($original_fqsen, $alias_fqsen, $context, $node->lineno ?? 0);
    }

    /**
     * Records the alias of a `class_alias('Original', 'Alias')` call with literal arguments,
     * which is not read because `enable_class_alias_support` is false,
     * so that the issues about the undeclared alias can suggest enabling that setting.
     *
     * @param Node $node - An AST_CALL node with name 'class_alias'
     */
    private function recordIgnoredClassAlias(Node $node): void
    {
        $args = $node->children['args']->children ?? [];
        if (\count($args) < 2 || \count($args) > 3) {
            return;
        }
        foreach ([$args[0], $args[1]] as $arg) {
            if (\is_string($arg)) {
                continue;
            }
            // `Foo::class`, but not `$object::class`: enable_class_alias_support would not help with
            // class_alias($name, 'Alias'), and the variable is not known while parsing.
            $class_node = $arg instanceof Node && $arg->kind === ast\AST_CLASS_NAME ? $arg->children['class'] : null;
            if (!($class_node instanceof Node && $class_node->kind === ast\AST_NAME)) {
                return;
            }
        }
        try {
            $original_fqsen = (new ContextNode($this->code_base, $this->context, $args[0]))->resolveClassNameInContext();
            $alias_fqsen = (new ContextNode($this->code_base, $this->context, $args[1]))->resolveClassNameInContext();
        } catch (IssueException) {
            return;
        }
        if ($original_fqsen !== null && $alias_fqsen !== null) {
            // (Whether the original class exists is only known after parsing: CodeBase checks it when it is asked for the call.)
            $this->code_base->recordIgnoredClassAlias($original_fqsen, $alias_fqsen, $this->context, $node->lineno);
        }
    }

    /**
     * Visit a node with kind `\ast\AST_NAMESPACE`
     * Store the maps for use statements in the CodeBase to use later during analysis.
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new context resulting from parsing the node
     */
    public function visitNamespace(Node $node): Context
    {
        $context = $this->context;
        $this->code_base->addParsedNamespaceMap($context->getFile(), $context->getNamespace(), $context->getNamespaceId(), $context->getNamespaceMap());
        return parent::visitNamespace($node);
    }

    /**
     * The node kinds for which the handler of ParseVisitor returns $this->context and has no side effects
     * (the inherited KindVisitorImplementation methods that call ScopeVisitor::visit(), and the no-ops below).
     *
     * Analysis::parseNodeInContext() does not create a ParseVisitor for nodes of these kinds.
     * This must be updated when a handler for one of these kinds is added or changed (ParseVisitorNoOpKindsTest checks this).
     */
    public const NO_OP_NODE_KINDS = [
        ast\AST_ARG_LIST => true,
        ast\AST_ARRAY => true,
        ast\AST_ARRAY_ELEM => true,
        ast\AST_ASSIGN => true,
        ast\AST_ASSIGN_OP => true,
        ast\AST_ASSIGN_REF => true,
        ast\AST_ATTRIBUTE => true,
        ast\AST_ATTRIBUTE_LIST => true,
        ast\AST_ATTRIBUTE_GROUP => true,
        ast\AST_BINARY_OP => true,
        ast\AST_BREAK => true,
        ast\AST_CALLABLE_CONVERT => true,
        ast\AST_PLACEHOLDER_ARG => true,
        ast\AST_CAST => true,
        ast\AST_CATCH => true,
        ast\AST_CLASS_CONST => true,
        ast\AST_CLASS_CONST_DECL => true,
        ast\AST_CLASS_NAME => true,
        ast\AST_CLOSURE_USES => true,
        ast\AST_CLOSURE_VAR => true,
        ast\AST_CONST => true,
        ast\AST_CONST_ELEM => true,
        ast\AST_DIM => true,
        ast\AST_DO_WHILE => true,
        ast\AST_ECHO => true,
        ast\AST_EMPTY => true,
        ast\AST_ENCAPS_LIST => true,
        ast\AST_EXIT => true,
        ast\AST_EXPR_LIST => true,
        ast\AST_FOREACH => true,
        ast\AST_ISSET => true,
        ast\AST_GLOBAL => true,
        ast\AST_IF => true,
        ast\AST_IF_ELEM => true,
        ast\AST_INSTANCEOF => true,
        ast\AST_MAGIC_CONST => true,
        ast\AST_MATCH => true,
        ast\AST_MATCH_ARM => true,
        ast\AST_MATCH_ARM_LIST => true,
        ast\AST_METHOD_CALL => true,
        ast\AST_NAME => true,
        ast\AST_NAMED_ARG => true,
        ast\AST_NEW => true,
        ast\AST_NULLSAFE_METHOD_CALL => true,
        ast\AST_NULLSAFE_PROP => true,
        ast\AST_PARAM => true,
        ast\AST_PARAM_LIST => true,
        ast\AST_PRE_INC => true,
        ast\AST_PRINT => true,
        ast\AST_PROP => true,
        ast\AST_PROP_DECL => true,
        ast\AST_PROP_ELEM => true,
        ast\AST_PROPERTY_HOOK_SHORT_BODY => true,
        ast\AST_STATIC_PROP => true,
        ast\AST_SWITCH => true,
        ast\AST_SWITCH_CASE => true,
        ast\AST_SWITCH_LIST => true,
        ast\AST_TYPE => true,
        ast\AST_TYPE_INTERSECTION => true,
        ast\AST_TYPE_UNION => true,
        ast\AST_NULLABLE_TYPE => true,
        ast\AST_UNARY_OP => true,
        ast\AST_USE_ELEM => true,
        ast\AST_VAR => true,
        ast\AST_WHILE => true,
        ast\AST_CATCH_LIST => true,
        ast\AST_CLONE => true,
        ast\AST_CONDITIONAL => true,
        ast\AST_CONTINUE => true,
        ast\AST_FOR => true,
        ast\AST_GOTO => true,
        ast\AST_HALT_COMPILER => true,
        ast\AST_INCLUDE_OR_EVAL => true,
        ast\AST_LABEL => true,
        ast\AST_METHOD_REFERENCE => true,
        ast\AST_NAME_LIST => true,
        ast\AST_POST_DEC => true,
        ast\AST_POST_INC => true,
        ast\AST_PRE_DEC => true,
        ast\AST_REF => true,
        ast\AST_SHELL_EXEC => true,
        ast\AST_THROW => true,
        ast\AST_TRAIT_ADAPTATIONS => true,
        ast\AST_TRAIT_ALIAS => true,
        ast\AST_TRAIT_PRECEDENCE => true,
        ast\AST_TRY => true,
        ast\AST_UNPACK => true,
        ast\AST_UNSET => true,
    ];

    /**
     * The kinds in NO_OP_NODE_KINDS for which Analysis::parseNodeInContext() still records something:
     * `if` statements and loops (see markGuardedDeclarations() and markIfStatementsInLoop()),
     * and writes to static properties (see markStaticPropertyWrites()).
     */
    public const NO_OP_NODE_KINDS_TO_RECORD = [
        ast\AST_IF => true,
        ast\AST_FOR => true,
        ast\AST_FOREACH => true,
        ast\AST_WHILE => true,
        ast\AST_DO_WHILE => true,
        ast\AST_ASSIGN => true,
        ast\AST_ASSIGN_OP => true,
        ast\AST_ASSIGN_REF => true,
        ast\AST_PRE_INC => true,
        ast\AST_PRE_DEC => true,
        ast\AST_POST_INC => true,
        ast\AST_POST_DEC => true,
        ast\AST_UNSET => true,
    ];

    // common no-ops
    public function visitArrayElem(Node $node): Context
    {
        return $this->context;
    }
    public function visitVar(Node $node): Context
    {
        return $this->context;
    }
    public function visitName(Node $node): Context
    {
        return $this->context;
    }
    public function visitCallableConvert(Node $node): Context
    {
        return $this->context;
    }
    public function visitPlaceholderArg(Node $node): Context
    {
        return $this->context;
    }
    public function visitArgList(Node $node): Context
    {
        return $this->context;
    }
    public function visitStmtList(Node $node): Context
    {
        foreach ($node->children as $c) {
            if (\is_string($c) && str_contains($c, '@phan-type')) {
                $this->analyzePhanTypeAliasStatement($c);
            }
        }
        return $this->context;
    }

    private function analyzePhanTypeAliasStatement(string $text): void
    {
        if (\preg_match_all(Builder::PHAN_TYPE_ALIAS_REGEX, $text, $matches, \PREG_SET_ORDER) > 0) {
            foreach ($matches as $group) {
                $alias_name = $group[1];
                $union_type_string = $group[2];
                Builder::addTypeAliasMapping($this->code_base, $this->context, $alias_name, $union_type_string);
            }
        }
    }

    public function visitNullsafeProp(Node $node): Context
    {
        return $this->context;
    }
    public function visitProp(Node $node): Context
    {
        return $this->context;
    }

    /**
     * Visit a node with kind `\ast\AST_PROPERTY_HOOK`
     * Property hooks are parsed in parsePropertyHooks().
     *
     * The body of a hook is not part of the constructor that declares it as a promoted property,
     * or of the function that the class is declared in: e.g. a `return` in it must not be recorded as a return statement of that function.
     * Analysis::parseNodeInContext() does not pass the context returned for a hook on to the nodes after it.
     */
    public function visitPropertyHook(Node $node): Context
    {
        $context = $this->context;
        if ($context->isInFunctionLikeScope() && $context->isInClassScope()) {
            return $context->withScope(BranchScope::outsideOfFunctionLike($context->getClassInScope($this->code_base)->getInternalScope()));
        }
        return $context;
    }

    /**
     * Visit a node with kind `\ast\AST_PROPERTY_HOOK_SHORT_BODY`
     * Property hooks are parsed in parsePropertyHooks(), so we don't need to do anything here
     */
    public function visitPropertyHookShortBody(Node $node): Context
    {
        return $this->context;
    }

    public function visitArray(Node $node): Context
    {
        return $this->context;
    }
    public function visitBinaryOp(Node $node): Context
    {
        return $this->context;
    }

    /**
     * @internal
     */
    public const ALLOWED_CONST_EXPRESSION_KINDS = [
        ast\AST_ARRAY_ELEM => true,
        ast\AST_ARRAY => true,
        ast\AST_BINARY_OP => true,
        ast\AST_CLASS_CONST => true,
        ast\AST_CLASS_NAME => true,
        ast\AST_CONDITIONAL => true,
        ast\AST_CONST => true,
        ast\AST_DIM => true,
        ast\AST_MAGIC_CONST => true,
        ast\AST_NAME => true,
        ast\AST_NULLSAFE_PROP => true,
        ast\AST_PROP => true,
        ast\AST_UNARY_OP => true,
        ast\AST_UNPACK => true,

        // PHP 8.5+: casts (other than (object) in class constants and property defaults)
        ast\AST_CAST => true,
        // PHP 8.5+: first-class callables of functions and static methods (`strlen(...)`, `A::f(...)`),
        // and PHP 8.6+: their partial application (`f(?, 1)`). checkIsAllowedInConstExpr() rejects other calls.
        ast\AST_CALL => true,
        ast\AST_STATIC_CALL => true,
        ast\AST_CALLABLE_CONVERT => true,
        ast\AST_PLACEHOLDER_ARG => true,
        ast\AST_ARG_LIST => true,
        ast\AST_NAMED_ARG => true,
    ];

    /**
     * @internal
     */
    public const ALLOWED_CONST_EXPRESSION_KINDS_WITH_NEW = self::ALLOWED_CONST_EXPRESSION_KINDS + [
        ast\AST_NEW => true,
    ];

    public const CONSTANT_EXPRESSION_IN_ATTRIBUTE = 1;
    public const CONSTANT_EXPRESSION_IN_PARAMETER = self::CONSTANT_EXPRESSION_IN_ATTRIBUTE;
    public const CONSTANT_EXPRESSION_IN_CONSTANT = self::CONSTANT_EXPRESSION_IN_ATTRIBUTE;
    public const CONSTANT_EXPRESSION_IN_STATIC_VARIABLE = self::CONSTANT_EXPRESSION_IN_ATTRIBUTE;

    public const CONSTANT_EXPRESSION_IN_CLASS_CONSTANT = 2;
    public const CONSTANT_EXPRESSION_IN_PROPERTY = self::CONSTANT_EXPRESSION_IN_CLASS_CONSTANT;
    public const CONSTANT_EXPRESSION_FORBID_NEW_EXPRESSION = self::CONSTANT_EXPRESSION_IN_CLASS_CONSTANT;

    /**
     * If the expression $node contains invalid AST kinds for a constant expression, then this warns.
     *
     * @param 1|2 $const_expr_context determines what ast node kinds can be used in a constant expression
     */
    public function checkNodeIsConstExprOrWarn(Node $node, int $const_expr_context): bool
    {
        try {
            self::checkIsAllowedInConstExpr($node, $const_expr_context);
            // After validating the basic structure, check for enum property access (PHP 8.2+)
            $this->checkEnumPropertyAccessInConstExpr($node);
            // Check for closures in constant expressions (PHP 8.5+)
            $this->checkClosureInConstExpr($node);
            return true;
        } catch (InvalidArgumentException $e) {
            $this->emitIssue(
                Issue::InvalidConstantExpression,
                $node->lineno,
                $e->getMessage()
            );
            return false;
        }
    }

    /**
     * Check for enum property access in constant expressions (PHP 8.2+ feature).
     * Emits compatibility warning if targeting PHP < 8.2.
     * Emits error if the left-hand side is not an enum.
     *
     * @param Node|string|float|int|bool|null $node
     */
    private function checkEnumPropertyAccessInConstExpr(Node|bool|float|int|null|string $node): void
    {
        if (!($node instanceof Node)) {
            return;
        }

        // Check if this is an enum property access node
        if ($node->kind === ast\AST_PROP || $node->kind === ast\AST_NULLSAFE_PROP) {
            // Emit compatibility warning for PHP < 8.2
            if (Config::get_closest_target_php_version_id() < 80200) {
                $this->emitIssue(
                    Issue::CompatibleEnumPropertyInConstExpression,
                    $node->lineno,
                    ASTReverter::toShortString($node)
                );
            }

            // Check if the left-hand side is an enum
            $expr_node = $node->children['expr'];
            if ($expr_node instanceof Node) {
                try {
                    $expr_type = UnionTypeVisitor::unionTypeFromNode(
                        $this->code_base,
                        $this->context,
                        $expr_node,
                        false
                    );

                    // For nullsafe property access, null is allowed
                    if ($node->kind === ast\AST_NULLSAFE_PROP) {
                        $expr_type = $expr_type->nonNullableClone();
                    }

                    // Check if all types are enums
                    $has_non_enum = false;
                    foreach ($expr_type->getTypeSet() as $type) {
                        // Skip checking for null in nullsafe access
                        if ($type instanceof NullType) {
                            continue;
                        }

                        // Check if this type corresponds to an enum class
                        if ($type->isObjectWithKnownFQSEN()) {
                            $fqsen = FullyQualifiedClassName::fromType($type);
                            if ($this->code_base->hasClassWithFQSEN($fqsen)) {
                                $class = $this->code_base->getClassByFQSEN($fqsen);
                                if (!$class->isEnum()) {
                                    $has_non_enum = true;
                                    break;
                                }
                            } else {
                                // Unknown class - might be enum, don't warn
                                continue;
                            }
                        } else {
                            // Not a class type (e.g., mixed, object, etc.)
                            $has_non_enum = true;
                            break;
                        }
                    }

                    if ($has_non_enum) {
                        $this->emitIssue(
                            Issue::NonEnumPropertyInConstExpression,
                            $node->lineno,
                            $expr_type
                        );
                    }
                } catch (IssueException) {
                    // If we can't determine the type, don't emit a warning
                    // The issue will be caught during analysis phase
                }
            }
        }

        // Recursively check child nodes, but not into closures - they have their own scope
        if ($node->kind === ast\AST_CLOSURE || $node->kind === ast\AST_ARROW_FUNC) {
            return;
        }
        foreach ($node->children as $child_node) {
            $this->checkEnumPropertyAccessInConstExpr($child_node);
        }
    }

    /**
     * Check for closures, casts and first-class callables in constant expressions (PHP 8.5+ features).
     * Emits compatibility warnings if targeting PHP < 8.5.
     *
     * @param Node|string|float|int|bool|null $node
     */
    private function checkClosureInConstExpr(Node|bool|float|int|null|string $node): void
    {
        self::emitCompatibilityIssuesForConstExpr($this->code_base, $this->context, $node);
    }

    /**
     * Emits the compatibility issues for the forms of a valid constant expression that need a newer PHP version than the target:
     * closures, casts and first-class callables (PHP 8.5+).
     *
     * @param Node|string|float|int|bool|null $node
     * @internal
     */
    public static function emitCompatibilityIssuesForConstExpr(CodeBase $code_base, Context $context, Node|bool|float|int|null|string $node): void
    {
        if (!($node instanceof Node)) {
            return;
        }

        if ($node->kind === ast\AST_CLOSURE &&
            ($node->flags & ast\flags\MODIFIER_STATIC) &&
            !($node->children['uses'] ?? null)
        ) {
            if (Config::get_closest_target_php_version_id() < 80500) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::CompatibleClosureInConstExpression,
                    $node->lineno,
                    ASTReverter::toShortString($node)
                );
            }
            // Don't recurse into closures - they have their own scope
            return;
        }
        if (Config::get_closest_minimum_target_php_version_id() < 80500) {
            if ($node->kind === ast\AST_CAST) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::CompatibleCastInConstExpression,
                    $node->lineno,
                    ASTReverter::toShortString($node)
                );
            } elseif (($node->kind === ast\AST_CALL || $node->kind === ast\AST_STATIC_CALL)
                && ($node->children['args'] ?? null) instanceof Node
                && !PartialApplication::isPartialApplication($node->children['args'])
            ) {
                // Partial application (`f(?, 1)`) is PHP 8.6+ anywhere, which PhanCompatiblePartialApplication reports.
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::CompatibleFirstClassCallableInConstExpression,
                    $node->lineno,
                    ASTReverter::toShortString($node)
                );
            }
        }

        foreach ($node->children as $child_node) {
            self::emitCompatibilityIssuesForConstExpr($code_base, $context, $child_node);
        }
    }

    /**
     * This is meant to avoid causing errors in Phan where Phan expects a constant to be found.
     *
     * @param Node|string|float|int|bool|null $n
     *
     * @return void - If this doesn't throw, then $n is a valid constant AST.
     *
     * @throws InvalidArgumentException if this is not allowed in a constant expression
     * Based on zend_bool zend_is_allowed_in_const_expr from Zend/zend_compile.c
     *
     * @internal
     */
    public static function checkIsAllowedInConstExpr(Node|bool|float|int|null|string $n, int $const_expr_context): void
    {
        $invalid_node = self::findNodeNotAllowedInConstExpr($n, $const_expr_context);
        if ($invalid_node) {
            throw new InvalidArgumentException(ASTReverter::toShortString($invalid_node));
        }
    }

    /**
     * Finds the first node of $n that is not allowed in a constant expression, without the cost of throwing an exception
     * and describing the node (most of the expressions that isConstExpr() is called on are not constant expressions).
     *
     * @param Node|string|float|int|bool|null $n
     * @param 1|2 $const_expr_context
     */
    private static function findNodeNotAllowedInConstExpr(Node|bool|float|int|null|string $n, int $const_expr_context): ?Node
    {
        if (!($n instanceof Node)) {
            return null;
        }
        // PHP 8.5+ allows static closures (without use()) in constant expressions.
        // Arrow functions are not allowed. Don't recurse into the closure body.
        // Allow the valid shape regardless of target so checkClosureInConstExpr()
        // can emit the compatibility warning for < 8.5.
        if ($n->kind === ast\AST_CLOSURE) {
            if (($n->flags & ast\flags\MODIFIER_STATIC) && !($n->children['uses'] ?? null)) {
                return null;
            }
            return $n;
        }
        if ($n->kind === ast\AST_ARROW_FUNC) {
            return $n;
        }
        if (
            !\array_key_exists($n->kind, self::ALLOWED_CONST_EXPRESSION_KINDS) &&
            !(
                $const_expr_context === self::CONSTANT_EXPRESSION_IN_STATIC_VARIABLE &&
                \array_key_exists($n->kind, self::ALLOWED_CONST_EXPRESSION_KINDS_WITH_NEW)
            )
        ) {
            return $n;
        }
        if (!self::hasValidConstExprStructure($n, $const_expr_context)) {
            return $n;
        }
        foreach ($n->children as $child_node) {
            $invalid_node = self::findNodeNotAllowedInConstExpr($child_node, $const_expr_context);
            if ($invalid_node) {
                return $invalid_node;
            }
        }
        return null;
    }

    /**
     * Checks the rules of zend_compile_const_expr() for node kinds that are only allowed in some forms.
     *
     * @param 1|2 $const_expr_context
     */
    private static function hasValidConstExprStructure(Node $n, int $const_expr_context): bool
    {
        switch ($n->kind) {
            case ast\AST_CALL:
                // Only `f(...)` and `f(?, 1)` with a function name, not regular calls or dynamic function names.
                return self::isNodeOfKind($n->children['args'] ?? null, ast\AST_CALLABLE_CONVERT)
                    && (self::isNodeOfKind($n->children['expr'] ?? null, ast\AST_NAME) || self::isFoldedToLiteral($n->children['expr'] ?? null));
            case ast\AST_STATIC_CALL:
                return self::isNodeOfKind($n->children['args'] ?? null, ast\AST_CALLABLE_CONVERT)
                    && (\is_string($n->children['method'] ?? null) || self::isFoldedToLiteral($n->children['method'] ?? null))
                    && self::isClassNameAllowedInConstExpr($n->children['class'] ?? null);
            case ast\AST_NEW:
                return self::isClassNameAllowedInConstExpr($n->children['class'] ?? null)
                    && !self::isNodeOfKind($n->children['args'] ?? null, ast\AST_CALLABLE_CONVERT);
            case ast\AST_CLASS_CONST:
            case ast\AST_CLASS_NAME:
                // `static::X` and `static::class` are not allowed, and neither are dynamic class names.
                return self::isClassNameAllowedInConstExpr($n->children['class'] ?? null);
            case ast\AST_ARG_LIST:
                // "Argument unpacking in constant expressions is not supported"
                foreach ($n->children as $arg) {
                    if ($arg instanceof Node && $arg->kind === ast\AST_UNPACK) {
                        return false;
                    }
                }
                return true;
            case ast\AST_CAST:
                // "Object casts are not supported in this context" (class constants and property defaults)
                return $n->flags !== ast\flags\TYPE_OBJECT || $const_expr_context === self::CONSTANT_EXPRESSION_IN_STATIC_VARIABLE;
            default:
                return true;
        }
    }

    /**
     * @param Node|string|float|int|bool|null $n a valid constant expression
     * @return bool whether $n contains a cast, closure, first-class callable or partial application (allowed in constant expressions since PHP 8.5 or 8.6)
     */
    private static function containsConstExprFormAddedInPhp85(Node|bool|float|int|null|string $n): bool
    {
        if (!($n instanceof Node)) {
            return false;
        }
        switch ($n->kind) {
            case ast\AST_CAST:
            case ast\AST_CLOSURE:
            case ast\AST_CALL:
            case ast\AST_STATIC_CALL:
                return true;
        }
        foreach ($n->children as $child_node) {
            if (self::containsConstExprFormAddedInPhp85($child_node)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param Node|string|float|int|bool|null $n
     */
    private static function isNodeOfKind(Node|bool|float|int|null|string $n, int $kind): bool
    {
        return $n instanceof Node && $n->kind === $kind;
    }

    /**
     * @param Node|string|float|int|bool|null $class_node
     * @return bool whether $class_node is a class name that can be used in a constant expression (not `static` or an expression)
     */
    private static function isClassNameAllowedInConstExpr(Node|bool|float|int|null|string $class_node): bool
    {
        if (\is_string($class_node)) {
            return \strcasecmp($class_node, 'static') !== 0;
        }
        if ($class_node instanceof Node && $class_node->kind === ast\AST_NAME) {
            return \is_string($class_node->children['name']) && \strcasecmp($class_node->children['name'], 'static') !== 0;
        }
        // e.g. `new ('std' . 'Class')`, which PHP evaluates at compile time
        return self::isFoldedToLiteral($class_node);
    }

    /**
     * @param Node|string|float|int|bool|null $n
     * @return bool whether PHP evaluates $n to a value at compile time: a literal, or operators, arrays and offsets of literals
     * (e.g. `'str' . 'len'`, `['stdClass'][0]`), or `Name::class`.
     * Constants such as PHP_VERSION are not evaluated there.
     */
    private static function isFoldedToLiteral(Node|bool|float|int|null|string $n): bool
    {
        if (!($n instanceof Node)) {
            return $n !== null;
        }
        switch ($n->kind) {
            case ast\AST_CLASS_NAME:
                return self::isNodeOfKind($n->children['class'], ast\AST_NAME) && self::isClassNameAllowedInConstExpr($n->children['class']);
            case ast\AST_BINARY_OP:
            case ast\AST_UNARY_OP:
            case ast\AST_CONDITIONAL:
            case ast\AST_DIM:
            case ast\AST_ARRAY:
            case ast\AST_ARRAY_ELEM:
                foreach ($n->children as $child_node) {
                    if ($child_node !== null && !self::isFoldedToLiteral($child_node)) {
                        return false;
                    }
                }
                return true;
            default:
                return false;
        }
    }

    /**
     * @param Node|string|float|int|bool|null $n
     * @param 1|2 $const_expr_context
     * @param string &$error_message $error_message @phan-output-reference
     * @return bool - If true, then $n is a valid constant AST.
     */
    public static function isConstExpr(Node|bool|float|int|null|string $n, int $const_expr_context, string &$error_message = ''): bool
    {
        $invalid_node = self::findNodeNotAllowedInConstExpr($n, $const_expr_context);
        if (!$invalid_node) {
            return true;
        }
        if (\func_num_args() >= 3) {
            // Only describe the node for callers that use the message.
            $error_message = ASTReverter::toShortString($invalid_node);
        }
        return false;
    }

    protected const ALLOWED_NON_VARIABLE_EXPRESSION_KINDS = [
        // Contains everything from ALLOWED_CONST_EXPRESSION_KINDS
        ast\AST_ARRAY_ELEM => true,
        ast\AST_ARRAY => true,
        ast\AST_BINARY_OP => true,
        ast\AST_CLASS_CONST => true,
        ast\AST_CLASS_NAME => true,
        ast\AST_CONDITIONAL => true,
        ast\AST_CONST => true,
        ast\AST_DIM => true,
        ast\AST_MAGIC_CONST => true,
        ast\AST_NAME => true,
        ast\AST_NULLSAFE_PROP => true,
        ast\AST_PROP => true,
        ast\AST_UNARY_OP => true,

        // In addition to expressions where the real type can be statically inferred (assuming types of child nodes were correctly inferred)
        ast\AST_ARG_LIST => true,
        ast\AST_CALL => true,
        ast\AST_CLONE => true,
        ast\AST_EMPTY => true,
        ast\AST_ISSET => true,
        ast\AST_NEW => true,
        ast\AST_PRINT => true,
        ast\AST_SHELL_EXEC => true,
        ast\AST_STATIC_CALL => true,
        ast\AST_STATIC_PROP => true,
        ast\AST_UNPACK => true,

        // Stop here
        ast\AST_CLOSURE => false,
        ast\AST_CLASS => false,
    ];

    /**
     * This is meant to tell Phan expects an expression not depending on the current scope (e.g. global, loop) to be found.
     *
     * @param Node|string|float|int|bool|null $n
     *
     * @return void - If this doesn't throw, then $n is a valid constant AST.
     *
     * @throws InvalidArgumentException if this is not allowed in a constant expression
     * Based on zend_bool zend_is_allowed_in_const_expr from Zend/zend_compile.c
     *
     * @internal
     */
    private static function checkIsNonVariableExpression(Node|bool|float|int|null|string $n): void
    {
        if (!($n instanceof Node)) {
            return;
        }
        $value = self::ALLOWED_NON_VARIABLE_EXPRESSION_KINDS[$n->kind] ?? null;
        if ($value === true) {
            foreach ($n->children as $child_node) {
                self::checkIsNonVariableExpression($child_node);
            }
            return;
        }
        if ($value !== false) {
            throw new InvalidArgumentException();
        }
        // Skip checking child nodes for anonymous classes, closures
    }

    /**
     * @param Node|string|float|int|bool|null $n
     * @return bool - If true, then the inferred type for $n does not depend on the current scope, but isn't necessarily constant (e.g. static method invocation in loop, global)
     */
    public static function isNonVariableExpr(Node|bool|float|int|null|string $n): bool
    {
        try {
            self::checkIsNonVariableExpression($n);
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}

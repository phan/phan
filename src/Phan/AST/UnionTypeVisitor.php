<?php

declare(strict_types=1);

namespace Phan\AST;

use AssertionError;
use ast;
use ast\Node;
use Closure;
use Exception;
use Phan\Analysis\ArgumentType;
use Phan\Analysis\AssignedPropertyIntersectionTypes;
use Phan\Analysis\PropertyWrites;
use Phan\Analysis\AssignOperatorFlagVisitor;
use Phan\Analysis\BinaryOperatorFlagVisitor;
use Phan\Analysis\BlockExitStatusChecker;
use Phan\Analysis\ConditionVisitor;
use Phan\Analysis\CorrelatedDefinedness;
use Phan\Analysis\LoopCarriedVariables;
use Phan\Analysis\NegatedConditionVisitor;
use Phan\Analysis\PHPVersionGuard;
use Phan\AST\Visitor\Element;
use Phan\CodeBase;
use Phan\Config;
use Phan\Debug;
use Phan\Exception\CodeBaseException;
use Phan\Exception\EmptyFQSENException;
use Phan\Exception\FQSENException;
use Phan\Exception\InvalidFQSENException;
use Phan\Exception\IssueException;
use Phan\Exception\NodeException;
use Phan\Exception\RecursionDepthException;
use Phan\Exception\UnanalyzableException;
use Phan\Exception\UnanalyzableMagicPropertyException;
use Phan\Issue;
use Phan\IssueFixSuggester;
use Phan\Language\Context;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\ClassConstant;
use Phan\Language\Element\Flags;
use Phan\Language\Element\Func;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Element\Method;
use Phan\Language\Element\Property;
use Phan\Language\Element\Variable;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedFunctionLikeName;
use Phan\Language\FQSEN\FullyQualifiedFunctionName;
use Phan\Language\FQSEN\FullyQualifiedGlobalStructuralElement;
use Phan\Language\FQSEN\FullyQualifiedMethodName;
use Phan\Language\Scope\BranchScope;
use Phan\Language\Scope\GlobalScope;
use Phan\Language\Type;
use Phan\Language\Type\ArrayShapeType;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\BoolType;
use Phan\Language\Type\CallableType;
use Phan\Language\Type\ClassStringType;
use Phan\Language\Type\ClosureType;
use Phan\Language\Type\FalseType;
use Phan\Language\Type\FloatType;
use Phan\Language\Type\GenericArrayInterface;
use Phan\Language\Type\GenericArrayType;
use Phan\Language\Type\IntersectionType;
use Phan\Language\Type\IntType;
use Phan\Language\Type\IterableType;
use Phan\Language\Type\ListType;
use Phan\Language\Type\LiteralIntType;
use Phan\Language\Type\LiteralStringType;
use Phan\Language\Type\MixedType;
use Phan\Language\Type\NeverType;
use Phan\Language\Type\NonEmptyMixedType;
use Phan\Language\Type\NullType;
use Phan\Language\Type\ObjectType;
use Phan\Language\Type\SelfType;
use Phan\Language\Type\StdClassShapeType;
use Phan\Language\Type\StaticOrSelfType;
use Phan\Language\Type\StaticType;
use Phan\Language\Type\StringType;
use Phan\Language\Type\TemplateType;
use Phan\Language\Type\TrueType;
use Phan\Language\Type\VoidType;
use Phan\Language\UnionType;
use Phan\Language\UnionTypeBuilder;
use Phan\Library\StringUtil;
use Phan\Plugin\ConfigPluginSet;
use TypeError;

use function is_scalar;
use function is_string;

/**
 * Determines the UnionType associated with a given node.
 *
 * @see UnionTypeVisitor::unionTypeFromNode()
 *
 * @phan-file-suppress PhanPartialTypeMismatchArgument node is complicated
 * @phan-file-suppress PhanPartialTypeMismatchArgumentInternal node is complicated
 * @phan-file-suppress PhanPluginDescriptionlessCommentOnPublicMethod
 * @method UnionType __invoke(Node $node)
 */
class UnionTypeVisitor extends AnalysisVisitor
{
    /**
     * If an dynamic unpacked array has more elements than this, then give up on building up the union type
     */
    private const ARRAY_UNPACK_COUNT_THRESHOLD = 20;

    /**
     * @var bool
     * Set to true to cause loggable issues to be thrown
     * instead of emitted as issues to the log.
     */
    private $should_catch_issue_exception = false;

    /**
     * @param CodeBase $code_base
     * The code base within which we're operating
     *
     * @param Context $context
     * The context of the parser at the node for which we'd
     * like to determine a type
     *
     * @param bool $should_catch_issue_exception
     * Set to true to cause loggable issues to be thrown
     * instead of emitted as issues to the log.
     */
    public function __construct(
        CodeBase $code_base,
        Context $context,
        bool $should_catch_issue_exception = true
    ) {
        // Inlined to be more efficient.
        // parent::__construct($code_base, $context);
        $this->code_base = $code_base;
        $this->context = $context;

        $this->should_catch_issue_exception =
            $should_catch_issue_exception;
    }

    /**
     * @var bool true while the operand of `isset()` or `empty()` is being read to check the condition for redundancy.
     * A string offset that is not an integer is not an error there: `isset($s['x'])` is false and `empty($s['x'])` is true.
     * (Indexing an object that is not an ArrayAccess throws there as well, so other issues are still reported)
     */
    public static $is_reading_isset_or_empty_operand = false;

    /**
     * @param CodeBase $code_base
     * The code base within which we're operating
     *
     * @param Context $context
     * The context of the parser at the node for which we'd
     * like to determine a type
     *
     * @param Node|string|bool|int|float|null $node
     * The node for which we'd like to determine its type
     *
     * @param bool $should_catch_issue_exception
     * Set to true to cause loggable issues to be thrown
     * instead
     *
     * @return UnionType
     * The UnionType associated with the given node
     * in the given Context within the given CodeBase
     *
     * @throws IssueException
     * If $should_catch_issue_exception is false an IssueException may
     * be thrown for optional issues.
     */
    public static function unionTypeFromNode(
        CodeBase $code_base,
        Context $context,
        Node|bool|float|int|null|string $node,
        bool $should_catch_issue_exception = true
    ): UnionType {
        if (!($node instanceof Node)) {
            if ($node === null) {
                // NOTE: Parameter default checks expect this to return empty
                return UnionType::empty();
            }
            return Type::fromObject($node)->asRealUnionType();
        }
        $node_id = \spl_object_id($node);

        $cached_union_type = $context->getUnionTypeOfNodeIfCached($node_id, $should_catch_issue_exception);
        if ($cached_union_type !== null) {
            return $cached_union_type;
        }

        if ($should_catch_issue_exception) {
            try {
                $union_type = (new self(
                    $code_base,
                    $context,
                    true
                ))->{Element::VISIT_LOOKUP_TABLE[$node->kind] ?? 'visit'}($node);
                $context->setCachedUnionTypeOfNode($node_id, $union_type, true);
                return $union_type;
            } catch (IssueException $exception) {
                Issue::maybeEmitInstance(
                    $code_base,
                    $context,
                    $exception->getIssueInstance()
                );
                return UnionType::empty();
            }
        }

        $union_type = (new self(
            $code_base,
            $context,
            false
        ))->{Element::VISIT_LOOKUP_TABLE[$node->kind] ?? 'visit'}($node);

        $context->setCachedUnionTypeOfNode($node_id, $union_type, false);
        return $union_type;
    }

    /**
     * Default visitor for node kinds that do not have
     * an overriding method
     *
     * @param Node $node (@phan-unused-param)
     * An AST node we'd like to determine the UnionType
     * for
     *
     * @return UnionType
     * The set of types associated with the given node
     */
    public function visit(Node $node): UnionType
    {
        /*
        throw new NodeException($node,
            'Visitor not implemented for node of type '
            . Debug::nodeName($node)
        );
        */
        return UnionType::empty();
    }

    /**
     * Visit a node with kind `\ast\AST_POST_INC`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitPostInc(Node $node): UnionType
    {
        // Real types aren't certain, since this doesn't throw even for object or array types
        // TODO: Check if union type is sane (string/int)
        return self::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node->children['var'],
            $this->should_catch_issue_exception
        )->asNonLiteralType();
    }

    /**
     * Visit a node with kind `\ast\AST_POST_DEC`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitPostDec(Node $node): UnionType
    {
        // Real types aren't certain, since this doesn't throw even for object or array types
        // TODO: Check if union type is sane (string/int)
        return self::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node->children['var'],
            $this->should_catch_issue_exception
        )->asNonLiteralType();
    }

    /**
     * Visit a node with kind `\ast\AST_PRE_DEC`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitPreDec(Node $node): UnionType
    {
        // Real types aren't certain, since this doesn't throw even for object or array types
        // TODO: Check if union type is sane (string/int)
        return self::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node->children['var'],
            $this->should_catch_issue_exception
        )->asNonLiteralType()->getTypeAfterIncOrDec();
    }

    /**
     * Visit a node with kind `\ast\AST_PRE_INC`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     *
     * TODO: in PostOrderAnalysisVisitor, set the type to unknown for ++/--
     */
    public function visitPreInc(Node $node): UnionType
    {
        // Real types aren't certain, since this doesn't throw even for object or array types
        // TODO: Check if union type is sane (string/int)
        return self::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node->children['var'],
            $this->should_catch_issue_exception
        )->asNonLiteralType()->getTypeAfterIncOrDec();
    }

    /**
     * Visit a node with kind `\ast\AST_CLONE`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitClone(Node $node): UnionType
    {
        // Phan checks elsewhere if union type is sane (Any object type)
        $type = self::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node->children['expr'],
            $this->should_catch_issue_exception
        )->objectTypes();
        if ($type->isEmpty()) {
            return ObjectType::instance(false)->asRealUnionType();
        }
        $type = $type->nonNullableClone();
        if (!$type->hasRealTypeSet()) {
            $type = $type->withRealTypeSet([ObjectType::instance(false)]);
        }
        return $type;
    }

    /**
     * Visit a node with kind `\ast\AST_EMPTY`
     *
     * @param Node $node (@phan-unused-param)
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitEmpty(Node $node): UnionType
    {
        return BoolType::instance(false)->asRealUnionType();
    }

    /**
     * Visit a node with kind `\ast\AST_ISSET`
     *
     * @param Node $node (@phan-unused-param)
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitIsset(Node $node): UnionType
    {
        return BoolType::instance(false)->asRealUnionType();
    }

    /**
     * Visit a node with kind `\ast\AST_INCLUDE_OR_EVAL`
     *
     * @param Node $node (@phan-unused-param)
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitIncludeOrEval(Node $node): UnionType
    {
        // require() can return arbitrary objects. Lets just
        // say that we don't know what it is and move on
        return UnionType::empty();
    }

    private static function literalIntUnionType(int $value): UnionType
    {
        return LiteralIntType::instanceForValue($value, false)->asRealUnionType();
    }

    private static function literalStringUnionType(string $value): UnionType
    {
        return LiteralStringType::instanceForValue($value, false)->asRealUnionType();
    }

    public const MAGIC_CONST_NAME_MAP = [
        ast\flags\MAGIC_LINE => '__LINE__',
        ast\flags\MAGIC_FILE => '__FILE__',
        ast\flags\MAGIC_DIR => '__DIR__',
        ast\flags\MAGIC_NAMESPACE => '__NAMESPACE__',
        ast\flags\MAGIC_FUNCTION => '__FUNCTION__',
        ast\flags\MAGIC_METHOD => '__METHOD__',
        ast\flags\MAGIC_CLASS => '__CLASS__',
        ast\flags\MAGIC_TRAIT => '__TRAIT__',
    ];

    private function warnAboutUndeclaredMagicConstant(Node $node, string $details): void
    {
        $this->emitIssue(
            Issue::UndeclaredMagicConstant,
            $node->lineno,
            self::MAGIC_CONST_NAME_MAP[$node->flags],
            $details
        );
    }

    /**
     * Visit a node with kind `\ast\AST_MAGIC_CONST`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitMagicConst(Node $node): UnionType
    {
        $flags = $node->flags;
        switch ($flags) {
            case ast\flags\MAGIC_CLASS:
                if ($this->context->isInClassScope()) {
                    // Works in classes, traits, and interfaces
                    return self::literalStringUnionType(\ltrim($this->context->getClassFQSEN()->__toString(), '\\'));
                }
                $this->warnAboutUndeclaredMagicConstant($node, 'used outside of classlike');
                break;
            case ast\flags\MAGIC_FUNCTION:
                if ($this->context->isInFunctionLikeScope()) {
                    $fqsen = $this->context->getFunctionLikeFQSEN();
                    if ($fqsen instanceof FullyQualifiedMethodName) {
                        // For NS\MyClass::methodName, return 'methodName'
                        $value = $fqsen->getName();
                    } else {
                        if ($fqsen->isClosure()) {
                            $this->emitIssue(
                                Issue::SuspiciousMagicConstant,
                                $node->lineno,
                                '__FUNCTION__',
                                "used inside of a closure instead of a function/method - the value is always '{closure}'"
                            );
                            $value = '{closure}';
                        } else {
                            // For \NS\my_function, return 'NS\my_function'.
                            $value = \ltrim($fqsen->__toString(), '\\');
                        }
                    }
                    return self::literalStringUnionType($value);
                }
                $hook_scope = $this->context->getScope()->getPropertyHookScopeOrNull();
                if ($hook_scope) {
                    // In a property hook, e.g. '$prop::get'
                    return self::literalStringUnionType('$' . $hook_scope->getHookPropertyFQSEN()->getName() . '::' . $hook_scope->getHookName());
                }
                $this->warnAboutUndeclaredMagicConstant($node, 'used outside of functionlike');
                break;
            case ast\flags\MAGIC_METHOD:
                if ($this->context->isInFunctionLikeScope()) {
                    // Emits method or function FQSEN.
                    $fqsen = $this->context->getFunctionLikeFQSEN();
                    if (!$fqsen instanceof FullyQualifiedMethodName) {
                        $this->emitIssue(
                            Issue::SuspiciousMagicConstant,
                            $node->lineno,
                            '__METHOD__',
                            'used inside of a function/closure instead of a method'
                        );
                    }
                    return self::literalStringUnionType($fqsen->isClosure() ? '{closure}' : \ltrim($fqsen->__toString(), '\\'));
                }
                $hook_scope = $this->context->getScope()->getPropertyHookScopeOrNull();
                if ($hook_scope) {
                    // In a property hook, e.g. 'NS\MyClass::$prop::get'
                    $property_fqsen = $hook_scope->getHookPropertyFQSEN();
                    return self::literalStringUnionType(
                        \ltrim($property_fqsen->getFullyQualifiedClassName()->__toString(), '\\') . '::$' . $property_fqsen->getName() . '::' . $hook_scope->getHookName()
                    );
                }
                $this->warnAboutUndeclaredMagicConstant($node, 'used outside of a functionlike');
                break;
            case ast\flags\MAGIC_DIR:
                return self::literalStringUnionType(\dirname(Config::projectPath($this->context->getFile())));
            case ast\flags\MAGIC_FILE:
                return self::literalStringUnionType(Config::projectPath($this->context->getFile()));
            case ast\flags\MAGIC_LINE:
                return self::literalIntUnionType($node->lineno);
            case ast\flags\MAGIC_NAMESPACE:
                return self::literalStringUnionType(\ltrim($this->context->getNamespace(), '\\'));
            case ast\flags\MAGIC_TRAIT:
                // TODO: Could check if in trait, low importance.
                if (!$this->context->isInClassScope()) {
                    $this->warnAboutUndeclaredMagicConstant($node, 'used outside of a trait');
                    break;
                }
                $fqsen = $this->context->getClassFQSEN();
                if ($this->code_base->hasClassWithFQSEN($fqsen)) {
                    if (!$this->code_base->getClassByFQSEN($fqsen)->isTrait()) {
                        $this->warnAboutUndeclaredMagicConstant($node, 'used in a classlike that wasn\'t a trait');
                        break;
                    }
                }
                return self::literalStringUnionType(\ltrim($this->context->getClassFQSEN()->__toString(), '\\'));
            default:
                return StringType::instance(false)->asPHPDocUnionType();
        }

        return self::literalStringUnionType('');
    }

    /**
     * Visit a node with kind `\ast\AST_ASSIGN_REF`
     * @see self::visitAssign()
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitAssignRef(Node $node): UnionType
    {
        // TODO: Is there any way this should differ from analysis
        // (e.g. should subsequent assignments affect the right-hand Node?)
        return $this->visitAssign($node);
    }

    /**
     * Visit a node with kind `\ast\AST_SHELL_EXEC`
     *
     * @param Node $node (@phan-unused-param)
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitShellExec(Node $node): UnionType
    {
        return StringType::instance(true)->asRealUnionType();
    }

    /**
     * @throws IssueException if the parent type could not be resolved
     */
    public static function findParentType(Context $context, CodeBase $code_base): ?Type
    {
        if (!$context->isInClassScope()) {
            throw new IssueException(
                Issue::fromType(Issue::ContextNotObject)(
                    $context->getFile(),
                    $context->getLineNumberStart(),
                    ['parent']
                )
            );
        }
        $class = $context->getClassInScope($code_base);

        $parent_type_option = $class->getParentTypeOption();
        if ($parent_type_option->isDefined()) {
            return $parent_type_option->get();
        }

        // Using `parent` in a class or interface without a parent is always invalid.
        // Doing this in a trait may or not be valid.
        if (!$class->isTrait()) {
            Issue::maybeEmit(
                $code_base,
                $context,
                Issue::ParentlessClass,
                $context->getLineNumberStart(),
                (string)$class->getFQSEN()
            );
        }

        return null;
    }

    /**
     * Visit a node with kind `\ast\AST_NAME`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitName(Node $node): UnionType
    {
        $name = $node->children['name'];
        try {
            if ($node->flags & \ast\flags\NAME_NOT_FQ) {
                if (\strcasecmp('parent', $name) === 0) {
                    $parent_type = self::findParentType($this->context, $this->code_base);
                    return $parent_type ? $parent_type->asRealUnionType() : UnionType::empty();
                }

                return self::typeFromNotFullyQualifiedName($name, $this->context, $this->code_base)->asRealUnionType();
            }

            if ($node->flags & \ast\flags\NAME_RELATIVE) {  // $x = new namespace\Foo();
                $name = \rtrim($this->context->getNamespace(), '\\') . '\\' . $name;
                return Type::fromFullyQualifiedString(
                    $name
                )->asRealUnionType();
            }
            // Sometimes 0 for a fully qualified name?

            return Type::fromFullyQualifiedString(
                '\\' . $name
            )->asRealUnionType();
        } catch (FQSENException $e) {
            $this->emitIssue(
                $e instanceof EmptyFQSENException ? Issue::EmptyFQSENInClasslike : Issue::InvalidFQSENInClasslike,
                $node->lineno,
                $e->getFQSEN()
            );
            return UnionType::empty();
        }
    }

    /**
     * Visit a node with kind `\ast\AST_TYPE`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     *
     * @throws AssertionError if the type flags were unknown
     */
    public function visitType(Node $node): UnionType
    {
        switch ($node->flags) {
            case \ast\flags\TYPE_ARRAY:
                return ArrayType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_BOOL:
                return BoolType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_CALLABLE:
                return CallableType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_DOUBLE:
                return FloatType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_ITERABLE:
                return IterableType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_LONG:
                return IntType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_NULL:
                return NullType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_OBJECT:
                return ObjectType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_STRING:
                return StringType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_VOID:
                return VoidType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_FALSE:
                return FalseType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_TRUE:
                return TrueType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_STATIC:
                return StaticType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_MIXED:
                return MixedType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_NEVER:
                return NeverType::instance(false)->asRealUnionType();
            default:
                \Phan\Debug::printNode($node);
                throw new AssertionError("All flags must match. Found ($node->flags) "
                    . Debug::astFlagDescription($node->flags ?? 0, $node->kind));
        }
    }

    /**
     * Visit a node with kind `\ast\AST_TYPE_INTERSECTION`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     *
     * @throws AssertionError if the type flags were unknown
     */
    public function visitTypeIntersection(Node $node): UnionType
    {
        // TODO: Validate that there aren't any duplicates
        if (\count($node->children) === 1) {
            // Might be possible due to the polyfill in the future.
            // @phan-suppress-next-line PhanTypeMismatchArgumentNullable
            return $this->__invoke($node->children[0]);
        }
        $types = [];
        foreach ($node->children as $c) {
            if (!$c instanceof Node) {
                throw new AssertionError("Saw non-node in union type");
            }
            $kind = $c->kind;
            if ($kind === ast\AST_TYPE) {
                $types[] = $this->visitType($c);
            } elseif ($kind === ast\AST_NAME) {
                $this->warnAboutReservedNameInType($c);
                if ($this->context->getScope()->isInTraitScope()) {
                    $name = \strtolower($c->children['name']);
                    if ($name === 'self') {
                        $types[] = SelfType::instance(false)->asRealUnionType();
                        continue;
                    } elseif ($name === 'static') {
                        $types[] = StaticType::instance(false)->asRealUnionType();
                        continue;
                    }
                }
                $name_type = $this->visitName($c);
                if ($name_type->typeCount() !== 1) {
                    // E.g. `parent` in a trait or outside of a class can't be resolved to a single type.
                    continue;
                }
                $types[] = $name_type;
            } else {
                throw new AssertionError("Expected intersection type to be composed of types and names");
            }
        }
        if (!$types) {
            return UnionType::empty();
        }
        $result = [IntersectionType::createFromTypes($types, $this->code_base, $this->context)];
        return UnionType::of($result, $result);
    }

    /**
     * Visit a node with kind `\ast\AST_TYPE_UNION`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     *
     * @throws AssertionError if the type flags were unknown
     */
    public function visitTypeUnion(Node $node): UnionType
    {
        // TODO: Validate that there aren't any duplicates
        if (\count($node->children) === 1) {
            // Might be possible due to the polyfill in the future.
            // @phan-suppress-next-line PhanTypeMismatchArgumentNullable
            return $this->__invoke($node->children[0]);
        }
        $types = [];
        foreach ($node->children as $c) {
            if (!$c instanceof Node) {
                throw new AssertionError("Saw non-node in union type");
            }
            $kind = $c->kind;
            if ($kind === ast\AST_TYPE) {
                $types[] = $this->visitType($c);
            } elseif ($kind === ast\AST_NAME) {
                $this->warnAboutReservedNameInType($c);
                if ($this->context->getScope()->isInTraitScope()) {
                    $name = \strtolower($c->children['name']);
                    if ($name === 'self') {
                        $types[] = SelfType::instance(false)->asRealUnionType();
                        continue;
                    } elseif ($name === 'static') {
                        $types[] = StaticType::instance(false)->asRealUnionType();
                        continue;
                    }
                }
                $types[] = $this->visitName($c);
            } elseif ($kind === ast\AST_TYPE_INTERSECTION) {
                $types[] = $this->visitTypeIntersection($c);
            } else {
                throw new AssertionError("Expected union type to be composed of types and names but got " . Debug::nodeName($c));
            }
        }
        $result = [];
        foreach ($types as $union_type) {
            foreach ($union_type->getTypeSet() as $type) {
                $result[] = $type;
            }
        }

        // Check for redundant boolean type combinations (issue #4705)
        $this->checkRedundantBoolCombinations($result, $node->lineno);

        return UnionType::of($result, $result);
    }

    /**
     * Check for redundant boolean type combinations in union types
     * @param list<Type> $types
     * @param int $lineno
     */
    private function checkRedundantBoolCombinations(array $types, int $lineno): void
    {
        $has_bool = false;
        $has_true = false;
        $has_false = false;

        foreach ($types as $type) {
            if ($type instanceof BoolType && !($type instanceof TrueType) && !($type instanceof FalseType)) {
                $has_bool = true;
            } elseif ($type instanceof TrueType) {
                $has_true = true;
            } elseif ($type instanceof FalseType) {
                $has_false = true;
            }
        }

        // Create a string representation of the union type for error messages
        $type_string = UnionType::of($types, $types)->__toString();

        // Check for bool|true
        if ($has_bool && $has_true) {
            $this->emitIssue(
                Issue::RedundantBoolAndTrueInUnion,
                $lineno,
                $type_string
            );
        }

        // Check for bool|false
        if ($has_bool && $has_false) {
            $this->emitIssue(
                Issue::RedundantBoolAndFalseInUnion,
                $lineno,
                $type_string
            );
        }

        // Check for true|false (when bool is not present)
        if (!$has_bool && $has_true && $has_false) {
            $this->emitIssue(
                Issue::RedundantTrueAndFalseInUnion,
                $lineno,
                $type_string
            );
        }
    }

    /**
     * Visit a node with kind `\ast\AST_NULLABLE_TYPE` representing
     * a nullable type such as `?string`.
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitNullableType(Node $node): UnionType
    {
        // Get the type
        // @phan-suppress-next-line PhanTypeMismatchArgumentNullable other node kinds have nullable type
        $union_type = $this->__invoke($node->children['type']);

        // Make each nullable
        return $union_type->asMappedUnionType(static function (Type $type): Type {
            return $type->withIsNullable(true);
        });
    }

    /**
     * Returns the union type from a literal value or constant expression.
     */
    public static function unionTypeFromLiteralOrConstant(CodeBase $code_base, Context $context, Node|float|int|string $node): ?UnionType
    {
        if ($node instanceof Node) {
            // TODO: There are a lot more types of expressions that have known union types that this doesn't handle.
            // Maybe callers should call something else if this fails (e.g. it's useful for them to know if an expression becomes a string)
            if (\in_array($node->kind, [\ast\AST_CONST, \ast\AST_CLASS_CONST, \ast\AST_CLASS_NAME], true)) {
                try {
                    return UnionTypeVisitor::unionTypeFromNode($code_base, $context, $node, false);
                } catch (IssueException) {
                    return null;
                }
            }
            $result = (new ContextNode($code_base, $context, $node))->getEquivalentPHPValue(ContextNode::RESOLVE_DEFAULT, false);

            if ($result instanceof Node) {
                return null;
            }
            // XXX This isn't 100% accurate for constants that can have different definitions based on the environment, etc.
            return Type::fromObjectExtended($result)->asRealUnionType();
        }
        // Otherwise, this is an int/float/string.
        return Type::fromObject($node)->asRealUnionType();
    }

    /**
     * Emits PhanReservedClassName for a type that php rejects because of a reserved name:
     * `\self`, `\static` (php: "'\self' is an invalid class name") and `Foo\int` (php: 'Cannot use "Foo\int" as a type name as it is reserved').
     *
     * @param Node $node a node of kind AST_NAME in a type
     */
    private function warnAboutReservedNameInType(Node $node): void
    {
        $name = $node->children['name'];
        if (!\is_string($name)) {
            return;
        }
        $is_qualified = \str_contains($name, '\\');
        if ($node->flags === ast\flags\NAME_NOT_FQ && !$is_qualified) {
            return;
        }
        $prefix = $node->flags === ast\flags\NAME_FQ ? '\\' : ($node->flags === ast\flags\NAME_RELATIVE ? 'namespace\\' : '');
        if (!$is_qualified) {
            // `\self`, `\parent`, `\static`.
            // (php accepts `namespace\self` and `namespace\parent` as types, and `\int` is reported as an undeclared class)
            if ($node->flags === ast\flags\NAME_FQ && \in_array(\strtolower($name), ['self', 'parent', 'static'], true)) {
                $this->emitIssue(Issue::ReservedClassName, $node->lineno, $prefix . $name, 'a qualified class name');
            }
            return;
        }
        if (FullyQualifiedClassName::isReservedName($name)) {
            $this->emitIssue(Issue::ReservedClassName, $node->lineno, $prefix . $name, 'a type name');
        }
    }

    /**
     * Returns the union type from a type in a parameter/return signature of a function-like.
     * This preserves `self` and `static`
     */
    public function fromTypeInSignature(Node $node): UnionType
    {
        $is_nullable = $node->kind === ast\AST_NULLABLE_TYPE;
        if ($is_nullable) {
            $node = $node->children['type'];
            if (!$node instanceof Node) {
                // Work around bug (in polyfill parser?)
                return UnionType::empty();
            }
        }
        $kind = $node->kind;
        if ($kind === ast\AST_TYPE) {
            $result = $this->visitType($node);
        } elseif ($kind === ast\AST_NAME) {
            $this->warnAboutReservedNameInType($node);
            if ($this->context->getScope()->isInTraitScope()) {
                $name = \strtolower($node->children['name']);
                if ($name === 'self') {
                    return SelfType::instance($is_nullable)->asRealUnionType();
                } elseif ($name === 'static') {
                    return StaticType::instance($is_nullable)->asRealUnionType();
                }
            }
            $result = $this->visitName($node);
        } elseif ($kind === ast\AST_TYPE_UNION) {
            $result = $this->visitTypeUnion($node);
        } elseif ($kind === ast\AST_TYPE_INTERSECTION) {
            $result = $this->visitTypeIntersection($node);
        } else {
            throw new AssertionError("Expected a type, union type, intersection type, or a name in the signature: node: " . Debug::nodeToString($node));
        }
        if ($is_nullable) {
            return $result->nullableClone();
        }
        return $result;
    }

    /**
     * Checks if a condition node or literal value is unconditionally truthy or falsy.
     */
    public static function checkCondUnconditionalTruthiness(Node|float|int|string|null $cond): ?bool
    {
        if ($cond instanceof Node) {
            if ($cond->kind === \ast\AST_CONST) {
                switch (\strtolower($cond->children['name']->children['name'] ?? '')) {
                    case 'true':
                        return true;
                    case 'false':
                        return false;
                    case 'null':
                        return false;
                    default:
                        // Could add heuristics based on internal/user-defined constant values, but that is unreliable.
                        // (E.g. feature flags for an extension may be true or false, depending on the environment)
                        // (and Phan doesn't store constant values for user-defined constants, only the types)
                        return null;
                }
            }
            return null;
        }
        // Otherwise, this is an int/float/string.
        // Use the exact same truthiness rules as PHP to check if the conditional is truthy.
        // (e.g. "0" and 0.0 and '' are false)
        return (bool)$cond;
    }

    /**
     * Visit a node with kind `\ast\AST_CONDITIONAL`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitConditional(Node $node): UnionType
    {
        $cond_node = $node->children['cond'];
        $cond_truthiness = self::checkCondUnconditionalTruthiness($cond_node);
        // For the shorthand $a ?: $b, the cond node will be the truthy value.
        // Note: an ast node will never be null(can be unset), it will be a const AST node with the name null.
        $true_node = $node->children['true'] ?? $cond_node;
        $false_node = $node->children['false'];

        // Rarely, a conditional will always be true or always be false.
        if ($cond_truthiness !== null) {
            // TODO: Add no-op checks in another PR, if they don't already exist for conditional.
            if ($cond_truthiness) {
                // The condition is unconditionally true
                return UnionTypeVisitor::unionTypeFromNode(
                    $this->code_base,
                    $this->context,
                    $true_node,
                    $this->should_catch_issue_exception
                );
            } else {
                // The condition is unconditionally false

                // Add the type for the 'false' side
                return UnionTypeVisitor::unionTypeFromNode(
                    $this->code_base,
                    $this->context,
                    $node->children['false'],
                    $this->should_catch_issue_exception
                );
            }
        }
        if ($true_node !== $cond_node) {
            // Visit the condition to check for undefined variables.
            UnionTypeVisitor::unionTypeFromNode(
                $this->code_base,
                $this->context,
                $cond_node,
                $this->should_catch_issue_exception
            );
        }
        // TODO: emit no-op if $cond_node is a literal, such as `if (2)`
        // - Also note that some things such as `true` and `false` are \ast\AST_NAME nodes.

        // A side that cannot run on any targeted PHP version (e.g. in `PHP_VERSION_ID < 80000 ? each($a) : null`)
        // is still part of the type, but its issues are not reported.
        $version_guard = PHPVersionGuard::evaluate($this->code_base, $this->context, $cond_node);
        if ($cond_node instanceof Node) {
            $base_context = $this->context;
            // TODO: Use different contexts and merge those, in case there were assignments or assignments by reference in both sides of the conditional?
            // Reuse the BranchScope (sort of unintuitive). The ConditionVisitor returns a clone and doesn't modify the original.
            $base_context_scope = $this->context->getScope();
            if ($base_context_scope instanceof GlobalScope) {
                $base_context = $base_context->withScope(new BranchScope($base_context_scope));
            }
            // Doesn't seem to be necessary to run BlockAnalysisVisitor
            // $base_context = (new BlockAnalysisVisitor($this->code_base, $base_context))->__invoke($cond_node);
            $true_context = (new ConditionVisitor(
                $this->code_base,
                isset($node->children['true']) ? $base_context : $this->context  // special case: $c = (($d = foo()) ?: 'fallback')
            ))->__invoke($cond_node);
            $false_context = (new NegatedConditionVisitor(
                $this->code_base,
                $base_context
            ))->__invoke($cond_node);

            if (!isset($node->children['true'])) {
                $true_type = $this->unionTypeOfConditionalSide($true_context, $true_node, $version_guard === false);

                $false_type = $this->unionTypeOfConditionalSide($false_context, $false_node, $version_guard === true);
                if ($false_node instanceof Node && BlockExitStatusChecker::willUnconditionallyThrowOrReturn($false_node, $this->code_base, $false_context)) {
                    return $true_type->nonFalseyClone();
                }

                $true_type_is_empty = $true_type->isEmpty();
                if (!$false_type->isEmpty()) {
                    // E.g. `foo() ?: 2` where foo is nullable or possibly false.
                    if ($true_type->containsFalsey()) {
                        $true_type = $true_type->nonFalseyClone();
                    }
                }

                // Add the type for the 'true' side to the 'false' side
                $union_type = $true_type->withUnionType($false_type);

                // If one side has an unknown type but the other doesn't
                // we can't let the unseen type get erased. Unfortunately,
                // we need to add 'mixed' in so that we know it could be
                // anything at all.
                //
                // See Issue #104
                if ($true_type_is_empty xor $false_type->isEmpty()) {
                    $union_type = $union_type->withType(
                        MixedType::instance(false)
                    );
                }

                return $union_type;
            }
        } else {
            $true_context = $this->context;
            $false_context = $this->context;
        }
        // Postcondition: This is (cond_expr) ? (true_expr) : (false_expr)

        $true_type = $this->unionTypeOfConditionalSide($true_context, $true_node, $version_guard === false);

        $false_type = $this->unionTypeOfConditionalSide($false_context, $node->children['false'], $version_guard === true);
        if ($false_type->isNeverType()) {
            return $true_type;
        }
        if ($true_type->isNeverType()) {
            return $false_type;
        }

        // Add the type for the 'true' side to the 'false' side
        $union_type = $true_type->withUnionType($false_type);

        // If one side has an unknown type but the other doesn't
        // we can't let the unseen type get erased. Unfortunately,
        // we need to add 'mixed' in so that we know it could be
        // anything at all.
        //
        // See Issue #104
        if ($true_type->isEmpty() xor $false_type->isEmpty()) {
            $union_type = $union_type->withType(
                MixedType::instance(false)
            );
        }

        return $union_type;
    }

    /**
     * @param Node|string|int|float|null $node
     * @param bool $is_dead true if $node cannot run on any targeted PHP version (its issues are not reported)
     */
    private function unionTypeOfConditionalSide(Context $context, Node|string|int|float|null $node, bool $is_dead): UnionType
    {
        if (!$is_dead) {
            return UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node, $this->should_catch_issue_exception);
        }
        $was_hiding_issues = Issue::$is_hiding_issues;
        Issue::$is_hiding_issues = true;
        try {
            // Catch the IssueExceptions of this side here, while the issues are hidden: an exception would otherwise be reported by a caller.
            return UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node, true);
        } finally {
            Issue::$is_hiding_issues = $was_hiding_issues;
        }
    }

    /**
     * Visit a node with kind `\ast\AST_MATCH`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     * @suppress PhanPossiblyUndeclaredProperty
     */
    public function visitMatch(Node $node): UnionType
    {
        // TODO: Support inferring the type from the conditional
        $union_types = [];
        /**
         * Walks an arm expression in evaluation order, and records the variables that are assigned unconditionally
         * before they are read (in $assigned), and the variables that are read before such an assignment (in $read).
         *
         * Only the node kinds listed here are known to evaluate all of their children, in the order that is visited.
         * The children of any other node kind (`&&`, `??`, `?:`, `??=`, nested match arms, isset(), closures, ...)
         * are treated as conditional: an assignment there does not count, but a read still counts as a read.
         * So the default is to not mark a variable as defined.
         *
         * @param array<string,true> $assigned
         * @param array<string,true> $read
         */
        $collect_assigned_variable_names = static function (Node|float|int|string|null $n, array &$assigned, array &$read, bool $is_conditional) use (&$collect_assigned_variable_names): void {
            if (!$n instanceof Node) {
                return;
            }
            // A call, static call, new, property, static property, dim or class constant whose receiver chain
            // (the `expr` or `class` child, followed through those same kinds) contains `?->` may stop at that link.
            // Then only the innermost receiver is evaluated unconditionally, and everything else in the chain
            // (method and property names, arguments, offsets, at every level) is conditional.
            static $receiver_child_of_kind = [
                ast\AST_CALL => 'expr',
                ast\AST_METHOD_CALL => 'expr',
                ast\AST_NULLSAFE_METHOD_CALL => 'expr',
                ast\AST_PROP => 'expr',
                ast\AST_NULLSAFE_PROP => 'expr',
                ast\AST_DIM => 'expr',
                ast\AST_STATIC_CALL => 'class',
                ast\AST_NEW => 'class',
                ast\AST_STATIC_PROP => 'class',
                ast\AST_CLASS_CONST => 'class',
            ];
            if (isset($receiver_child_of_kind[$n->kind])) {
                $chain = [];
                $has_nullsafe = false;
                $receiver = $n;
                while ($receiver instanceof Node && isset($receiver_child_of_kind[$receiver->kind])) {
                    $chain[] = $receiver;
                    if ($receiver->kind === ast\AST_NULLSAFE_METHOD_CALL || $receiver->kind === ast\AST_NULLSAFE_PROP) {
                        $has_nullsafe = true;
                    }
                    $receiver = $receiver->children[$receiver_child_of_kind[$receiver->kind]];
                }
                if ($has_nullsafe) {
                    $collect_assigned_variable_names($receiver, $assigned, $read, $is_conditional);
                    foreach (\array_reverse($chain) as $link) {
                        $receiver_key = $receiver_child_of_kind[$link->kind];
                        foreach ($link->children as $key => $child) {
                            if ($key !== $receiver_key) {
                                $collect_assigned_variable_names($child, $assigned, $read, true);
                            }
                        }
                    }
                    return;
                }
            }
            $c = $n->children;
            switch ($n->kind) {
                case ast\AST_VAR:
                    $name = $c['name'];
                    if (\is_string($name)) {
                        if (!isset($assigned[$name])) {
                            $read[$name] = true;
                        }
                    } else {
                        $collect_assigned_variable_names($name, $assigned, $read, true);
                    }
                    return;
                case ast\AST_ASSIGN:
                case ast\AST_ASSIGN_REF:
                    // Offsets in the target are counted as reads before the right-hand side (the safe direction),
                    // and assignments in them are treated as conditional.
                    $targets = [$c['var']];
                    $target_names = [];
                    while ($targets) {
                        $target = \array_pop($targets);
                        if (!$target instanceof Node) {
                            continue;
                        }
                        switch ($target->kind) {
                            case ast\AST_VAR:
                                if (\is_string($target->children['name'])) {
                                    $target_names[] = $target->children['name'];
                                } else {
                                    $collect_assigned_variable_names($target, $assigned, $read, true);
                                }
                                break;
                            case ast\AST_DIM:
                                // PHP may evaluate the offsets of a target after the right-hand side (e.g. in destructuring),
                                // so an assignment in an offset does not count; a read there still counts.
                                $collect_assigned_variable_names($target->children['dim'], $assigned, $read, true);
                                $targets[] = $target->children['expr'];
                                break;
                            case ast\AST_ARRAY:
                                foreach ($target->children as $elem) {
                                    if ($elem instanceof Node) {
                                        $collect_assigned_variable_names($elem->children['key'], $assigned, $read, true);
                                        $targets[] = $elem->children['value'];
                                    }
                                }
                                break;
                            default:
                                // e.g. `$obj->prop = expr`: does not define a variable.
                                // As for offsets, an assignment in any other part of a target (`$obj->{$x = 'p'}`) does not count.
                                $collect_assigned_variable_names($target, $assigned, $read, true);
                        }
                    }
                    $collect_assigned_variable_names($c['expr'], $assigned, $read, $is_conditional);
                    if (!$is_conditional) {
                        foreach ($target_names as $name) {
                            if (!isset($read[$name])) {
                                $assigned[$name] = true;
                            }
                        }
                    }
                    return;
                case ast\AST_ASSIGN_OP:
                    // The target is read first; for `??=` the right-hand side is conditional.
                    $collect_assigned_variable_names($c['var'], $assigned, $read, $is_conditional);
                    $collect_assigned_variable_names($c['expr'], $assigned, $read, $is_conditional || $n->flags === ast\flags\BINARY_COALESCE);
                    return;
                case ast\AST_BINARY_OP:
                    $collect_assigned_variable_names($c['left'], $assigned, $read, $is_conditional);
                    $collect_assigned_variable_names(
                        $c['right'],
                        $assigned,
                        $read,
                        $is_conditional || \in_array($n->flags, [ast\flags\BINARY_BOOL_AND, ast\flags\BINARY_BOOL_OR, ast\flags\BINARY_COALESCE], true)
                    );
                    return;
                case ast\AST_ARRAY_ELEM:
                    // PHP evaluates the key before the value
                    $collect_assigned_variable_names($c['key'], $assigned, $read, $is_conditional);
                    $collect_assigned_variable_names($c['value'], $assigned, $read, $is_conditional);
                    return;
                case ast\AST_METHOD_CALL:
                case ast\AST_PROP:
                case ast\AST_DIM:
                case ast\AST_CALL:
                case ast\AST_ARRAY:
                case ast\AST_ARG_LIST:
                case ast\AST_ENCAPS_LIST:
                case ast\AST_EXPR_LIST:
                case ast\AST_STATIC_CALL:
                case ast\AST_NEW:
                case ast\AST_STATIC_PROP:
                case ast\AST_CLASS_CONST:
                case ast\AST_NAMED_ARG:
                case ast\AST_UNPACK:
                case ast\AST_UNARY_OP:
                case ast\AST_CAST:
                case ast\AST_CLONE:
                case ast\AST_INSTANCEOF:
                case ast\AST_PRE_INC:
                case ast\AST_PRE_DEC:
                case ast\AST_POST_INC:
                case ast\AST_POST_DEC:
                case ast\AST_NAME:
                case ast\AST_CONST:
                case ast\AST_MAGIC_CONST:
                    // All children are evaluated, in this order.
                    foreach ($c as $child) {
                        $collect_assigned_variable_names($child, $assigned, $read, $is_conditional);
                    }
                    return;
                case ast\AST_CLOSURE:
                case ast\AST_ARROW_FUNC:
                case ast\AST_CLASS:
                    // Assignments inside do not define variables of this scope.
                    return;
                default:
                    // Not known to evaluate all of its children unconditionally (`?:`, match, isset(), empty(), ...)
                    foreach ($c as $child) {
                        $collect_assigned_variable_names($child, $assigned, $read, true);
                    }
                    return;
            }
        };
        foreach ($node->children['stmts']->children as $arm_node) {
            if (!BlockExitStatusChecker::willUnconditionallyThrowOrReturn($arm_node, $this->code_base, $this->context)) {
                $arm_context = clone($this->context);
                $arm_expr = $arm_node->children['expr'];
                if ($arm_expr instanceof Node) {
                    // This is evaluated in the context after the match, where a variable assigned in only some arms is possibly undefined.
                    // A variable assigned within this arm (e.g. `'a' => [$x = f(), $x->prop]`) was defined when that arm was analyzed.
                    $assigned_names = [];
                    $read_names = [];
                    $collect_assigned_variable_names($arm_expr, $assigned_names, $read_names, false);
                    foreach ($assigned_names as $name => $_) {
                        if (!$arm_context->getScope()->hasVariableWithName($name)) {
                            continue;
                        }
                        $variable = $arm_context->getScope()->getVariableByName($name);
                        $variable_type = $variable->getUnionType();
                        if ($variable_type->isPossiblyUndefined()) {
                            $variable = clone($variable);
                            $variable->setUnionType($variable_type->withIsPossiblyUndefined(false));
                            $arm_context = $arm_context->withScopeVariable($variable);
                        }
                    }
                }
                $union_types[] = UnionTypeVisitor::unionTypeFromNode(
                    $this->code_base,
                    $arm_context,
                    $arm_expr,
                    $this->should_catch_issue_exception
                );
            }
        }
        if (!$union_types) {
            return VoidType::instance(false)->asRealUnionType();
        }
        return UnionType::merge($union_types);
    }

    /**
     * Visit a node with kind `\ast\AST_ARRAY`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitArray(Node $node): UnionType
    {
        // Phan keeps only some of the elements of a large array of literals (see the setting ast_trim_max_elements_per_level).
        // Its type is not an array shape: it has the types of the elements that were kept and of those that were dropped.
        $missing_elements = ASTSimplifier::getMissingElementsOfArray($node);
        $children = $node->children;
        if (\count($children) > 0 || $missing_elements) {
            $phpdoc_array_shape_type = null;
            if (!$missing_elements) {
                $key_set = $this->getEquivalentArraySet($node);
                if (\is_array($key_set)) {
                    // XXX decide how to deal with array components when the top level array is real
                    $array_shape_type = $this->createArrayShapeType($key_set);
                    if ($array_shape_type) {
                        if ($this->unpacksOnlyRealArrayShapes($node)) {
                            return $array_shape_type->asRealUnionType();
                        }
                        // An unpacked value is an array shape only in phpdoc (e.g. `@param array{0:string} $x` on `array $x`):
                        // its keys are not known, so the real type is the one computed below.
                        $phpdoc_array_shape_type = $array_shape_type;
                    }
                }
            }

            $value_types_builder = new UnionTypeBuilder();
            $real_value_types_builder = new UnionTypeBuilder();
            $record_real_union_type = static function (UnionType $union_type) use (&$real_value_types_builder): void {
                if (!$real_value_types_builder) {
                    return;
                }
                $real_types = $union_type->getRealTypeSet();
                if (!$real_types) {
                    $real_value_types_builder = null;
                    return;
                }
                foreach ($real_types as $type) {
                    $real_value_types_builder->addType($type);
                }
            };

            // XXX is this slow for extremely large arrays because of in_array check in UnionTypeBuilder?
            $is_definitely_non_empty = false;
            $has_key = false;
            $has_unpack_string_key = false;
            $has_unpack_non_int_real_key = false;
            foreach ($children as $child) {
                if (!($child instanceof Node)) {
                    // Skip this, we already emitted a syntax error.
                    $real_value_types_builder = null;
                    $has_key = true;
                    continue;
                }
                if ($child->kind === ast\AST_UNPACK) {
                    // Analyze array spread operator, e.g. `[$a, ...$array, $b]`
                    [$new_union_type, $new_union_type_has_string_keys, $new_union_type_has_int_real_keys] = $this->analyzeUnpack($child, true);
                    if ($new_union_type_has_string_keys) {
                        $has_key = true;
                        $has_unpack_string_key = true;
                    }
                    $has_unpack_non_int_real_key = $has_unpack_non_int_real_key || !$new_union_type_has_int_real_keys;

                    $has_key = $has_key || $new_union_type_has_string_keys;
                    $value_types_builder->addUnionType($new_union_type);
                    $record_real_union_type($new_union_type);
                    continue;
                }
                $is_definitely_non_empty = true;
                $value = $child->children['value'];
                $has_key = $has_key || isset($child->children['key']);
                if ($value instanceof Node) {
                    $element_value_type = UnionTypeVisitor::unionTypeFromNode(
                        $this->code_base,
                        $this->context,
                        $value,
                        $this->should_catch_issue_exception
                    );
                    if ($element_value_type->isEmpty()) {
                        $value_types_builder->addType(MixedType::instance(false));
                        $real_value_types_builder = null;
                    } else {
                        if ($element_value_type->isVoidType()) {
                            $this->emitIssue(
                                Issue::TypeVoidExpression,
                                $node->lineno,
                                ASTReverter::toShortString($value)
                            );
                        }
                        $value_types_builder->addUnionType($element_value_type);
                        $record_real_union_type($element_value_type);
                    }
                } else {
                    $new_type = Type::fromObject($value);
                    $value_types_builder->addType($new_type);
                    if ($real_value_types_builder) {
                        $real_value_types_builder->addType($new_type);
                    }
                }
            }
            // TODO: Normalize value_types, e.g. false+true=bool, array<int,T>+array<string,T>=array<mixed,T>

            $key_type_enum = GenericArrayType::getKeyTypeOfArrayNode($this->code_base, $this->context, $node, $this->should_catch_issue_exception);
            if ($missing_elements) {
                [$is_list, $missing_key_type, $missing_value_type_names] = $missing_elements;
                $missing_value_type = UnionType::fromFullyQualifiedRealString(\implode('|', $missing_value_type_names));
                $value_types_builder->addUnionType($missing_value_type);
                $record_real_union_type($missing_value_type);
                $is_definitely_non_empty = true;
                $has_key = !$is_list;
                $key_type_enum |= $missing_key_type;
                // (A dropped string key means that the keys are not all integers)
                $has_unpack_string_key = $has_unpack_string_key || ($missing_key_type & GenericArrayType::KEY_STRING) !== 0;
            }
            $result = $value_types_builder->getPHPDocUnionType();
            if ($has_key && $missing_elements && $key_type_enum === GenericArrayType::KEY_INT) {
                // The keys of the dropped elements are not known: `[0 => 'a', 1 => 'b', ...]` is still a list.
                $result = $result->asNonEmptyGenericArrayTypes($key_type_enum);
            } elseif ($has_key) {
                $result = $result->asNonEmptyAssociativeArrayTypes($key_type_enum);
            } else {
                $result = $result->asNonEmptyListTypes();
            }
            // The array spread operator keeps string keys: the array is a list only if the real types of the unpacked values
            // say that their keys are integers (the phpdoc types may still guess that it is a list).
            $result = $result->withRealTypeSet($this->arrayTypeFromRealTypeBuilder(
                $real_value_types_builder,
                $node,
                $has_key || $has_unpack_non_int_real_key,
                $has_unpack_string_key || $has_unpack_non_int_real_key
            ));
            if ($is_definitely_non_empty) {
                $result = $result->nonFalseyClone();
            }
            if ($phpdoc_array_shape_type) {
                return $phpdoc_array_shape_type->asPHPDocUnionType()->withRealTypeSet($result->getRealTypeSet());
            }
            return $result;
        }

        // TODO: Also return types such as array<int, mixed>?
        // TODO: Fix or suppress false positives PhanTypeArraySuspicious caused by loops...
        return ArrayShapeType::empty(false)->asRealUnionType();
    }

    /**
     * @return list<ArrayType>
     */
    private function arrayTypeFromRealTypeBuilder(?UnionTypeBuilder $builder, Node $node, bool $has_key, bool $has_unpack_string_key): array
    {
        // Here, we only check for the real type being an integer.
        // Unknown strings such as '0' will cast to integers when used as array keys,
        // and if we knew all of the array keys were literals we would have generated an array shape instead.
        $has_exclusively_int_keys = !$has_unpack_string_key;
        if ($has_key && $has_exclusively_int_keys) {
            foreach ($node->children as $child_node) {
                $key = $child_node->children['key'] ?? null;
                if (!isset($key)) {
                    continue;
                }
                $key_type = UnionTypeVisitor::unionTypeFromNode(
                    $this->code_base,
                    $this->context,
                    $key,
                    $this->should_catch_issue_exception
                );
                if (!$key_type->getRealUnionType()->isIntTypeOrNull()) {
                    $has_exclusively_int_keys = false;
                    break;
                }
            }
        }
        if (!$builder || $builder->isEmpty()) {
            if (!$has_key) {
                // @phan-suppress-next-line PhanTypeMismatchReturn
                return UnionType::typeSetFromString('list');
            }
            // @phan-suppress-next-line PhanTypeMismatchReturn
            return UnionType::typeSetFromString($has_exclusively_int_keys ? 'array<int,mixed>' : 'array');
        }
        $real_types = [];
        foreach ($builder->getTypeSet() as $type) {
            if ($has_key) {
                // TODO: Could be more precise if all keys are known to be non-numeric strings or integers
                $real_types[] = GenericArrayType::fromElementType(
                    $type,
                    false,
                    $has_exclusively_int_keys ? GenericArrayType::KEY_INT : GenericArrayType::KEY_MIXED
                );
            } else {
                $real_types[] = ListType::fromElementType($type, false, GenericArrayType::KEY_MIXED);
            }
        }
        return $real_types;
    }

    /**
     * Visit a node with kind `\ast\AST_YIELD`
     *
     * @param Node $node @unused-param
     * A yield node. Does not affect the union type
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitYield(Node $node): UnionType
    {
        $context = $this->context;
        if (!$context->isInFunctionLikeScope()) {
            return UnionType::empty();
        }

        // Get the method/function/closure we're in
        $method = $context->getFunctionLikeInScope($this->code_base);
        $method_generator_type = $method->getReturnTypeAsGeneratorTemplateType();
        $type_list = $method_generator_type->getTemplateParameterTypeList();
        if (\count($type_list) < 3 || \count($type_list) > 4) {
            return UnionType::empty();
        }
        // Return TSend of Generator<TKey,TValue,TSend[,TReturn]>
        return $type_list[2];
    }

    /**
     * @return ?array<int|string,Node>
     * Caller should check if the result size is too small and handle it (for duplicate keys)
     * Returns null if one or more keys could not be resolved
     *
     * @see ContextNode::getEquivalentPHPArrayElements()
     */
    private function getEquivalentArraySet(Node $node): ?array
    {
        $elements = [];
        $context_node = null;
        foreach ($node->children as $child_node) {
            if (!($child_node instanceof Node)) {
                ContextNode::warnAboutEmptyArrayElements($this->code_base, $this->context, $node);
                continue;
            }
            if ($child_node->kind === ast\AST_UNPACK) {
                if ($this->getPackedArrayFieldTypes($child_node->children['expr']) !== null) {
                    // This is a placeholder of a deliberately - the caller checks that the count of elements matches the count of AST child nodes.
                    // TODO: Refactor to handle edge cases such as `[...[1], 0 => 2]`
                    if (!self::canAppendToArray($elements)) {
                        return null;
                    }
                    $elements[] = $child_node;
                    continue;
                }
                return null;
            }

            $key_node = $child_node->children['key'];
            // NOTE: this has some overlap with DuplicateKeyPlugin
            if ($key_node === null) {
                if (!self::canAppendToArray($elements)) {
                    return null;
                }
                $elements[] = $child_node;
                continue;
            }
            if (\is_object($key_node)) {
                if ($context_node === null) {
                    $context_node = new ContextNode($this->code_base, $this->context, null);
                }
                $key_node = $context_node->getEquivalentPHPValueForNode(
                    $key_node,
                    ContextNode::RESOLVE_CONSTANTS,
                    $this->should_catch_issue_exception
                );
                if (\is_object($key_node)) {
                    return null;
                }
            }
            // TODO: Add a warning elsewhere about implicit float to int conversion when analyzing arrays
            // PHP 8.1 deprecated implicit float to int conversions
            if (\is_scalar($key_node)) {
                if (!\is_string($key_node)) {
                    $key_node = (int)$key_node;
                }
            } elseif (\is_array($key_node)) {
                return null;
            } elseif (\is_resource($key_node)) {
                $key_node = \get_resource_id($key_node);
            } else {
                // null
                $key_node = (string)$key_node;
            }
            $elements[$key_node] = $child_node;  // Check for float?
        }
        return $elements;
    }

    /**
     * @param Node|mixed $expr
     * @param bool $require_real_shape if true, the real type of $x must also be a packed array with the same keys
     * @return ?list<UnionType> the type of $x in ...$x, provided that it's a packed array (with keys 0, 1, ...)
     */
    private function getPackedArrayFieldTypes(mixed $expr, bool $require_real_shape = false): ?array
    {
        if (!$expr instanceof Node) {
            // TODO: Warn if non-array
            return null;
        }
        // e.g. `[$x, ...$array]`
        // TODO: Support array expressions when their value is constant
        $union_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $expr, $this->should_catch_issue_exception);
        // TODO: Warn if non-array

        $field_types = self::getPackedArrayShapeFieldTypes($union_type);
        if ($field_types === null) {
            return null;
        }
        if ($expr->kind !== ast\AST_ARRAY && \count($field_types) >= self::ARRAY_UNPACK_COUNT_THRESHOLD) {
            return null;
        }
        if ($require_real_shape) {
            $real_field_types = self::getPackedArrayShapeFieldTypes($union_type->getRealUnionType());
            if ($real_field_types === null || \count($real_field_types) !== \count($field_types)) {
                return null;
            }
        }
        return $field_types;
    }

    /**
     * @return ?list<UnionType> the field types of the only type of $union_type, provided that it's a packed array shape (with keys 0, 1, ...)
     */
    private static function getPackedArrayShapeFieldTypes(UnionType $union_type): ?array
    {
        if ($union_type->typeCount() !== 1) {
            return null;
        }
        $type_set = $union_type->getTypeSet();
        $type = \reset($type_set);
        if (!$type instanceof ArrayShapeType) {
            return null;
        }
        // TODO: Warn if the keys aren't consecutive 0-based integers
        $field_types = $type->getFieldTypes();
        $expected = 0;
        foreach ($field_types as $i => $field_type) {
            if ($i !== $expected || $field_type->isPossiblyUndefined()) {
                return null;
            }
            $expected++;
        }
        return $field_types;
    }

    /**
     * Returns true if the real type of each value unpacked in an array literal (`[...$x]`) is a packed array shape,
     * so that the keys of the array shape built from their phpdoc types are real.
     *
     * This checks the elements of the array literal, not the key set from getEquivalentArraySet():
     * an explicit key (e.g. `[...$x, 0 => 'a']`) can replace an unpacked value there.
     */
    private function unpacksOnlyRealArrayShapes(Node $node): bool
    {
        foreach ($node->children as $child) {
            if ($child instanceof Node && $child->kind === ast\AST_UNPACK && $this->getPackedArrayFieldTypes($child->children['expr'], true) === null) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns false if `$array[] = $value` would throw an Error because the next integer key is already occupied
     * (e.g. `[PHP_INT_MAX => 1, 2]`). Elements are never removed from the arrays this is used with.
     *
     * @param array<int|string,mixed> $array
     */
    private static function canAppendToArray(array $array): bool
    {
        return !\array_key_exists(\PHP_INT_MAX, $array);
    }

    /**
     * @param array<int|string,Node> $key_set
     * @return ?ArrayShapeType null if the array literal would throw an Error at runtime because an integer key overflowed
     */
    private function createArrayShapeType(array $key_set): ?ArrayShapeType
    {
        $field_types = [];

        foreach ($key_set as $key => $child) {
            // Keep iteration over $children and key_set in sync
            if ($child->kind === ast\AST_UNPACK) {
                // handle [other_expr, ...expr, other_exprs]
                $element_value_type = $this->getPackedArrayFieldTypes($child->children['expr']);
                if (!\is_array($element_value_type)) {
                    // impossible
                    continue;
                }
                foreach ($element_value_type as $type) {
                    if (!self::canAppendToArray($field_types)) {
                        return null;
                    }
                    $field_types[] = $type;
                }
                continue;
            }
            $value = $child->children['value'];

            if ($value instanceof Node) {
                $element_value_type = UnionTypeVisitor::unionTypeFromNode(
                    $this->code_base,
                    $this->context,
                    $value,
                    $this->should_catch_issue_exception
                );
                if ($element_value_type->isEmpty()) {
                    $element_value_type = MixedType::instance(false)->asPHPDocUnionType();
                } else {
                    $element_value_type = $element_value_type->convertUndefinedToNullable();
                }
            } else {
                $element_value_type = Type::fromObject($value)->asRealUnionType();
            }
            if ($child->children['key'] === null) {
                if (!self::canAppendToArray($field_types)) {
                    return null;
                }
                $field_types[] = $element_value_type;
            } else {
                $field_types[$key] = $element_value_type;
            }
        }
        return ArrayShapeType::fromFieldTypes($field_types, false);
    }

    /**
     * Visit a node with kind `\ast\AST_BINARY_OP`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitBinaryOp(Node $node): UnionType
    {
        return (new BinaryOperatorFlagVisitor(
            $this->code_base,
            $this->context,
            $this->should_catch_issue_exception
        ))->__invoke($node);
    }

    /**
     * Visit a node with kind `\ast\AST_ASSIGN_OP` (E.g. $x .= 'suffix')
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitAssignOp(Node $node): UnionType
    {
        return (new AssignOperatorFlagVisitor(
            $this->code_base,
            $this->context
        ))->__invoke($node);
    }

    /**
     * Visit a node with kind `\ast\AST_CAST`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     *
     * @throws NodeException if the flags are a value we aren't expecting
     */
    public function visitCast(Node $node): UnionType
    {
        // This calls unionTypeFromNode to trigger any warnings
        // TODO: Check if the cast would throw an error at runtime, based on the type (e.g. casting object to string/int)

        // RedundantConditionCallPlugin contains unrelated checks of whether this is redundant.
        $expr = $node->children['expr'];
        $expr_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $expr, $this->should_catch_issue_exception);
        if ($expr_type->isVoidType() && $node->flags !== \ast\flags\TYPE_VOID) {
            $this->emitIssue(
                Issue::TypeVoidExpression,
                $expr->lineno ?? $node->lineno,
                ASTReverter::toShortString($expr)
            );
        }
        switch ($node->flags) {
            case \ast\flags\TYPE_NULL:
                return NullType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_BOOL:
                return $expr_type->applyBoolCast();
                // TODO: Warn about invalid casts (#2806)
            case \ast\flags\TYPE_LONG:
                return self::typeAfterCastToInt($expr_type);
            case \ast\flags\TYPE_DOUBLE:
                return FloatType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_STRING:
                return StringType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_ARRAY:
                return ArrayType::instance(false)->asRealUnionType();
            case \ast\flags\TYPE_OBJECT:
                return $this->typeAfterCastToObject($expr_type);
            case \ast\flags\TYPE_VOID:
                // (void) cast (PHP 8.5+), e.g. in a for loop expression list
                return VoidType::instance(false)->asRealUnionType();
            default:
                throw new NodeException(
                    $node,
                    'Unknown type (' . $node->flags . ') in cast'
                );
        }
    }

    /**
     * `(int)$x` keeps the type of `$x` if it is already an int (e.g. `positive-int`, `int<1,10>` or a literal)
     */
    private static function typeAfterCastToInt(UnionType $expr_type): UnionType
    {
        $int_type = IntType::instance(false);
        if ($expr_type->isEmpty() || !self::isNonNullableIntTypeList($expr_type->getTypeSet())) {
            return $int_type->asRealUnionType();
        }
        $real_type_set = $expr_type->getRealTypeSet();
        if (!$real_type_set || !self::isNonNullableIntTypeList($real_type_set)) {
            $real_type_set = [$int_type];
        }
        return $expr_type->withRealTypeSet($real_type_set);
    }

    /**
     * @param list<Type> $type_list
     */
    private static function isNonNullableIntTypeList(array $type_list): bool
    {
        foreach ($type_list as $type) {
            if (!$type instanceof IntType || $type->isNullable()) {
                return false;
            }
        }
        return true;
    }

    /**
     * @suppress PhanThrowTypeAbsentForCall
     */
    private static function typeAfterCastToObject(UnionType $expr_type): UnionType
    {
        static $stdclass;
        if ($stdclass === null) {
            $stdclass = Type::fromFullyQualifiedString('\stdClass');
        }
        $has_array = $expr_type->hasArray();
        $stdclass_shape_union = self::stdClassShapesFromArrayLikeUnion($expr_type);
        if ($has_array && $expr_type->isExclusivelyArray()) {
            if ($stdclass_shape_union !== null && !$stdclass_shape_union->isEmpty()) {
                return $stdclass_shape_union->withRealType($stdclass);
            }
            return $stdclass->asRealUnionType();
        }
        $expr_type = $expr_type->objectTypes();
        if ($expr_type->isEmpty()) {
            $result = ObjectType::instance(false)->asRealUnionType();
            if ($stdclass_shape_union !== null && !$stdclass_shape_union->isEmpty()) {
                $result = $result->withUnionType($stdclass_shape_union);
            }
            return $result;
        }
        $expr_type = $expr_type->nonNullableClone();
        if ($has_array) {
            $expr_type = $expr_type->withType($stdclass);
            if ($stdclass_shape_union !== null && !$stdclass_shape_union->isEmpty()) {
                $expr_type = $expr_type->withUnionType($stdclass_shape_union);
            }
            if ($expr_type->hasRealTypeSet()) {
                $real_types = $expr_type->getRealTypeSet();
                $real_types[] = $stdclass;
                return $expr_type->withRealTypeSet($real_types);
            }
            return $expr_type->withRealType(ObjectType::instance(false));
        }
        if ($stdclass_shape_union !== null && !$stdclass_shape_union->isEmpty()) {
            $expr_type = $expr_type->withUnionType($stdclass_shape_union);
        }
        if (!$expr_type->hasRealTypeSet()) {
            return $expr_type->withRealType(ObjectType::instance(false));
        }
        return $expr_type;
    }

    /**
     * @throws \InvalidArgumentException|\Phan\Exception\FQSENException if a shaped type could not be constructed
     */
    private static function stdClassShapesFromArrayLikeUnion(UnionType $expr_type): ?UnionType
    {
        $array_shape_types = [];
        foreach ($expr_type->getTypeSet() as $type) {
            if ($type instanceof ArrayShapeType) {
                $array_shape_types[] = $type;
            }
        }
        if (!$array_shape_types) {
            return null;
        }
        $stdclass_shape_types = [];
        foreach ($array_shape_types as $array_shape_type) {
            $stdclass_shape = self::arrayShapeToStdClassShapeType($array_shape_type);
            if ($stdclass_shape instanceof StdClassShapeType) {
                $stdclass_shape_types[] = $stdclass_shape;
            }
        }
        if (!$stdclass_shape_types) {
            return null;
        }
        return UnionType::of($stdclass_shape_types);
    }

    /**
     * @throws \InvalidArgumentException|\Phan\Exception\FQSENException if the created shape is invalid
     */
    private static function arrayShapeToStdClassShapeType(ArrayShapeType $array_shape_type): Type
    {
        $field_types = [];
        foreach ($array_shape_type->getFieldTypes() as $key => $field_union_type) {
            if (\is_int($key)) {
                $key = (string)$key;
            }
            $field_types[$key] = $field_union_type;
        }
        return StdClassShapeType::fromFieldTypes($field_types, $array_shape_type->isNullable());
    }

    /**
     * Visit a node with kind `\ast\AST_NEW`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitNew(Node $node): UnionType
    {
        static $object_type;
        if ($object_type === null) {
            $object_type = ObjectType::instance(false);
        }
        $class_node = $node->children['class'];
        if (!($class_node instanceof Node)) {
            $this->emitIssue(
                Issue::InvalidNode,
                $node->lineno,
                "Invalid ClassName for new ClassName()"
            );
            return $object_type->asRealUnionType();
        }
        $args_node = $node->children['args'];
        if ($args_node->kind !== ast\AST_ARG_LIST) {
            $this->emitIssue(
                Issue::InvalidNode,
                $node->lineno,
                "Cannot create Closure for new expression"
            );
            return $object_type->asRealUnionType();
        }
        $union_type = $this->visitClassNameNode($class_node);
        if ($union_type->isEmpty()) {
            return $object_type->asRealUnionType();
        }

        // TODO: re-use the underlying type set in the common case
        // Maybe UnionType::fromMap

        // For any types that are templates, map them to concrete
        // types based on the parameters passed in.
        $type_set = \array_map(function (Type $type) use ($args_node): Type {

            // Get a fully qualified name for the type
            // TODO: Add a test of `new $closure()` warning.
            $fqsen = FullyQualifiedClassName::fromType($type);

            // If we don't have the class, we'll catch that problem
            // elsewhere
            if (!$this->code_base->hasClassWithFQSEN($fqsen)) {
                return $type;
            }

            $class = $this->code_base->getClassByFQSEN($fqsen);

            // If this class doesn't have any generics on it, we're
            // fine as we are with this Type
            if (!$class->isGeneric()) {
                return $type;
            }

            // Now things are interesting. We need to map the
            // arguments to the generic types and return a special
            // kind of type.

            // Map each argument to its type
            /** @param Node|string|int|float $arg_node */
            $arg_type_list = \array_map(function (Node|float|int|string $arg_node): UnionType {
                return UnionTypeVisitor::unionTypeFromNode(
                    $this->code_base,
                    $this->context,
                    $arg_node,
                    $this->should_catch_issue_exception
                );
            }, $args_node->children);

            // Get closures to extract template types based on the types of the constructor
            // so that we can figure out what template types we're going to be mapping
            // Pass the instantiation context so that error messages point to the NEW expression
            $template_type_resolvers = $class->getGenericConstructorBuilder($this->code_base, $this->context);

            // And use those closures to infer the (possibly transformed) types
            $template_type_list = [];
            foreach ($template_type_resolvers as $template_type_resolver) {
                $template_type_list[] = $template_type_resolver($arg_type_list, $this->context);
            }
            if (!$type->hasTemplateParameterTypes() && self::isTemplateTypeListOfBareClass($class, $template_type_list)) {
                // Nothing was inferred: `new ArrayObject()` is `\ArrayObject`, not `\ArrayObject<mixed,mixed>`.
                // (`new $box()` of a `Box<int> $box` has template parameter types of its own, which are not the ones of the new object)
                return $type;
            }

            // Create a new type that assigns concrete
            // types to template type identifiers.
            return Type::fromType($type, $template_type_list);
        }, $union_type->getTypeSet());

        if (!$type_set) {
            return $object_type->asRealUnionType();
        }

        if ($class_node->kind === ast\AST_NAME) {
            $real_type_set = $type_set;
        } else {
            $real_type_set = [$object_type];
        }

        return UnionType::of($type_set, $real_type_set);
    }

    /**
     * Returns true if each type of $template_type_list (from `new $class(...)`) is `mixed`, and is what the class type
     * without template parameter types gives that template type: a default of `mixed`, or no default and no bound.
     * @param list<UnionType> $template_type_list
     */
    private static function isTemplateTypeListOfBareClass(Clazz $class, array $template_type_list): bool
    {
        $default_map = $class->getTemplateTypeDefaultMap();
        $is_mixed = static function (UnionType $union_type): bool {
            $types = $union_type->getTypeSet();
            return \count($types) === 1 && \get_class(\reset($types)) === MixedType::class;
        };
        foreach (\array_values($class->getTemplateTypeMap()) as $i => $template_type) {
            $argument = $template_type_list[$i] ?? null;
            if (!$argument || !$is_mixed($argument)) {
                return false;
            }
            $bare_type = $default_map[$template_type->getName()] ?? $template_type->getBoundUnionType();
            if ($bare_type && !$bare_type->isEmpty() && !$is_mixed($bare_type)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Visit a node with kind `\ast\AST_INSTANCEOF`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitInstanceOf(Node $node): UnionType
    {
        $code_base = $this->code_base;
        $context = $this->context;
        // Check to make sure the left side is valid
        UnionTypeVisitor::unionTypeFromNode($code_base, $context, $node->children['expr'], $this->should_catch_issue_exception);
        // Get the type that we're checking it against, check if it is valid.
        $class_node = $node->children['class'];
        if (!($class_node instanceof Node)) {
            return BoolType::instance(false)->asRealUnionType();
        }
        $type = UnionTypeVisitor::unionTypeFromNode(
            $code_base,
            $context,
            $class_node,
            $this->should_catch_issue_exception
        );
        // TODO: Unify UnionTypeVisitor, AssignmentVisitor, and PostOrderAnalysisVisitor
        if (!$type->isEmpty() && $type->objectTypesWithKnownFQSENs()->isEmpty()) {
            if ($class_node->kind === \ast\AST_NAME || !$type->hasStringType()) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::TypeInvalidInstanceof,
                    $context->getLineNumberStart(),
                    ASTReverter::toShortString($class_node),
                    (string)$type
                );
            }
        }

        return BoolType::instance(false)->asRealUnionType();
    }

    /** @internal - Duplicated for performance. Use the constant from PhanAnnotationAdder instead */
    private const FLAG_IGNORE_NULLABLE = 1 << 29;

    /**
     * Checks a read of an offset whose type comes from the generic arrays of $union_type:
     * warns if $union_type is nullable, or if the type of the offset is not a valid key of those arrays.
     *
     * @param Node $node a node of kind ast\AST_DIM
     * @param UnionType $union_type the type of the expression that the offset is read from
     * @param UnionType $dim_type the type of the offset
     * @throws IssueException if the key is invalid, and this visitor does not catch issue exceptions
     */
    private function checkGenericArrayDimFetch(Node $node, UnionType $union_type, UnionType $dim_type): void
    {
        if (!($node->flags & self::FLAG_IGNORE_NULLABLE) && $union_type->containsNonMixedNullable()) {
            $this->emitIssue(
                Issue::TypeArraySuspiciousNullable,
                $node->lineno,
                ASTReverter::toShortString($node->children['expr']),
                (string)$union_type
            );
        }

        if (!$dim_type->isEmpty()) {
            try {
                $should_check = !$union_type->hasMixedOrNonEmptyMixedType() && !$union_type->hasArrayAccess($this->code_base);
            } catch (RecursionDepthException) {
                $should_check = false;
            }
            if ($should_check) {
                if (Config::getValue('scalar_array_key_cast')) {
                    $expected_key_type = UnionType::fromFullyQualifiedPHPDocString('int|string');
                } else {
                    $expected_key_type = GenericArrayType::unionTypeForKeyType(
                        GenericArrayType::keyTypeFromUnionTypeKeys($union_type),
                        GenericArrayType::CONVERT_KEY_MIXED_TO_INT_OR_STRING_UNION_TYPE
                    );
                }

                if (!$dim_type->canCastToUnionType($expected_key_type, $this->code_base)) {
                    $issue_type = Issue::TypeMismatchDimFetch;

                    if ($dim_type->containsNullable() && $dim_type->nonNullableClone()->canCastToUnionType($expected_key_type, $this->code_base)) {
                        $issue_type = Issue::TypeMismatchDimFetchNullable;
                    }

                    if ($this->should_catch_issue_exception) {
                        $this->emitIssue(
                            $issue_type,
                            $node->lineno,
                            (string)$union_type,
                            (string)$dim_type,
                            (string)$expected_key_type
                        );
                        return;
                    }

                    throw new IssueException(
                        Issue::fromType($issue_type)(
                            $this->context->getFile(),
                            $node->lineno,
                            [(string)$union_type, (string)$dim_type, (string)$expected_key_type]
                        )
                    );
                }
            }
        }
    }

    /**
     * @return bool whether $union_type consists of array shapes, none of which has the key $dim_value, and of generic arrays.
     * (resolveArrayShapeElementTypesForOffset() then gets the type of the element from the generic arrays of $union_type)
     */
    public static function isOffsetMissingFromArrayShapes(UnionType $union_type, mixed $dim_value): bool
    {
        if ($dim_value === null) {
            // PHP uses the key '' for null
            $dim_value = '';
        } elseif (!\is_scalar($dim_value)) {
            return false;
        } elseif (\is_float($dim_value)) {
            $dim_value = (int)$dim_value;
        }
        $has_array_shape = false;
        $has_generic_array = false;
        foreach ($union_type->getTypeSet() as $type) {
            if ($type instanceof ArrayShapeType) {
                if (isset($type->getFieldTypes()[$dim_value])) {
                    return false;
                }
                $has_array_shape = true;
            } elseif ($type instanceof ArrayType && $type instanceof GenericArrayInterface) {
                $has_generic_array = true;
            } elseif (!($type instanceof NullType)) {
                // A string, mixed or an object: the offset is checked elsewhere, or cannot be checked.
                // A plain array: any key is possible, and these reads were not checked before either.
                return false;
            }
        }
        return $has_array_shape && $has_generic_array;
    }

    /**
     * @return ?UnionType the value type of `ArrayAccess<TKey, TValue>` that $class inherits through the (at)extends and (at)implements
     * annotations of its ancestors, with the template types of the type of $class in $union_type mapped
     */
    private function getArrayAccessValueTypeFromAncestors(Clazz $class, UnionType $union_type, FullyQualifiedClassName $array_access_fqsen): ?UnionType
    {
        $code_base = $this->code_base;
        $template_parameter_type_map = [];
        if ($class->getTemplateTypeMap()) {
            foreach ($union_type->getTypeSet() as $type) {
                if ($type->isObjectWithKnownFQSEN() && FullyQualifiedClassName::fromType($type) === $class->getFQSEN()) {
                    // The template types of a generic class without template parameter types (`Collection`) are mixed
                    $template_parameter_type_map = $type->getTemplateParameterTypeMap($code_base);
                    break;
                }
            }
        }
        $visited = [];
        $array_access_type = $class->getInstantiatedAncestorType($code_base, $array_access_fqsen, $template_parameter_type_map, $visited, true);
        if (!$array_access_type) {
            return null;
        }
        $template_parameter_type_list = $array_access_type->getTemplateParameterTypeList();
        if (\count($template_parameter_type_list) !== 2) {
            return null;
        }
        $value_type = $template_parameter_type_list[1];
        if ($value_type->isEmpty() || $value_type->hasTemplateTypeRecursive() && !$class->getTemplateTypeMap()) {
            return null;
        }
        return $value_type->eraseRealTypeSetRecursively();
    }

    /**
     * Visit a node with kind `\ast\AST_DIM`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     *
     * @throws IssueException
     * if the dimension access is invalid
     */
    public function visitDim(Node $node, bool $treat_undef_as_nullable = false): UnionType
    {
        $code_base = $this->code_base;
        $context = $this->context;
        $is_isset_or_empty_operand = self::$is_reading_isset_or_empty_operand;
        $union_type = self::unionTypeFromNode(
            $code_base,
            $context,
            $node->children['expr'],
            $this->should_catch_issue_exception
        )->withStaticResolvedInContext($context);
        // The offset (e.g. `$i['x']` in `isset($a[$i['x']])`) is an ordinary read, not part of the isset()/empty() operand.
        self::$is_reading_isset_or_empty_operand = false;

        if ($union_type->isEmpty()) {
            return UnionType::empty();
        }
        if (ContextNode::isDefinitelyNull($union_type)
            && (new ContextNode($code_base, $context, $node))->isShortCircuitedNullsafeChain($node->children['expr'])) {
            // e.g. `$x?->method()[0]` when $x is null: PHP short-circuits the whole chain to null without accessing an offset.
            return NullType::instance(false)->asRealUnionType();
        }

        // If none of the types we found were arrays with elements,
        // then check for ArrayAccess
        static $array_access_type;
        static $simple_xml_element_type;  // SimpleXMLElement doesn't `implement` ArrayAccess, but can be accessed that way. See #542
        static $dom_node_list_type;  // Same for DOMNodeList and DOMNamedNodeMap
        static $dom_named_node_map_type;
        static $null_type;
        static $string_type;
        static $string_union_type;
        static $int_union_type;
        static $int_or_string_union_type;

        if ($array_access_type === null) {
            // array offsets work on strings, unfortunately
            // Double check that any classes in the type don't
            // have ArrayAccess
            $array_access_type =
                Type::fromNamespaceAndName('\\', 'ArrayAccess', false);
            $simple_xml_element_type =
                Type::fromNamespaceAndName('\\', 'SimpleXMLElement', false);
            $dom_node_list_type =
                Type::fromNamespaceAndName('\\', 'DOMNodeList', false);
            $dom_named_node_map_type =
                Type::fromNamespaceAndName('\\', 'DOMNamedNodeMap', false);
            $null_type = NullType::instance(false);
            $string_type = StringType::instance(false);
            $string_union_type = $string_type->asPHPDocUnionType();
            $int_union_type = IntType::instance(false)->asPHPDocUnionType();
            $int_or_string_union_type = UnionType::fromFullyQualifiedPHPDocString('int|string');
        }

        if (self::hasArrayShapeOrList($union_type)) {
            $element_type = $this->resolveArrayShapeElementTypes($node, $union_type);
            if ($element_type !== null) {
                if ($element_type->isPossiblyUndefined() && !($node->flags & PhanAnnotationAdder::FLAG_IGNORE_UNDEF)) {
                    // Check if we should emit the warning. Only emit if:
                    // 1. strict_array_checking is enabled, OR
                    // 2. There's no generic array type in the union that would accept the accessed key
                    $dim_node = $node->children['dim'];
                    $dim_value_for_check = \is_scalar($dim_node) ? $dim_node : null;
                    if ($dim_node instanceof Node) {
                        // e.g. `$options[Ctx::NAME]` should be treated like `$options['context']`
                        try {
                            if ($dim_node->kind === ast\AST_CONST && ($dim_node->children['name']->flags ?? null) === ast\flags\NAME_RELATIVE) {
                                // `namespace\false` is a constant of the namespace, not the built-in `false`: use its inferred type
                                $dim_value_for_check = self::unionTypeFromNode($code_base, $context, $dim_node, false)->asSingleScalarValueOrNull();
                            } else {
                                $dim_value_for_check = (new ContextNode($code_base, $context, $dim_node))->getEquivalentPHPScalarValue(true);
                            }
                        } catch (IssueException) {
                        }
                        if (!\is_scalar($dim_value_for_check)) {
                            $dim_value_for_check = null;
                        }
                    }
                    $should_warn = Config::get_strict_array_checking() ||
                        !self::hasGenericArrayAcceptingArbitraryKeys($union_type, $dim_value_for_check);

                    if ($should_warn) {
                        $this->emitIssue(
                            Issue::TypePossiblyInvalidDimOffset,
                            $node->lineno,
                            ASTReverter::toShortString($node->children['dim']),
                            ASTReverter::toShortString($node->children['expr']),
                            $union_type
                        );
                    }
                    if ($treat_undef_as_nullable || Config::getValue('convert_possibly_undefined_offset_to_nullable')) {
                        return $element_type->nullableClone()->withIsPossiblyUndefined(false);
                    }
                    return $element_type->withNullableRealTypes()->withIsPossiblyUndefined(false);
                }
                $dim_value = $node->children['dim'];
                if ($dim_value instanceof Node) {
                    // A constant or a variable with a known value, as in resolveArrayShapeElementTypes()
                    try {
                        $dim_value = (new ContextNode($code_base, $context, $dim_value))->getEquivalentPHPScalarValue(false);
                    } catch (IssueException) {
                        // Not a known value
                        $dim_value = $node->children['dim'];
                    }
                }
                if (self::isOffsetMissingFromArrayShapes($union_type, $dim_value)) {
                    // The type is the type of the elements of the generic arrays: check the offset as for those
                    $this->checkGenericArrayDimFetch(
                        $node,
                        $union_type,
                        self::unionTypeFromNode($code_base, $context, $node->children['dim'], $this->should_catch_issue_exception)
                    );
                }
                return $element_type;
            }
        }

        $dim_type = self::unionTypeFromNode(
            $code_base,
            $context,
            $node->children['dim'],
            $this->should_catch_issue_exception
        );

        // Figure out what the types of accessed array
        // elements would be.
        $generic_types = $union_type->genericArrayElementTypes(true, $code_base);

        // If we have generics, we're all set
        if (!$generic_types->isEmpty()) {
            $generic_types = $generic_types->asNormalizedTypes();
            $this->checkGenericArrayDimFetch($node, $union_type, $dim_type);
            return $generic_types;
        }

        // If the only type is null, we don't know what
        // accessed items will be
        if ($union_type->isType($null_type)) {
            if (!($node->flags & self::FLAG_IGNORE_NULLABLE)) {
                $this->emitIssue(
                    Issue::TypeArraySuspiciousNull,
                    $node->lineno,
                    ASTReverter::toShortString($node->children['expr'])
                );
            }
            if ($union_type->getRealUnionType()->isNull()) {
                return NullType::instance(false)->asRealUnionType();
            }
            return NullType::instance(false)->asPHPDocUnionType();
        }

        $element_types = UnionType::empty();

        // You can access string characters via array index,
        // so we'll add the string type to the result if we're
        // indexing something that could be a string
        if ($union_type->isNonNullStringType()
            || ($union_type->canCastToUnionType($string_union_type, $code_base) && !$union_type->hasMixedOrNonEmptyMixedType())
        ) {
            $this->checkIsValidStringOffset($union_type, $node, $dim_type);

            if (!$dim_type->isEmpty() && !$dim_type->canCastToUnionType($int_union_type, $code_base)) {
                // `isset($s['x'])` and `empty($s['x'])` are safe for a string $s.
                if (!$union_type->isEmpty() && !$union_type->hasArrayLike($code_base) && !$is_isset_or_empty_operand) {
                    $this->emitIssue(
                        Issue::TypeMismatchDimFetch,
                        $node->lineno,
                        $union_type,
                        (string)$dim_type,
                        $int_union_type
                    );
                }
            }
            $element_types = $element_types->withType($string_type);
            if ($union_type->hasRealTypeSet()) {
                $element_types = $element_types->withRealTypeSet(UnionType::computeRealElementTypesForDimAccess($union_type->getRealTypeSet(), $code_base));
            }
        }

        if ($element_types->isEmpty()) {
            // Hunt for any types that are viable class names and
            // see if they inherit from ArrayAccess
            try {
                foreach ($union_type->asClassList($code_base, $context) as $class) {
                    $expanded_types = $class->getUnionType()->asExpandedTypes($code_base);
                    if ($expanded_types->hasType($dom_node_list_type) || $expanded_types->hasType($dom_named_node_map_type)) {
                        // DOMNodeList and DOMNamedNodeMap don't `implement` ArrayAccess, but `$list[0]` is `$list->item(0)`.
                        // The type is left unknown, as for SimpleXMLElement: the node is often a DOMElement
                        // (`$doc->getElementsByTagName('a')[0]?->getAttribute('href')`), and the variable can have other types.
                        return $element_types;
                    }
                    if ($expanded_types->hasType($array_access_type) ||
                            $expanded_types->hasType($simple_xml_element_type)
                    ) {
                        // Check if the class has @implements ArrayAccess<TKey, TValue> with template parameters
                        $array_access_fqsen = FullyQualifiedClassName::fromType($array_access_type);
                        $ancestor_value_type = null;
                        $array_access_interface_type_option = $class->getInterfaceType($array_access_fqsen);
                        if ($array_access_interface_type_option->isDefined() && !$class->isInterface()) {
                            $array_access_interface_type = $array_access_interface_type_option->get();
                            $interface_template_params = $array_access_interface_type->getTemplateParameterTypeList();
                            // ArrayAccess<TKey, TValue> - the second parameter (index 1) is the value type
                            if (count($interface_template_params) >= 2) {
                                $value_type = $interface_template_params[1];
                                // If it contains template types (like TValue), resolve them to concrete types
                                if ($value_type->hasTemplateTypeRecursive()) {
                                    // Get the template parameter map from the union type
                                    // e.g., for SplObjectStorage<MyObj, string>, map is {TObject: MyObj, TValue: string}
                                    foreach ($union_type->getTypeSet() as $type) {
                                        $template_param_map = $type->getTemplateParameterTypeMap($code_base);
                                        if (!empty($template_param_map)) {
                                            $value_type = $value_type->withTemplateParameterTypeMap($template_param_map);
                                            break;
                                        }
                                    }
                                }
                                return $value_type->asRealUnionType();
                            }
                        } elseif (!$class->isPHPInternal()) {
                            // `ArrayAccess<TKey, TValue>` in the (at)extends or (at)implements annotations of an ancestor
                            // (or of this interface): e.g. `(at)extends ArrayCollection<int, Item>`, where ArrayCollection implements
                            // `Collection<TKey, T>`, and Collection has `(at)extends ArrayAccess<TKey, T>`.
                            // (The element is null for a missing offset of some implementations: this is not a real type)
                            // (The key is still checked against the parameter of offsetGet() below)
                            $ancestor_value_type = $this->getArrayAccessValueTypeFromAncestors($class, $union_type, $array_access_fqsen);
                        }
                        // No template parameters found - try using offsetGet() method signature
                        if ($class->hasMethodWithName($code_base, 'offsetGet', true)) {
                            try {
                                $offset_get_method = $class->getMethodByName($code_base, 'offsetGet');

                                // Get return type from offsetGet()
                                $return_type = $offset_get_method->getUnionType();

                                // Resolve template types in the return type if present
                                if ($return_type->hasTemplateTypeRecursive()) {
                                    foreach ($union_type->getTypeSet() as $type) {
                                        $template_param_map = $type->getTemplateParameterTypeMap($code_base);
                                        if (!empty($template_param_map)) {
                                            $return_type = $return_type->withTemplateParameterTypeMap($template_param_map);
                                            break;
                                        }
                                    }
                                }

                                // Validate key type against offsetGet parameter if key is provided
                                if (!$dim_type->isEmpty()) {
                                    $param_list = $offset_get_method->getParameterList();
                                    if (!empty($param_list)) {
                                        $expected_key_type = $param_list[0]->getUnionType();

                                        // Resolve template types in the expected key type if present
                                        if ($expected_key_type->hasTemplateTypeRecursive()) {
                                            foreach ($union_type->getTypeSet() as $type) {
                                                $template_param_map = $type->getTemplateParameterTypeMap($code_base);
                                                if (!empty($template_param_map)) {
                                                    $expected_key_type = $expected_key_type->withTemplateParameterTypeMap($template_param_map);
                                                    break;
                                                }
                                            }
                                        }

                                        // Only check if expected type is not mixed/empty
                                        if (!$expected_key_type->isEmpty() && !$expected_key_type->hasMixedOrNonEmptyMixedType()) {
                                            if (!$dim_type->canCastToUnionType($expected_key_type, $code_base)) {
                                                $this->emitIssue(
                                                    Issue::TypeMismatchDimFetch,
                                                    $node->lineno,
                                                    (string)$union_type,
                                                    (string)$dim_type,
                                                    (string)$expected_key_type
                                                );
                                            }
                                        }
                                    }
                                }

                                if ($ancestor_value_type) {
                                    // A more specific type declared by offsetGet() (`offsetGet(mixed $offset): Dog` in a subclass of
                                    // a class with `(at)implements ArrayAccess<int, Animal>`) takes precedence.
                                    if (!$return_type->isEmpty() && !$return_type->hasMixedOrNonEmptyMixedType() && !$return_type->hasTemplateTypeRecursive() &&
                                        $return_type->isStrictSubtypeOf($code_base, $ancestor_value_type)) {
                                        return $return_type;
                                    }
                                    return $ancestor_value_type;
                                }
                                // Use return type from offsetGet() instead of mixed
                                if (!$return_type->isEmpty()) {
                                    return $return_type;
                                }
                            } catch (CodeBaseException) {
                                // Fall through to mixed fallback if method lookup fails
                            }
                        }
                        if ($ancestor_value_type) {
                            return $ancestor_value_type;
                        }

                        if ($expanded_types->hasType($simple_xml_element_type)) {
                            // SimpleXMLElement has special handling - return empty to avoid false positives
                            return $element_types;
                        }
                        // For ArrayAccess without templates or offsetGet signature, use mixed as fallback
                        $element_types = UnionType::fromFullyQualifiedPHPDocString('mixed');
                    }
                }
            } catch (CodeBaseException | RecursionDepthException) {
                // ignore
            }

            if (!$union_type->hasArrayLike($code_base) && !$union_type->hasMixedOrNonEmptyMixedType()) {
                // isset()/empty() of an offset of null, a scalar or an undefined variable is safe: only an object that is not ArrayAccess throws.
                if (!$is_isset_or_empty_operand || (!$union_type->isPossiblyUndefined()
                    && $union_type->allTypesMatchCallback(static fn(Type $type): bool => $type->isObjectWithKnownFQSEN() && !$type->isNullable()))) {
                    $this->emitIssue(
                        Issue::TypeArraySuspicious,
                        $node->lineno,
                        ASTReverter::toShortString($node->children['expr']),
                        (string)$union_type
                    );
                }
                return $element_types;
            }
            if (!($node->flags & self::FLAG_IGNORE_NULLABLE) && $union_type->containsNullable()) {
                $this->emitIssue(
                    Issue::TypeArraySuspiciousNullable,
                    $node->lineno,
                    ASTReverter::toShortString($node->children['expr']),
                    (string)$union_type
                );
            }
        }

        return $element_types;
    }

    /**
     * Check for invalid string offsets, e.g. `'val'[3]`, `''[$i]`, etc.
     *
     * @param UnionType $union_type the union type of the expression
     * @param UnionType $dim_type the union type of the dimension being accessed on the expression
     */
    private function checkIsValidStringOffset(UnionType $union_type, Node $node, UnionType $dim_type): void
    {
        $max_len = -1;
        foreach ($union_type->getRealTypeSet() as $type) {
            if ($type instanceof StringType) {
                if ($type instanceof LiteralStringType) {
                    $max_len = \max($max_len, \strlen($type->getValue()));
                    continue;
                }
                return;
            } elseif ($type instanceof IterableType) {
                return;
            }
        }
        if ($max_len < 0) {
            return;
        }
        if ($max_len > 0) {
            $dim_value = $dim_type->asSingleScalarValueOrNullOrSelf();
            if (\is_object($dim_value)) {
                return;
            }
            $dim_value_as_int = (int)$dim_value;
            if ($dim_value_as_int < 0) {
                // Convert -1 to 0, etc.
                $dim_value_as_int = ~$dim_value_as_int;
            }
            if ($dim_value_as_int < $max_len) {
                return;
            }
        }
        $exception = new IssueException(
            Issue::fromType(Issue::TypeInvalidDimOffset)(
                $this->context->getFile(),
                $node->children['dim']->lineno ?? $node->lineno,
                [
                    $dim_type,
                    ASTReverter::toShortString($node->children['expr']),
                    (string)$union_type
                ]
            )
        );
        if ($this->should_catch_issue_exception) {
            Issue::maybeEmitInstance($this->code_base, $this->context, $exception->getIssueInstance());
            return;
        } else {
            throw $exception;
        }
    }

    private static function hasArrayShapeOrList(UnionType $union_type): bool
    {
        foreach ($union_type->getTypeSet() as $type) {
            if ($type instanceof ArrayShapeType || $type instanceof ListType) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if the union type contains any type that would accept the given key access.
     * This is used to avoid false positives when a union contains both shape types and generic arrays.
     *
     * A type accepts the key if:
     * - It's `mixed` (could be any array with any keys)
     * - It's a plain `array` type (not a shape or list)
     * - It's a GenericArrayType whose key type is compatible with the dim value
     *   (e.g. array<string,mixed> accepts any string key, array<int,mixed> accepts any int key)
     *
     * When the dim value is unknown/unresolved (i.e. $dim_value === null, including non-scalar
     * expressions and omitted dims), only KEY_MIXED arrays are considered compatible, preserving
     * the conservative behavior of not suppressing warnings for restricted key types.
     *
     * @param UnionType $union_type The array-like union type being checked.
     * @param bool|float|int|string|null $dim_value The resolved scalar key, or null if the key
     *                                               expression is non-scalar or otherwise unknown.
     */
    private static function hasGenericArrayAcceptingArbitraryKeys(UnionType $union_type, bool|float|int|string|null $dim_value = null): bool
    {
        // Determine which key types are compatible with the dim value being accessed.
        // In PHP, bool and float array keys are cast to int, and numeric string
        // keys (e.g. '0', '123') are also cast to int.
        if (\is_string($dim_value) && \filter_var($dim_value, \FILTER_VALIDATE_INT) !== false) {
            $key_mask = GenericArrayType::KEY_INT;
        } elseif (\is_string($dim_value)) {
            $key_mask = GenericArrayType::KEY_STRING;
        } elseif (\is_int($dim_value) || \is_bool($dim_value) || \is_float($dim_value)) {
            $key_mask = GenericArrayType::KEY_INT;
        } else {
            $key_mask = GenericArrayType::KEY_MIXED;
        }

        foreach ($union_type->getTypeSet() as $type) {
            // mixed can be anything including an array with any keys
            if ($type instanceof MixedType) {
                return true;
            }
            // Plain `array` type without shape or generic parameters (accepts arbitrary keys)
            if ($type instanceof ArrayType && !($type instanceof ArrayShapeType) && !($type instanceof GenericArrayInterface)) {
                return true;
            }
            // GenericArrayType (including NonEmptyGenericArrayType) whose key type is compatible
            // with the dim value being accessed (e.g. array<string,mixed> accepts any string key)
            if ($type instanceof GenericArrayType) {
                if ($key_mask === GenericArrayType::KEY_MIXED) {
                    // For unknown dim values, only suppress for KEY_MIXED arrays
                    // (i.e. arrays that truly accept both int and string keys)
                    if ($type->getKeyType() === GenericArrayType::KEY_MIXED) {
                        return true;
                    }
                } elseif (($type->getKeyType() & $key_mask) !== 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Return the union type that's the result of accessing the node's dimension on the node's expression $union_type.
     *
     * Precondition: $union_type has array shape types or list types.
     */
    private function resolveArrayShapeElementTypes(Node $node, UnionType $union_type): ?UnionType
    {
        $dim_node = $node->children['dim'];
        if ($dim_node instanceof Node) {
            $catch_issues = $this->should_catch_issue_exception;
            if ($dim_node->kind === ast\AST_CONST) {
                $catch_issues = false;
            }
            try {
                $dim_value = (new ContextNode($this->code_base, $this->context, $dim_node))
                    ->getEquivalentPHPScalarValue($catch_issues);
            } catch (IssueException $exception) {
                if ($dim_node->kind === ast\AST_CONST) {
                    return null;
                }
                throw $exception;
            }
            if ($dim_node->kind === ast\AST_CONST && $dim_value instanceof Node) {
                return null;
            }
        } else {
            $dim_value = $dim_node;
        }
        // TODO: detect and warn about null
        $has_non_empty_array = false;
        $check_invalid_dim = !($node->flags & self::FLAG_IGNORE_NULLABLE);
        if ($check_invalid_dim && $union_type->hasRealTypeSet()) {
            foreach ($union_type->getRealTypeSet() as $type) {
                if (!$type->isPossiblyTruthy()) {
                    if ($type instanceof LiteralStringType && \strlen($type->getValue()) > 0) {
                        $has_non_empty_array = true;
                        break;
                    }
                    continue;
                }
                if ($type instanceof IterableType || $type instanceof MixedType) {
                    $has_non_empty_array = true;
                    break;
                }
            }
            if (!$has_non_empty_array) {
                if ($this->shouldTreatArrayShapeOffsetAsPossiblyInitializedByLoop($node)) {
                    $has_non_empty_array = true;
                }
            }
            if (!$has_non_empty_array) {
                $exception = new IssueException(
                    Issue::fromType(Issue::TypeInvalidDimOffset)(
                        $this->context->getFile(),
                        $dim_node->lineno ?? $node->lineno,
                        [
                            is_scalar($dim_value) ? StringUtil::jsonEncode($dim_value) : ASTReverter::toShortString($dim_value),
                            ASTReverter::toShortString($node->children['expr']),
                            (string)$union_type
                        ]
                    )
                );
                if ($this->should_catch_issue_exception) {
                    Issue::maybeEmitInstance($this->code_base, $this->context, $exception->getIssueInstance());
                    return null;
                } else {
                    throw $exception;
                }
            }
        }
        if (!is_scalar($dim_value) && $dim_value !== null) {
            return null;
        }

        $resulting_element_type = self::resolveArrayShapeElementTypesForOffset($union_type, $dim_value, false, $this->code_base);

        if ($resulting_element_type === null) {
            $mixed_element_type = self::getElementTypeOfMissingShapeOffsetOfMixed($union_type, $dim_value, $this->code_base);
            if ($mixed_element_type) {
                // Check the offset as visitDim() does when it falls back to the generic element types (e.g. for a nullable array)
                $this->checkGenericArrayDimFetch(
                    $node,
                    $union_type,
                    self::unionTypeFromNode($this->code_base, $this->context, $dim_node, $this->should_catch_issue_exception)
                );
            }
            return $mixed_element_type;
        }
        if ($resulting_element_type === false) {
            if ($this->shouldTreatArrayShapeOffsetAsPossiblyInitializedByLoop($node)) {
                return MixedType::instance(false)->asPHPDocUnionType();
            }
            // XXX not sure what to do here. For now, just return null and only warn in cases where requested to.
            if ($check_invalid_dim) {
                $exception = new IssueException(
                    Issue::fromType(Issue::TypeInvalidDimOffset)(
                        $this->context->getFile(),
                        $dim_node->lineno ?? $node->lineno,
                        [StringUtil::jsonEncode($dim_value), ASTReverter::toShortString($node->children['expr']), (string)$union_type]
                    )
                );
                if ($this->should_catch_issue_exception) {
                    Issue::maybeEmitInstance($this->code_base, $this->context, $exception->getIssueInstance());
                } else {
                    throw $exception;
                }
            }
            // $union_type is exclusively array shape types, but those don't contain the field $dim_value.
            // It's undefined (which becomes null)
            if (self::couldRealTypesHaveKey($union_type->getRealTypeSet(), $dim_value)) {
                return NullType::instance(false)->asPHPDocUnionType();
            }
            return NullType::instance(false)->asRealUnionType();
        }
        // At this point, $resulting_element_type must be UnionType (null and false cases handled above)
        if (!($resulting_element_type instanceof UnionType)) {
            // This should not happen, but handle it safely
            return null;
        }
        return $resulting_element_type;
    }

    /**
     * Returns the type of reading the offset $dim_value that none of the array shapes in $union_type have,
     * when $union_type also has `mixed` (e.g. `array{m:int}|mixed` after `$x['m'] = 1;` on a variable of unknown type).
     * The offset comes from the `mixed` (or the other non-shape types), so the type is `mixed`
     * and the element types of the other non-shape types (e.g. objects implementing ArrayAccess<K, V>).
     * (visitDim() would otherwise fall back to genericArrayElementTypes(), which includes the types of the unrelated fields of the shapes.)
     *
     * Returns null in other cases.
     * @param int|string|float|bool|null $dim_value
     */
    private static function getElementTypeOfMissingShapeOffsetOfMixed(UnionType $union_type, bool|float|int|null|string $dim_value, CodeBase $code_base): ?UnionType
    {
        if (\is_float($dim_value)) {
            $dim_value = (int)$dim_value;
        }
        $has_mixed = false;
        $non_shape_types = [];
        foreach ($union_type->getTypeSet() as $type) {
            if ($type instanceof ArrayShapeType) {
                if (isset($type->getFieldTypes()[$dim_value])) {
                    return null;
                }
                continue;
            }
            if ($type instanceof MixedType) {
                $has_mixed = true;
            }
            $non_shape_types[] = $type;
        }
        if (!$has_mixed || count($non_shape_types) === count($union_type->getTypeSet())) {
            return null;
        }
        return MixedType::instance(false)->asPHPDocUnionType()->withUnionType(
            UnionType::of($non_shape_types)->genericArrayElementTypes(true, $code_base)
        );
    }

    /**
     * Heuristic: inside loops, allow accessing offsets that might have been added in previous iterations.
     */
    private function shouldTreatArrayShapeOffsetAsPossiblyInitializedByLoop(Node $node): bool
    {
        if (!$this->context->isInLoop()) {
            return false;
        }
        $expr_node = $node->children['expr'];
        if (!($expr_node instanceof Node) || $expr_node->kind !== ast\AST_VAR) {
            return false;
        }
        try {
            $variable_name = (new ContextNode($this->code_base, $this->context, $expr_node))->getVariableName();
        } catch (IssueException|NodeException) {
            return false;
        }
        foreach (\array_reverse($this->context->getLoopNodeList()) as $loop_node) {
            if ($this->context->doesLoopRecordDimWrite($loop_node, $variable_name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<Type> $real_type_set
     * @param int|string|float|bool|null $dim_value a scalar dimension.
     */
    private static function couldRealTypesHaveKey(array $real_type_set, bool|float|int|null|string $dim_value): bool
    {
        if (\is_float($dim_value)) {
            $dim_value = (int)$dim_value;
        }
        foreach ($real_type_set as $type) {
            if ($type instanceof ArrayShapeType) {
                // @phan-suppress-next-line PhanTypeMismatchDimFetchNullable this is deliberate to emulate php's runtime behavior
                $element_type = $type->getFieldTypes()[$dim_value] ?? null;
                if (\is_object($element_type)) {
                    return true;
                }
            } elseif ($type instanceof ListType) {
                $filtered = \is_int($dim_value) ? $dim_value : \filter_var($dim_value, \FILTER_VALIDATE_INT);
                if (\is_int($filtered) && $filtered >= 0) {
                    return true;
                }
            } else {
                return true;
            }
        }
        return \count($real_type_set) === 0;
    }

    /**
     * @param UnionType $union_type a union type with at least one top-level array shape type
     * @param int|string|float|bool|null $dim_value a scalar dimension. TODO: Warn about null?
     * @return UnionType|bool|null
     *  returns false if there the offset was invalid and there are no ways to get that offset
     *  returns null if the dim_value offset could not be found, but there were other generic array types
     */
    public static function resolveArrayShapeElementTypesForOffset(UnionType $union_type, bool|float|int|null|string $dim_value, bool $is_computing_real_type_set, CodeBase $code_base): UnionType|bool|null
    {
        /**
         * @var bool $has_non_array_shape_type this will be true if there are types that support array access
         *           but have unknown array shapes in $union_type
         */
        $has_generic_array = false;
        $has_truly_generic_array = false;  // Fix for #5281: Track plain untyped array (excludes types implementing GenericArrayInterface)
        $has_non_array_access = false;  // mixed, or an object that may implement ArrayAccess: the type of the element is unknown
        $has_array_shape = false;
        $has_valid_string_access = false;
        $resulting_element_type = null;
        foreach ($union_type->getTypeSet() as $type) {
            if (!($type instanceof ArrayShapeType)) {
                if ($type instanceof StringType) {
                    if (\is_int($dim_value) || \filter_var($dim_value, \FILTER_VALIDATE_INT) !== false) {
                        // If we request a string offset from a string, that's not valid. Only accept integer dimensions as valid.
                        // in php, indices of strings can be negative
                        $has_valid_string_access = true;
                        if ($resulting_element_type instanceof UnionType) {
                            $resulting_element_type = $resulting_element_type->withType(StringType::instance(false));
                        } else {
                            $resulting_element_type = StringType::instance(false)->asPHPDocUnionType();
                        }
                    }
                } elseif ($type->isArrayLike($code_base) || $type->isObject() || $type instanceof MixedType) {
                    if ($type instanceof ListType && (!\is_numeric($dim_value) || $dim_value < 0)) {
                        continue;
                    }
                    if ($is_computing_real_type_set) {
                        // Avoid false positives for real type checking.
                        // TODO: Improve handling for GenericArrayType, strings, etc.
                        return null;
                    }
                    // TODO: Could be more precise about check for ArrayAccess
                    $has_generic_array = true;
                    // Track if this is a plain untyped array (not typed arrays like callable[], int[], etc.)
                    // GenericArrayInterface is implemented by all typed arrays: GenericArrayType, CallableArrayType, etc.
                    if ($type instanceof ArrayType && !($type instanceof GenericArrayInterface)) {
                        $has_truly_generic_array = true;
                    }
                    if (!($type instanceof ArrayType)) {
                        $has_non_array_access = true;
                    }
                    continue;
                }
                continue;
            }
            $has_array_shape = true;
            if (\is_float($dim_value)) {
                $dim_value = (int)$dim_value;
            }
            // @phan-suppress-next-line PhanTypeMismatchDimFetchNullable this is deliberate to emulate php's runtime behavior
            $element_type = $type->getFieldTypes()[$dim_value] ?? null;
            if ($element_type !== null) {
                // $element_type may be non-null but $element_type->isEmpty() may be true.
                // So, we use null to indicate failure below
                if ($resulting_element_type instanceof UnionType) {
                    $resulting_element_type = $resulting_element_type->withUnionType($element_type);
                } else {
                    $resulting_element_type = $element_type;
                }
            }
        }
        if ($resulting_element_type === null) {
            if (!$has_valid_string_access && !$has_generic_array) {
                // This is exclusively array shape and non-array types.
                // Return false to indicate that the offset doesn't exist in any of those array shape types.
                return false;
            }
            // Fix for issue #5281: When we have a truly generic array type (not array<T>)
            // and the key doesn't exist in any array shapes, return mixed to avoid falling
            // back to genericArrayElementTypes() which would incorrectly extract types from
            // unrelated array shape fields.
            // The same applies when the other types are all generic arrays, e.g. array{m:array{c:string}}|non-empty-array<mixed,mixed>
            // after the condition `is_string($x['m']['c'])`: the type of $x['n'] is the type of the elements of the generic arrays.
            // It is not array{c:string}, the type of the unrelated field 'm'.
            if ($has_truly_generic_array || ($has_array_shape && !$has_non_array_access)) {
                $result = $has_truly_generic_array ? MixedType::instance(false)->asPHPDocUnionType() : UnionType::empty();
                // Also include element types from typed generic arrays
                // (e.g., non-empty-array<string, T>) so that downstream
                // method resolution can still find concrete types.
                foreach ($union_type->getTypeSet() as $type) {
                    if ($type instanceof GenericArrayInterface && !($type instanceof ArrayShapeType)) {
                        $result = $result->withUnionType($type->genericArrayElementUnionType());
                    }
                }
                if (!$result->isEmpty()) {
                    // e.g. Node|?Node|null from array<int,Node>|array<string,?Node>|array<string,null> is ?Node
                    return $has_truly_generic_array ? $result : $result->asNormalizedTypes();
                }
            }
            return null;
        }
        if ($has_valid_string_access || $has_generic_array) {
            if ($has_valid_string_access && $has_generic_array) {
                return null;
            }
            if ($resulting_element_type->hasRealTypeSet()) {
                // Preserve the isPossiblyUndefined status when creating the new UnionType
                // (UnionType::of creates a plain UnionType, which loses AnnotatedUnionType's isPossiblyUndefined flag)
                $was_possibly_undefined = $resulting_element_type->isPossiblyUndefined();
                $resulting_element_type = UnionType::of(
                    $resulting_element_type->getTypeSet(),
                    \array_map(static function (Type $type): Type {
                        return $type->withIsNullable(true);
                    }, $resulting_element_type->getRealTypeSet())
                );
                if ($was_possibly_undefined) {
                    $resulting_element_type = $resulting_element_type->withIsPossiblyUndefined(true);
                }
            }
        }
        if (!$resulting_element_type->containsNullableOrUndefined()
            && ($union_type->isPossiblyUndefined() || $union_type->hasTypeMatchingCallback(static function (Type $type): bool {
                // A plain `mixed` says nothing about the array: e.g. `$g[$k]['tax'] = $v;` on an `array $g` with an unknown key $k
                // makes $g `array|non-empty-array<string,array{tax:int}>`, and `$g[$k]` is `array{tax:int}|mixed`; the shape decides
                // the type of `$g[$k]['tax']` (int), the `mixed` alternative must not add null to it.
                // Every other nullable type (`null`, `?array{...}`, `?mixed`, an unbounded template type T, ...) may make the array null.
                return $type->isNullable() && !($type instanceof MixedType && !$type->isNullableLabeled());
            }))) {
            // The array itself may be null (or undefined), so the offset read may evaluate to null.
            // Here, this uses Foo|null instead of ?Foo to only warn when strict types are used.
            $resulting_element_type = $resulting_element_type->withType(NullType::instance(false));
        }
        if (!$is_computing_real_type_set) {
            $resulting_real_element_type = self::resolveArrayShapeElementTypesForOffset($union_type->getRealUnionType(), $dim_value, true, $code_base);
            $real_type_set = \is_object($resulting_real_element_type) ? $resulting_real_element_type->getRealTypeSet() : [];
            if (!$real_type_set) {
                // When the real type resolution couldn't determine the element type (e.g., because
                // the real type is mixed), ensure the result doesn't retain a stale real type set
                // from the PHPDoc resolution. AnnotatedUnionType::eraseRealTypeSetRecursively()
                // preserves real types, so we must explicitly create a new UnionType without them.
                // This prevents false PhanRedundantValueComparison warnings when accessing array
                // offsets on a union with both array shapes and generic/mixed arrays (issue #5422).
                $is_possibly_undefined = $resulting_element_type->isPossiblyUndefined();
                $resulting_element_type = UnionType::of($resulting_element_type->getTypeSet());
                if ($is_possibly_undefined) {
                    $resulting_element_type = $resulting_element_type->withIsPossiblyUndefined(true);
                }
                return $resulting_element_type;
            }
            return $resulting_element_type->withRealTypeSet($real_type_set);
        }
        return $resulting_element_type;
    }

    /**
     * Visit a node with kind `\ast\AST_UNPACK`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node (the type of a value OF the unpacked iterable)
     *
     * @throws IssueException
     * if the unpack is on an invalid expression
     */
    public function visitUnpack(Node $node): UnionType
    {
        return $this->analyzeUnpack($node, isset($node->is_in_array))[0];
    }

    /**
     * Visit a node with kind `\ast\AST_UNPACK`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @param bool $is_array_spread @phan-unused-param
     * Previously: If true, this is the array spread operator,
     * which tolerates integers that aren't consecutive.
     * Now unused since PHP 8.1+ supports both cases.
     *
     * @return array{0:UnionType, 1:bool, 2:bool}
     * The set of types that are possibly produced by the
     * given node (the type of a value OF the unpacked iterable),
     * as well as whether this is likely to contain non-integer keys (imperfect check),
     * and whether the real type says that the keys are integers.
     *
     * @throws IssueException
     * if the unpack is on an invalid expression
     */
    private function analyzeUnpack(Node $node, bool $is_array_spread): array
    {
        $union_type = self::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node->children['expr'],
            $this->should_catch_issue_exception
        )->withStaticResolvedInContext($this->context);

        if ($union_type->isEmpty()) {
            return [$union_type, false, false];
        }

        // Figure out what the types of accessed array
        // elements would be
        // TODO: Account for Traversable once there are generics for Traversable
        // TODO: Warn about possibly invalid unpack (e.g. nullable)
        $generic_types = $union_type->iterableValueUnionType($this->code_base);

        // If we have generics, we're all set
        try {
            if ($generic_types->isEmpty()) {
                if (!$union_type->hasIterable($this->code_base) && !$union_type->hasTypeMatchingCallback(static function (Type $type): bool {
                    return !$type->isNullableLabeled() && $type instanceof MixedType;
                })) {
                    throw new IssueException(
                        Issue::fromType(Issue::TypeMismatchUnpackValue)(
                            $this->context->getFile(),
                            $node->lineno,
                            [(string)$union_type]
                        )
                    );
                }
                return [$generic_types, false, $this->hasIntRealKeys($union_type)];
            }
            // Array unpacking with string keys is supported in PHP 8.1+ (our minimum version)
            foreach ($union_type->iterableKeyUnionType($this->code_base)->getTypeSet() as $key_type) {
                if ($key_type instanceof StringType) {
                    return [$generic_types, true, false];
                }
            }
        } catch (IssueException $exception) {
            Issue::maybeEmitInstance($this->code_base, $this->context, $exception->getIssueInstance());
            return [$generic_types, true, false];
        }
        return [$generic_types, false, $this->hasIntRealKeys($union_type)];
    }

    /**
     * Returns true if the real type of an unpacked value says that its keys are integers (ignoring null).
     */
    private function hasIntRealKeys(UnionType $union_type): bool
    {
        $found = false;
        foreach ($union_type->getRealTypeSet() as $type) {
            if ($type instanceof NullType) {
                continue;
            }
            $key_union_type = $type->iterableKeyUnionType($this->code_base);
            if ($key_union_type === null) {
                return false;
            }
            // The keys of an array type are those of the type itself; those of an object come from its methods, possibly from phpdoc.
            if ($type instanceof ArrayType) {
                // (`array{}` has no keys)
                $key_types = $key_union_type->getTypeSet();
            } else {
                $key_types = $key_union_type->getRealTypeSet();
                if (!$key_types) {
                    return false;
                }
            }
            foreach ($key_types as $key_type) {
                if (!($key_type instanceof IntType)) {
                    return false;
                }
            }
            $found = true;
        }
        return $found;
    }


    /**
     * Visit a node with kind `\ast\AST_CLOSURE`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitClosure(Node $node): UnionType
    {
        // The type of a closure is the fqsen pointing
        // at its definition
        $closure_fqsen =
            FullyQualifiedFunctionName::fromClosureInContext(
                $this->context,
                $node
            );

        if ($this->code_base->hasFunctionWithFQSEN($closure_fqsen)) {
            $func = $this->code_base->getFunctionByFQSEN($closure_fqsen);
        } else {
            $func = null;
        }

        return ClosureType::instanceWithClosureFQSEN(
            $closure_fqsen,
            $func
        )->asRealUnionType();
    }

    /**
     * Visit a node with kind `\ast\AST_ARROW_FUNC`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitArrowFunc(Node $node): UnionType
    {
        return $this->visitClosure($node);
    }

    /**
     * Visit a node with kind `\ast\AST_VAR`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     *
     * @throws IssueException
     * if variable is undefined and being fetched
     */
    public function visitVar(Node $node): UnionType
    {
        // $$var or ${...} (whose idea was that anyway?)
        $name_node = $node->children['name'];
        if (($name_node instanceof Node)) {
            // This is nonsense. Give up.
            $name_node_type = $this->__invoke($name_node);
            static $int_or_string_type;
            if ($int_or_string_type === null) {
                $int_or_string_type = UnionType::fromFullyQualifiedPHPDocString('int|string|null');
            }
            if (!$name_node_type->canCastToUnionType($int_or_string_type, $this->code_base)) {
                Issue::maybeEmit($this->code_base, $this->context, Issue::TypeSuspiciousIndirectVariable, $name_node->lineno, (string)$name_node_type);
                return MixedType::instance(false)->asPHPDocUnionType();
            }
            $name_node = $name_node_type->asSingleScalarValueOrNull();
            if ($name_node === null) {
                return MixedType::instance(false)->asPHPDocUnionType();
            }
            // fall through
        }

        // foo(${42}) is technically valid PHP code, avoid TypeError
        $variable_name =
            (string)$name_node;

        if ($this->context->getScope()->hasVariableWithName($variable_name)) {
            $variable = $this->context->getScope()->getVariableByName(
                $variable_name
            );
            $union_type = $variable->getUnionType();
            if ($union_type->isPossiblyUndefined()) {
                if (LoopCarriedVariables::isSeedType($union_type)) {
                    LoopCarriedVariables::recordReadOfUnassigned($this->code_base, $this->context, $variable_name, $node->lineno, $node->flags, $node);
                    // A variable that is assigned later in the body of a loop and not yet on this path:
                    // it is set by an earlier iteration (e.g. in a state machine), or it is undefined in the first iteration.
                    // Phan can't tell which, and does not know its type.
                    return UnionType::empty();
                }
                if (\Phan\Analysis\ConditionVisitor::isInRecursiveConditionalAnalysis()) {
                    return $union_type->withIsPossiblyUndefined(false);
                }
                if (CorrelatedDefinedness::isDefined($variable, $this->context, $this->code_base)) {
                    // e.g. `if ($a === 'x') { $v = 1; } ... if ($a === 'x') { use($v); }`
                    return $union_type->withIsPossiblyUndefined(false);
                }
                if ($node->flags & PhanAnnotationAdder::FLAG_IGNORE_UNDEF) {
                    if ($this->context->isInGlobalScope()) {
                        $union_type = $union_type->eraseRealTypeSet();
                    }
                    return $union_type->convertUndefinedToNullable();
                }
                $unknown_variables_type = $this->context->getTypeOfPossiblyUnknownVariable($variable_name);
                if ($unknown_variables_type && !$unknown_variables_type->isPossiblyUndefined()) {
                    // e.g. extract($array) may have defined this variable on the branches where it wasn't assigned.
                    return $union_type->withIsPossiblyUndefined(false)->eraseRealTypeSet()->withUnionType($unknown_variables_type);
                }
                if ($this->context->isInGlobalScope()) {
                    $union_type = $union_type->eraseRealTypeSet();
                    if ($this->should_catch_issue_exception) {
                        if (!Config::getValue('ignore_undeclared_variables_in_global_scope')) {
                            $this->emitIssue(
                                Issue::PossiblyUndeclaredGlobalVariable,
                                $node->lineno,
                                $variable_name
                            );
                        }
                    }
                } else {
                    if ($this->should_catch_issue_exception) {
                        $this->emitIssue(
                            Issue::PossiblyUndeclaredVariable,
                            $node->lineno,
                            $variable_name
                        );
                    }
                }
            }

            return $union_type;
        }
        if (Variable::isHardcodedVariableInScopeWithName($variable_name, $this->context->isInGlobalScope())) {
            // @phan-suppress-next-line PhanTypeMismatchReturnNullable variable existence was checked
            return Variable::getUnionTypeOfHardcodedGlobalVariableWithName($variable_name);
        }
        $unknown_variables_type = $this->context->getTypeOfPossiblyUnknownVariable($variable_name);
        if ($unknown_variables_type) {
            // e.g. extract($array) with keys Phan doesn't know may have defined this variable.
            if ($node->flags & PhanAnnotationAdder::FLAG_IGNORE_UNDEF) {
                return $unknown_variables_type->withIsPossiblyUndefined(false)->nullableClone();
            }
            if ($unknown_variables_type->isPossiblyUndefined()) {
                // Only on some of the branches that lead here: this is at most possibly undeclared.
                if ($this->should_catch_issue_exception) {
                    $this->emitIssue(Issue::PossiblyUndeclaredVariable, $node->lineno, $variable_name);
                }
                return $unknown_variables_type->withIsPossiblyUndefined(false)->nullableClone();
            }
            return $unknown_variables_type;
        }
        if ($variable_name === 'this' && Variable::isThisPossiblyBoundLater($this->code_base, $this->context)) {
            // The class of the object that the closure will be bound to is not known, but $this is an object.
            return ObjectType::instance(false)->asRealUnionType();
        }
        if ($node->flags & PhanAnnotationAdder::FLAG_IGNORE_UNDEF) {
            if (!$this->context->isInGlobalScope()) {
                if ($this->should_catch_issue_exception && !(($node->flags & PhanAnnotationAdder::FLAG_INITIALIZES) && $this->context->isInLoop())) {
                    // Warn about `$var ??= expr;`, except when it's done in a loop.
                    $this->emitIssueWithSuggestion(
                        Variable::chooseIssueForUndeclaredVariable($this->context, $variable_name),
                        $node->lineno,
                        [$variable_name],
                        IssueFixSuggester::suggestVariableTypoFix($this->code_base, $this->context, $variable_name)
                    );
                }
                if ($variable_name === 'this') {
                    return ObjectType::instance(false)->asRealUnionType();
                }
                // Be more certain that unknown variables are not set inside of function scopes than the global scope.
                return NullType::instance(false)->asRealUnionType();
            }
            if ($variable_name === 'this') {
                return ObjectType::instance(false)->asRealUnionType();
            }
            if (Config::getValue('ignore_undeclared_variables_in_global_scope')) {
                // e.g. `$x->prop = 1;` in a file that is included: the including file may have defined $x, with any type.
                return MixedType::instance(false)->asPHPDocUnionType();
            }
            return NullType::instance(false)->asPHPDocUnionType();
        }

        // Skip undeclared variable errors when recursively analyzing stored conditional expressions.
        // This prevents false positives when re-analyzing expressions from a different scope
        // (e.g., when analyzing a nested closure that uses a variable defined in the parent closure).
        // See issue #5269 for a similar fix in ConditionVisitor::checkVariablesDefined().
        if (\Phan\Analysis\ConditionVisitor::isInRecursiveConditionalAnalysis()) {
            if ($variable_name === 'this') {
                return ObjectType::instance(false)->asRealUnionType();
            }
            if (!$this->context->isInGlobalScope()) {
                return NullType::instance(false)->asRealUnionType();
            }
            return UnionType::empty();
        }

        if (!($this->context->isInGlobalScope() && Config::getValue('ignore_undeclared_variables_in_global_scope'))) {
            if (!$this->should_catch_issue_exception) {
                throw new IssueException(
                    Issue::fromType(Variable::chooseIssueForUndeclaredVariable($this->context, $variable_name))(
                        $this->context->getFile(),
                        $node->lineno,
                        [$variable_name],
                        IssueFixSuggester::suggestVariableTypoFix($this->code_base, $this->context, $variable_name)
                    )
                );
            }
            Issue::maybeEmitWithParameters(
                $this->code_base,
                $this->context,
                Variable::chooseIssueForUndeclaredVariable($this->context, $variable_name),
                $node->lineno,
                [$variable_name],
                IssueFixSuggester::suggestVariableTypoFix($this->code_base, $this->context, $variable_name)
            );
        }
        if ($variable_name === 'this') {
            return ObjectType::instance(false)->asRealUnionType();
        }

        if (!$this->context->isInGlobalScope()) {
            if (!$this->context->isInLoop()) {
                return NullType::instance(false)->asRealUnionType()->withIsDefinitelyUndefined();
            }
            return NullType::instance(false)->asRealUnionType();
        }

        return UnionType::empty();
    }

    /**
     * Visit a node with kind `\ast\AST_ENCAPS_LIST`
     *
     * @param Node $node (@phan-unused-param)
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitEncapsList(Node $node): UnionType
    {
        $result = '';
        foreach ($node->children as $part) {
            $part_string = $part instanceof Node ? UnionTypeVisitor::unionTypeFromNode(
                $this->code_base,
                $this->context,
                $part,
                $this->should_catch_issue_exception
            )->asSingleScalarValueOrNullOrSelf() : $part;
            if (\is_object($part_string)) {
                return StringType::instance(false)->asRealUnionType();
            }
            $result .= $part_string;
        }
        return LiteralStringType::instanceForValue($result, false)->asRealUnionType();
    }

    /**
     * Visit a node with kind `\ast\AST_CONST`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitConst(Node $node): UnionType
    {
        // Figure out the name of the constant if it's
        // a string.
        $constant_name = $node->children['name']->children['name'] ?? '';

        // If the constant is referring to the current
        // class, return that as a type
        if (Type::isSelfTypeString($constant_name) || Type::isStaticTypeString($constant_name)) {
            return Type::fromStringInContext($constant_name, $this->context, Type::FROM_NODE, $this->code_base)->asRealUnionType();
        }

        try {
            $constant = (new ContextNode(
                $this->code_base,
                $this->context,
                $node
            ))->getConst();
        } catch (IssueException) {
            // Ignore, we may not have loaded the constant yet
            return UnionType::empty();
        }

        return $constant->getUnionType();
    }

    /**
     * @throws UnanalyzableException
     */
    public function visitClass(Node $node): UnionType
    {
        if ($node->flags & ast\flags\CLASS_ANONYMOUS) {
            $class_name =
                (new ContextNode(
                    $this->code_base,
                    $this->context,
                    $node
                ))->getUnqualifiedNameForAnonymousClass();
        } else {
            $class_name = (string)$node->children['name'];
        }

        if ($class_name === '') {
            // Should only occur with --use-fallback-parser
            throw new UnanalyzableException($node, "Class name cannot be empty");
        }

        // @phan-suppress-next-line PhanThrowTypeMismatchForCall
        return FullyQualifiedClassName::fromStringInContext(
            $class_name,
            $this->context
        )->asType()->asRealUnionType();
    }

    /**
     * Visit a node with kind `\ast\AST_CLASS_CONST`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     *
     * @throws IssueException
     * An exception is thrown if we can't find the constant
     */
    public function visitClassConst(Node $node): UnionType
    {
        try {
            $constant = (new ContextNode(
                $this->code_base,
                $this->context,
                $node
            ))->getClassConst();
            $union_type = $constant->getUnionType();
            if ($constant->isFinal()) {
                return $union_type;
            }
            $class_node = $node->children['class'];
            if (!$class_node instanceof Node || $class_node->kind !== ast\AST_NAME) {
                // ignore nonsense like (0)::class, and dynamic accesses such as $var::CLASS
                return $union_type->eraseRealTypeSet();
            }

            // Check for narrowed constant types (e.g., after if (static::CONST !== null))
            // This check must come BEFORE eraseRealTypeSet() so the narrowed type takes precedence
            $class_name = $class_node->children['name'];
            if (\is_string($class_name) && \in_array(\strtolower($class_name), ['self', 'static', 'parent'], true)) {
                $const_name = $node->children['const'];
                if (\is_string($const_name)) {
                    $is_override_possibly_undefined = false;
                    $override_union_type = $this->context->getClassConstantIfOverridden($const_name, $is_override_possibly_undefined);
                    // (If the type was narrowed only on some of the branches that lead here, the constant has its declared type)
                    if ($override_union_type !== null && !$is_override_possibly_undefined) {
                        // There was an earlier narrowing in scope such as `if (static::CONST !== null)`
                        // Note: $override_union_type might be empty if narrowing removed all types,
                        // which can happen when narrowing `static::CONST !== null` where the base class has `const CONST = null`
                        return $override_union_type;
                    }
                }
            }

            if (\strcasecmp($class_node->children['name'], 'static') === 0) {
                if ($this->context->isInClassScope() && $this->context->getClassInScope($this->code_base)->isFinal()) {
                    // static::X should be treated like self::X in a final class.
                    return $union_type;
                }
                return self::typeOfOverridableClassConstant($this->code_base, $constant, $union_type);
            }

            return $union_type;
        } catch (NodeException) {
            // ignore, this should warn elsewhere
        }

        return UnionType::empty();
    }

    /**
     * Returns the type of `static::NAME`, where a subclass may override the constant with another value.
     *
     * - A constant with a declared type (PHP 8.3) has that type, which an override must be compatible with.
     * - A constant with a `(at)var` type has that type.
     * - Otherwise, the value is only an example: `null` is unknown, `true` and `false` are `bool`,
     *   and an array shape is a generic array (`['a' => 1]` is `array<string,int>`).
     *   A literal string or int is kept: it is often a class name (`static::MODEL::find()`),
     *   and the real type is not kept, so it is not used to report impossible comparisons.
     */
    private static function typeOfOverridableClassConstant(CodeBase $code_base, ClassConstant $constant, UnionType $union_type): UnionType
    {
        if ($constant->hasDeclaredType()) {
            $real_union_type = $union_type->getRealUnionType();
            if (!$real_union_type->isEmpty()) {
                return $real_union_type;
            }
        }
        $comment = $constant->getComment();
        if (!$comment) {
            // A constant imported from a trait has no comment of its own: read the one of the constant of the trait
            $real_defining_fqsen = $constant->getRealDefiningFQSEN();
            if ($real_defining_fqsen !== $constant->getFQSEN() && $code_base->hasClassConstantWithFQSEN($real_defining_fqsen)) {
                $comment = $code_base->getClassConstantByFQSEN($real_defining_fqsen)->getComment();
            }
        }
        foreach ($comment?->getVariableList() ?? [] as $var) {
            $var_union_type = $var->getUnionType();
            if (!$var_union_type->isEmpty()) {
                return $var_union_type->eraseRealTypeSet();
            }
            break;
        }
        if ($union_type->isNull()) {
            // E.g. `const NAME = null;`, which subclasses override with a value of any type.
            return UnionType::empty();
        }
        return $union_type->withFlattenedTopLevelArrayShapeTypeInstances()->asMappedUnionType(static function (Type $type): Type {
            return $type instanceof TrueType || $type instanceof FalseType ? BoolType::instance($type->isNullable()) : $type;
        })->eraseRealTypeSet();
    }

    /**
     * Visit a node with kind `\ast\AST_CLASS_NAME`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     *
     * @throws IssueException
     * An exception is thrown if we can't find the constant
     */
    public function visitClassName(Node $node): UnionType
    {
        $class_node = $node->children['class'];
        try {
            $class_list = (new ContextNode(
                $this->code_base,
                $this->context,
                $class_node
            ))->getClassList(false, ContextNode::CLASS_LIST_ACCEPT_OBJECT_OR_CLASS_NAME, null, true, false);
        } catch (IssueException $exception) {
            if ($this->should_catch_issue_exception) {
                Issue::maybeEmitInstance($this->code_base, $this->context, $exception->getIssueInstance());
                return ClassStringType::instance(false)->asRealUnionType();
            }
            throw $exception;
        } catch (CodeBaseException $exception) {
            $exception_fqsen = $exception->getFQSEN();
            // We might still be in the parse phase.
            // Throw the same IssueException that would be thrown in Phan 1 and let the caller decide how to handle this.
            $new_exception = new IssueException(
                Issue::fromType(Issue::UndeclaredClassReference)(
                    $this->context->getFile(),
                    $node->lineno,
                    [(string)$exception_fqsen],
                    IssueFixSuggester::suggestSimilarClassForGenericFQSEN($this->code_base, $this->context, $exception_fqsen)
                )
            );
            if ($this->should_catch_issue_exception) {
                Issue::maybeEmitInstance($this->code_base, $this->context, $new_exception->getIssueInstance());
                return LiteralStringType::instanceForValue(
                    \ltrim($exception_fqsen->__toString(), '\\'),
                    false
                )->asRealUnionType();
            }
            throw $new_exception;
        }
        if (!$class_list) {
            return ClassStringType::instance(false)->asRealUnionType();
        }
        $name = $class_node->children['name'] ?? null;
        // static::class and $expr::class (e.g. $this::class) are the name of the runtime class, which may be any subclass
        // of a class that is not final. It is not the literal name of that class (e.g. as an array key): use class-string<TheClass>.
        $may_be_subclass = $class_node->kind !== \ast\AST_NAME || (\is_string($name) && \strcasecmp($name, 'static') === 0);
        $types = [];
        $is_exact = true;
        foreach ($class_list as $class) {
            if ($may_be_subclass && !$class->isFinal()) {
                $types[] = Type::fromType(ClassStringType::instance(false), [$class->getFQSEN()->asType()->asPHPDocUnionType()]);
                $is_exact = false;
                continue;
            }
            $types[] = LiteralStringType::instanceForValue(
                \ltrim($class->getFQSEN()->__toString(), '\\'),
                false
            );
        }
        return UnionType::of($types, $is_exact ? $types : [ClassStringType::instance(false)]);
    }

    /**
     * Visit a node with kind `\ast\AST_NULLSAFE_PROP`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     * @override
     */
    public function visitNullsafeProp(Node $node): UnionType
    {
        $full_expr_type = UnionTypeVisitor::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node->children['expr'],
            $this->should_catch_issue_exception
        );
        $expr_type = $full_expr_type->getRealUnionType();
        $result = $this->analyzeProp($node, false);
        if (ContextNode::isDefinitelyNull($full_expr_type)) {
            // The property is never accessed (and ContextNode::getProperty() does not report it),
            // including when the receiver is only known to be null from phpdoc (an empty real type).
            return NullType::instance(false)->asRealUnionType();
        }
        if ($expr_type->isEmpty()) {
            return $result->nullableClone();
        }
        if ($expr_type->isNull()) {
            return NullType::instance(false)->asRealUnionType();
        }
        if ($expr_type->containsNullableOrUndefined()) {
            return $result->nullableClone();
        }
        return $result;
    }

    /**
     * Visit a node with kind `\ast\AST_PROP`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitProp(Node $node): UnionType
    {
        return $this->analyzeProp($node, false);
    }

    /**
     * Is $union_type, the inferred type of $property, only null because the property has no declared or documented type
     * and the only assignment to it that was analyzed so far is of null?
     *
     * The assignments of other values may not have been analyzed yet, or may have had unknown types.
     * Like a default value of null (ParseVisitor::addProperty()), this does not prove that the property is null.
     */
    private static function isUnprovenNullOfProperty(Property $property, UnionType $union_type): bool
    {
        return $union_type->isNull()
            && $property->getRealUnionType()->isEmpty()
            && $property->getPHPDocUnionType()->isEmpty()
            // (Not the property that stands for the result of __get())
            && !$property->isDynamicProperty()
            && !$property->isFromPHPDoc();
    }

    /**
     * Did the analysis of the body of $function see a `return` of an expression of an unknown type?
     * (For an inherited method, the body is analyzed as the method of the class that declares it, which the return type comes from)
     */
    private static function hasReturnOfUnknownType(CodeBase $code_base, FunctionInterface $function): bool
    {
        if ($function->getPhanFlags() & Flags::HAS_RETURN_OF_UNKNOWN_TYPE) {
            return true;
        }
        if (!($function instanceof Method)) {
            return false;
        }
        $defining_fqsen = $function->getDefiningFQSEN();
        return $defining_fqsen !== $function->getFQSEN()
            && $code_base->hasMethodWithFQSEN($defining_fqsen)
            && ($code_base->getMethodByFQSEN($defining_fqsen)->getPhanFlags() & Flags::HAS_RETURN_OF_UNKNOWN_TYPE) !== 0;
    }

    /**
     * Analyzes a node with kind `\ast\AST_PROP` or `\ast\AST_STATIC_PROP`
     *
     * @param Node $node
     * The instance/static property access node.
     *
     * @param bool $is_static
     * True if this is a static property fetch,
     * false if this is an instance property fetch.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    private function analyzeProp(Node $node, bool $is_static): UnionType
    {
        // Either expr(instance) or class(static) is set
        $expr_node = $node->children['expr'] ?? null;
        $prop_name = $node->children['prop'];
        $stdclass_shape_union = null;
        if (\is_string($prop_name) && $expr_node instanceof Node) {
            $stdclass_shape_union = $this->inferStdClassShapePropertyType($expr_node, $prop_name);
        }
        try {
            $property = (new ContextNode(
                $this->code_base,
                $this->context,
                $node
            ))->getProperty($is_static);

            // A magic property that a subclass declared for an inherited non-public property is not write-only
            // where the real property is accessible: the real property's own restrictions apply there.
            $access_property = $property->getRealPropertyAccessibleFrom($this->code_base, $this->context, true) ?? $property;
            if ($access_property->isWriteOnly()) {
                $this->emitIssue(
                    $access_property->isFromPHPDoc() ? Issue::AccessWriteOnlyMagicProperty : Issue::AccessWriteOnlyProperty,
                    $node->lineno,
                    $access_property->asPropertyFQSENString(),
                    $access_property->getContext()->getFile(),
                    $access_property->getContext()->getLineNumberStart()
                );
            }

            if ($expr_node instanceof Node &&
                    $expr_node->kind === ast\AST_VAR
            ) {
                $var_name = $expr_node->children['name'];
                if ($var_name === 'this') {
                    $override_union_type = $this->context->getThisPropertyIfOverridden($property->getName());
                    if ($override_union_type) {
                        $this->warnIfPossiblyUndefinedProperty($node, $property->getName(), $override_union_type);
                        // There was an earlier assignment in scope such as `$this->prop = 2;`
                        return $override_union_type;
                    }
                } elseif (is_string($var_name)) {
                    // Check for narrowed parameter/variable property types (e.g., after `if ($param->prop !== null)`)
                    $override_union_type = $this->context->getVariablePropertyIfOverridden($var_name, $property->getName());
                    if ($override_union_type) {
                        $this->warnIfPossiblyUndefinedProperty($node, $property->getName(), $override_union_type);
                        // There was an earlier type narrowing in scope such as `if ($param->prop !== null)`
                        return $override_union_type;
                    }
                }
            } elseif ($expr_node instanceof Node && ($expr_node->kind === ast\AST_PROP || $expr_node->kind === ast\AST_NULLSAFE_PROP || $expr_node->kind === ast\AST_STATIC_PROP)) {
                // `$this->a->prop`, `$x->a->prop`, `$x?->a->prop`, `self::$a->prop` after `$this->a = new A(); $this->a->prop = 2;` (see PropertyWrites::getReceiverKey())
                $receiver_key = PropertyWrites::getReceiverKey($this->code_base, $this->context, $expr_node);
                if ($receiver_key !== null) {
                    $override_union_type = $this->context->getVariablePropertyIfOverridden($receiver_key, $property->getName());
                    if ($override_union_type) {
                        $this->warnIfPossiblyUndefinedProperty($node, $property->getName(), $override_union_type);
                        return $override_union_type;
                    }
                }
            }

            // Check for narrowed static property types (e.g., after `if (self::$prop !== null)`)
            if ($is_static) {
                // (`self::$prop`, `static::$prop`, `parent::$prop`, and `ClassName::$prop`: see PropertyWrites::getStaticPropertyKey())
                $override_key = $this->context->getScope()->hasVariableWithName(Context::VAR_NAME_STATIC_PROPERTIES)
                    ? PropertyWrites::getStaticPropertyKey($this->code_base, $this->context, $node)
                    : null;
                if ($override_key !== null) {
                    $is_override_possibly_undefined = false;
                    $override_union_type = $this->context->getStaticPropertyIfOverridden($override_key, $is_override_possibly_undefined);
                    if ($override_union_type) {
                        if ($is_override_possibly_undefined) {
                            // The type was narrowed only on some of the branches that lead here: on the others, the property has its declared type.
                            return $override_union_type->withUnionType($property->getUnionType()->withStaticResolvedInContext($property->getContext()));
                        }
                        // There was an earlier type narrowing in scope such as `if (self::$prop !== null)`
                        return $override_union_type;
                    }
                }
            }

            $union_type = $property->getUnionType()->withStaticResolvedInContext($property->getContext());
            // `$this->prop` that was not assigned in this scope (see getThisPropertyIfOverridden() above)
            $is_unproven_null_ignored = !$is_static && $expr_node instanceof Node && $expr_node->kind === ast\AST_VAR && $expr_node->children['name'] === 'this';
            if ($is_unproven_null_ignored && self::isUnprovenNullOfProperty($property, $union_type)) {
                $union_type = UnionType::empty();
            }

            // Map template types to concrete types
            if ($union_type->hasTemplateTypeRecursive()) {
                // Get the type of the object to which the property belongs
                $expression_type = UnionTypeVisitor::unionTypeFromNode(
                    $this->code_base,
                    $this->context,
                    $expr_node,
                    $this->should_catch_issue_exception
                );

                $union_type = $union_type->withTemplateParameterTypeMapKeepingUnknownMembers(
                    $expression_type->getTemplateParameterTypeMap($this->code_base)
                );

                return $union_type;
            } elseif (!$is_static) {
                // Inherit any new additional inferred union types from the declaring class,
                // unless the property type has template types.
                $defining_fqsen = $property->getDefiningFQSEN();
                $declaring_property = $property;
                if ($property->getFQSEN() !== $defining_fqsen) {
                    $declaring_property = null;
                    if ($this->code_base->hasPropertyWithFQSEN($defining_fqsen)) {
                        $declaring_property = $this->code_base->getPropertyByFQSEN($defining_fqsen);
                        if ($property->isFromPHPDoc() && !$declaring_property->isFromPHPDoc()) {
                            // $property is the magic property for a real property that is inaccessible here:
                            // use the magic property of the declaring class, not the real property.
                            $declaring_property = $declaring_property->getMagicPropertyForInaccessibleScope() ?? $declaring_property;
                        }
                        $declaring_union_type = $declaring_property->getUnionType();
                        if ($is_unproven_null_ignored && self::isUnprovenNullOfProperty($declaring_property, $declaring_union_type)) {
                            $declaring_union_type = $union_type;
                        }
                        if ($declaring_union_type !== $union_type && !$declaring_union_type->hasTemplateTypeRecursive()) {
                            $union_type = $union_type->withUnionType($declaring_union_type);
                        }
                    }
                }
                // If the declaring property redeclares (overrides) an ancestor's property,
                // e.g. to widen visibility or via @inheritDoc, and declares no type of its own,
                // inherit the ancestor's declared/inferred type (following the override chain).
                if ($declaring_property &&
                    $declaring_property->getPHPDocUnionType()->isEmpty() &&
                    $declaring_property->getRealUnionType()->isEmpty()) {
                    $overridden_union_type = $this->getOverriddenPropertyUnionType($declaring_property, $is_unproven_null_ignored)
                        ->withStaticResolvedInContext($property->getContext());
                    if (!$overridden_union_type->isEmpty() && $overridden_union_type !== $union_type
                        && !$overridden_union_type->hasTemplateTypeRecursive()) {
                        $union_type = $union_type->withUnionType($overridden_union_type);
                    }
                }
            }

            if ($union_type->isEmptyArrayShape() && $property->getPHPDocUnionType()->isEmpty()) {
                return UnionType::of(
                    [ArrayType::instance($union_type->containsNullable())],
                    $property->getRealUnionType()->getTypeSet()
                );
            }
            if ($stdclass_shape_union !== null && !$stdclass_shape_union->isEmpty()) {
                // For stdClass dynamic properties, the global property accumulates types
                // across all scopes. The shape-derived type is scope-specific and more
                // precise, so return it directly rather than merging with the global type.
                if ($property->isDynamicProperty()
                    && $property->getClassFQSEN() === FullyQualifiedClassName::getStdClassFQSEN()
                ) {
                    return $stdclass_shape_union;
                }
                $union_type = $union_type->withUnionType($stdclass_shape_union);
            }
            return $union_type;
        } catch (IssueException $exception) {
            Issue::maybeEmitInstance(
                $this->code_base,
                $this->context,
                $exception->getIssueInstance()
            );
        } catch (CodeBaseException $exception) {
            $exception_fqsen = $exception->getFQSEN();
            $suggestion = null;
            $property_name = $node->children['prop'];
            if ($exception_fqsen instanceof FullyQualifiedClassName && $this->code_base->hasClassWithFQSEN($exception_fqsen)) {
                $suggestion_class = $this->code_base->getClassByFQSEN($exception_fqsen);
                $suggestion = IssueFixSuggester::suggestSimilarProperty(
                    $this->code_base,
                    $this->context,
                    $suggestion_class,
                    $property_name,
                    false
                );
            }
            $this->emitIssueWithSuggestion(
                Issue::UndeclaredProperty,
                $node->lineno,
                ["{$exception_fqsen}->{$property_name}"],
                $suggestion
            );
        } catch (UnanalyzableMagicPropertyException $exception) {
            $get_type = $exception->getClass()->getMethodByName($this->code_base, '__get')->getUnionType();
            // A type from a plugin is not guaranteed at run time: the real type is still that of __get()
            return $this->getMagicPropertyTypeFromPlugins($node, $exception->getPropName())?->withRealTypeSet($get_type->getRealTypeSet()) ?? $get_type;
        } catch (NodeException) {
            // Swallow it. There are some constructs that we
            // just can't figure out.
        }
        $property_name ??= $node->children['prop'];
        if (\is_string($property_name) && $expr_node instanceof Node &&
                $expr_node->kind === ast\AST_VAR &&
                $expr_node->children['name'] === 'this'
        ) {
            $override_union_type = $this->context->getThisPropertyIfOverridden($property_name);
            if ($override_union_type) {
                $this->warnIfPossiblyUndefinedProperty($node, $property_name, $override_union_type);
                // There was an earlier expression such as `$this->prop = 2;`
                // fwrite(STDERR, "Saw override '$override_union_type' for $property\n");
                return $override_union_type;
            }
        }

        if ($stdclass_shape_union !== null && !$stdclass_shape_union->isEmpty()) {
            return $stdclass_shape_union;
        }
        $receiver_node = $expr_node ?? $node->children['class'] ?? null;
        if ($receiver_node instanceof Node && (new ContextNode($this->code_base, $this->context, $node))->isShortCircuitedNullsafeChain($receiver_node)) {
            // e.g. `->prop` in `$x?->method()->prop` when $x is null: PHP short-circuits the whole chain to null
            // (and ContextNode::getProperty() does not report it).
            return NullType::instance(false)->asRealUnionType();
        }

        return UnionType::empty();
    }

    /**
     * Returns the type of a read of a property that PHP reads through `__get()` according to the plugins (MagicPropertyCapability),
     * or null if it is not known for every class of the object.
     *
     * @param Node $node an AST_PROP or AST_NULLSAFE_PROP
     */
    private function getMagicPropertyTypeFromPlugins(Node $node, string $property_name): ?UnionType
    {
        $plugin_set = ConfigPluginSet::instance();
        if (!$plugin_set->hasMagicPropertyPlugins()) {
            return null;
        }
        $expr_node = $node->children['expr'] ?? null;
        if (!($expr_node instanceof Node)) {
            return null;
        }
        try {
            $object_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $expr_node, false);
            if (ContextNode::hasAlternativeThatIsNotAKnownClass($this->code_base, $object_type)) {
                // `$x->author` with `Post|object`: not known for every alternative
                return null;
            }
            $result = null;
            foreach ($this->classListFromNode($expr_node) as $class) {
                if ($class->hasPropertyWithName($this->code_base, $property_name) || !$class->hasGetMethod($this->code_base)) {
                    return null;
                }
                $type = $plugin_set->getMagicPropertyType($this->code_base, $this->context, $class, $object_type, $property_name);
                if (!$type) {
                    return null;
                }
                $result = $result instanceof UnionType ? $result->withUnionType($type) : $type;
            }
        } catch (Exception) {
            return null;
        }
        return $result;
    }

    /**
     * Compute the union type inherited from the ancestor property that $property redeclares
     * (overrides), following the override chain. The defining property's union type is used so
     * that types declared or inferred on the original definition (e.g. from assignments) are
     * included. Returns the empty union type if $property does not redeclare an ancestor property.
     *
     * @param bool $is_unproven_null_ignored whether to leave out an inferred type for which isUnprovenNullOfProperty() holds
     */
    private function getOverriddenPropertyUnionType(Property $property, bool $is_unproven_null_ignored): UnionType
    {
        $overridden_fqsen = $property->getOverriddenFQSEN();
        if (!$overridden_fqsen || !$this->code_base->hasPropertyWithFQSEN($overridden_fqsen)) {
            return UnionType::empty();
        }
        $overridden_property = $this->code_base->getPropertyByFQSEN($overridden_fqsen);
        // Prefer the defining property so that types inferred on the original definition
        // (e.g. from assignments within the ancestor class) are included.
        $defining_fqsen = $overridden_property->getDefiningFQSEN();
        if ($defining_fqsen !== $overridden_property->getFQSEN() && $this->code_base->hasPropertyWithFQSEN($defining_fqsen)) {
            $typed_property = $this->code_base->getPropertyByFQSEN($defining_fqsen);
        } else {
            $typed_property = $overridden_property;
        }
        $union_type = $typed_property->getUnionType();
        if ($is_unproven_null_ignored && self::isUnprovenNullOfProperty($typed_property, $union_type)) {
            $union_type = UnionType::empty();
        }
        // If the overridden property is itself an untyped redeclaration, keep walking the chain.
        if ($overridden_property->getPHPDocUnionType()->isEmpty() && $overridden_property->getRealUnionType()->isEmpty()) {
            $union_type = $union_type->withUnionType($this->getOverriddenPropertyUnionType($overridden_property, $is_unproven_null_ignored));
        }
        return $union_type;
    }

    private function inferStdClassShapePropertyType(?Node $expr_node, string $property_name): ?UnionType
    {
        if (!$expr_node instanceof Node) {
            return null;
        }
        $expr_union_type = UnionTypeVisitor::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $expr_node,
            $this->should_catch_issue_exception
        );
        if ($expr_union_type->isEmpty()) {
            return null;
        }
        $builder = new UnionTypeBuilder();
        $is_possibly_undefined = false;
        $missing_on_some_shape = false;
        $saw_shape = false;
        foreach ($expr_union_type->getTypeSet() as $type) {
            if (!($type instanceof StdClassShapeType)) {
                if (self::isPlainStdClassType($type)) {
                    $missing_on_some_shape = true;
                }
                continue;
            }
            $saw_shape = true;
            $field_union = $type->getFieldType($property_name);
            if ($field_union === null) {
                $missing_on_some_shape = true;
                continue;
            }
            if ($field_union->isPossiblyUndefined()) {
                $is_possibly_undefined = true;
                $field_union = $field_union->withIsPossiblyUndefined(false);
            }
            $builder->addUnionType($field_union);
        }
        $result_union = $builder->getPHPDocUnionType();
        if ($result_union->isEmpty()) {
            return null;
        }
        if ($is_possibly_undefined || ($missing_on_some_shape && $saw_shape)) {
            $result_union = $result_union->withIsPossiblyUndefined(true);
        }
        return $result_union;
    }

    private static function isPlainStdClassType(Type $type): bool
    {
        return !($type instanceof StdClassShapeType)
            && $type->getNamespace() === '\\'
            && $type->getName() === StdClassShapeType::NAME;
    }

    private function warnIfPossiblyUndefinedProperty(Node $node, string $prop_name, UnionType $union_type): void
    {
        if (!$union_type->isPossiblyUndefined()) {
            return;
        }
        $this->emitIssue(
            Issue::PossiblyUnsetPropertyOfThis,
            $node->lineno,
            '$this->' . $prop_name
        );
    }

    /**
     * Visit a node with kind `\ast\AST_STATIC_PROP`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitStaticProp(Node $node): UnionType
    {
        return $this->analyzeProp($node, true);
    }


    /**
     * Visit a node with kind `\ast\AST_CALL`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     *
     * @throws FQSENException if the fqsen for the called function is empty/invalid
     */
    public function visitCall(Node $node): UnionType
    {
        $expression = $node->children['expr'];
        $function_list_generator = (new ContextNode(
            $this->code_base,
            $this->context,
            $expression
        ))->getFunctionFromNode(true);

        $possible_types = null;
        foreach ($function_list_generator as $function) {
            $function->analyzeReturnTypes($this->code_base);  // For daemon/server mode, call this to consistently ensure accurate return types.

            $function_types = $this->getDependentReturnTypeOfCall($function, $node);
            if ($function instanceof Func
                && $function->isClosure()
                && !$function_types->isStaticResolutionNoOp()
                && $function->getContext()->getScope()->isInTraitScope()
                && !($this->context->isInClassScope() && $this->context->getClassFQSEN() === $function->getContext()->getClassFQSEN())) {
                // `self` and `static` in the signature of a closure declared in a trait are left unresolved: they refer to the class using the trait.
                // That class is not known where the closure is called outside of the trait
                // (it is not the class of the caller, and not the trait), so the result of the call is unknown there.
                // The whole result is unknown, also when the callable may be another function with a known return type.
                return UnionType::empty();
            }
            if ($possible_types) {
                '@phan-var UnionType $possible_types';
                $possible_types = $possible_types->withUnionType($function_types);
            } else {
                $possible_types = $function_types;
            }
        }

        return $possible_types ?? UnionType::empty();
    }

    /**
     * @param Node $node a call
     * @return ?Context the context to resolve `static` in the return type in, if it is not the class of the method:
     * the closure created by `parent::method(?)` in a class keeps the called class, as a call of `parent::method()` does.
     * @internal
     */
    public static function getStaticContextOfPartialApplication(Context $context, Node $node): ?Context
    {
        if ($node->kind !== ast\AST_STATIC_CALL || !$context->isInClassScope()) {
            return null;
        }
        $class_node = $node->children['class'];
        if ($class_node instanceof Node && $class_node->kind === ast\AST_NAME && \strcasecmp((string)$class_node->children['name'], 'parent') === 0) {
            return $context;
        }
        return null;
    }

    /**
     * @return UnionType - the union type of the result of the call, or of the closure generated by first-class callable conversion
     */
    private function getDependentReturnTypeOfCall(FunctionInterface $function, Node $node): UnionType
    {
        if ($node->children['args']->kind === ast\AST_CALLABLE_CONVERT) {
            // First-class callable syntax, or partial function application (php 8.6+)
            return PartialApplication::createClosureUnionType($function, $node->children['args'], self::getStaticContextOfPartialApplication($this->context, $node));
        } elseif ($function->hasDependentReturnType()) {
            return $function->getDependentReturnType($this->code_base, $this->context, ArgumentType::normalizeNamedArgs($node->children['args']->children ?? [], $function));
        }
        $union_type = $function->getUnionType();
        if ($union_type->isNull() && self::hasReturnOfUnknownType($this->code_base, $function)) {
            // `return null;` and `return $x->unknown();`: the inferred return type is only null because the type of the other return is unknown.
            // That does not prove that the function returns null.
            return $union_type->withType(MixedType::instance(false));
        }
        return $union_type;
    }

    /**
     * Visit a node with kind `\ast\AST_STATIC_CALL`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitStaticCall(Node $node): UnionType
    {
        if (ParentPropertyHookCall::isParentHookCall($this->context, $node)) {
            return ParentPropertyHookCall::getUnionType($this->code_base, $this->context, $node);
        }
        return $this->visitMethodCall($node);
    }

    /**
     * Returns true for the `parent` of `parent::foo()` in a class
     */
    private function isParentClassNode(Node|string|null $static_class_node): bool
    {
        return $static_class_node instanceof Node &&
            $static_class_node->kind === ast\AST_NAME &&
            \is_string($static_class_node->children['name']) &&
            \strcasecmp($static_class_node->children['name'], 'parent') === 0 &&
            $this->context->isInClassScope();
    }

    /**
     * Returns $method (of the parent class) with the template types of the parent class
     * replaced by the arguments of `(at)extends Base<X>` of the class in scope,
     * or null if that is not done (and the template types are resolved as for other calls).
     * Template types that $method declares itself are kept.
     */
    /**
     * @return UnionType the types of $union_type (the object of a method call) that can be an instance of $class,
     * for the template types of a method of $class: `A<int>|B<string>` is `A<int>` for a method of A.
     * Types other than objects of a known class are kept, and so is all of $union_type if none of its types is an instance of $class.
     */
    private function objectTypesOfClass(UnionType $union_type, Clazz $class): UnionType
    {
        if ($union_type->typeCount() < 2) {
            return $union_type;
        }
        $class_fqsen = $class->getFQSEN();
        $class_type = $class_fqsen->asType();
        $result = $union_type;
        $has_instance = false;
        foreach ($union_type->getTypeSet() as $type) {
            // (An intersection type is an instance of the class if one of its parts is: `A<int>&Marker`)
            $parts = $type instanceof IntersectionType ? $type->getTypeParts() : [$type];
            $has_known_class = false;
            $is_instance = false;
            foreach ($parts as $part) {
                if (!$part->isObjectWithKnownFQSEN()) {
                    continue;
                }
                $has_known_class = true;
                if ($part->asFQSEN() === $class_fqsen || $part->isSubclassOf($class_type, $this->code_base)) {
                    $is_instance = true;
                    break;
                }
            }
            if ($is_instance) {
                $has_instance = true;
            } elseif ($has_known_class) {
                $result = $result->withoutType($type);
            }
        }
        return $has_instance ? $result : $union_type;
    }

    /**
     * @return bool whether $union_type (the object of a call of $method, a method of the generic class $class with a conditional return type
     * that tests a template type of the class) has a type of $class without template arguments next to other types: `Tree<'scalar'>|Tree`.
     * resolveTemplateType() would substitute the template arguments of the other types alone, but the default of the template type
     * (or any type) is possible for the type without them (see Method::withConditionalReturnTypeResolvedForObject()).
     */
    private static function hasObjectWithoutTemplateArgumentsBesideOthers(UnionType $union_type, Clazz $class, Method $method): bool
    {
        if ($union_type->typeCount() < 2 || !$method->getConditionalReturnType()?->hasTemplateTypeSubject() || !$class->getTemplateTypeMap()) {
            return false;
        }
        $class_fqsen = $class->getFQSEN();
        foreach ($union_type->getTypeSet() as $type) {
            // (Also as a part of an intersection type: `Tree<'scalar'>|(Tree&Marker)`)
            foreach ($type instanceof IntersectionType ? $type->getTypeParts() : [$type] as $part) {
                if ($part->isObjectWithKnownFQSEN() && $part->asFQSEN() === $class_fqsen && !$part->getTemplateParameterTypeList()) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param list<Node|int|string|float|UnionType> $args
     * @return ?UnionType the union of the types that the template types used in $declared_union_type (the return type of a call of $method)
     * have for this call, from the arguments and from the object $object_union_type. null if one of them is not known.
     */
    private function getTypesOfTemplateTypesForCall(Method $method, UnionType $declared_union_type, array $args, UnionType $object_union_type, Clazz $class): ?UnionType
    {
        $template_type_map = $method->getTemplateTypeMapForCall($this->code_base, $this->context, $args) ?? [];
        $template_type_map += $this->objectTypesOfClass($object_union_type, $class)->getTemplateParameterTypeMap($this->code_base, true);
        $result = UnionType::empty();
        foreach ($declared_union_type->getTypesRecursively() as $type) {
            if (!($type instanceof TemplateType)) {
                continue;
            }
            $template_union_type = $template_type_map[$type->getName()] ?? null;
            if (!$template_union_type) {
                return null;
            }
            $result = $result->withUnionType($template_union_type);
        }
        return $result;
    }

    private function withParentClassTemplateTypes(Method $method): ?Method
    {
        if (!$method->hasTemplateType()) {
            // Nothing to substitute in the parameter and return types (e.g. most calls of parent::__construct())
            return null;
        }
        $parent_type_option = $this->context->getClassInScope($this->code_base)->getParentTypeOption();
        if (!$parent_type_option->isDefined()) {
            return null;
        }
        $template_map = $parent_type_option->get()->getTemplateParameterTypeMap($this->code_base, true);
        $method_template_names = [];
        foreach ($method->getOwnTemplateTypeList() as $method_template_type) {
            $method_template_names[$method_template_type->getName()] = true;
            unset($template_map[$method_template_type->getName()]);
        }
        if (!$template_map) {
            return null;
        }
        if ($method_template_names) {
            foreach ($template_map as $union_type) {
                if (self::hasTemplateTypeWithName($union_type, $method_template_names)) {
                    // E.g. `(at)extends Base<U>` for a method of Base with its own `(at)template U`:
                    // the template types of the method are resolved from the arguments by name, which would also replace the U of the class.
                    return null;
                }
            }
        }
        return $method->cloneWithClassTemplateParameterTypeMap($template_map);
    }

    /**
     * @param array<string,true> $names
     */
    private static function hasTemplateTypeWithName(UnionType $union_type, array $names): bool
    {
        foreach ($union_type->getTypesRecursively() as $type) {
            if ($type instanceof TemplateType) {
                if (isset($names[$type->getName()])) {
                    return true;
                }
            } elseif ($type instanceof IntersectionType) {
                // getTypesRecursively() yields the parts of an intersection, but not what they are made of
                foreach ($type->getTypeParts() as $part) {
                    if (self::hasTemplateTypeWithName($part->asPHPDocUnionType(), $names)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Visit a node with kind `\ast\AST_NULLSAFE_METHOD_CALL`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitNullsafeMethodCall(Node $node): UnionType
    {
        $expr_type = UnionTypeVisitor::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node->children['expr'],
            $this->should_catch_issue_exception
        );
        $result = $this->visitMethodCall($node);
        if (ContextNode::isDefinitelyNull($expr_type)) {
            // The method is never called (and ContextNode::getMethod() does not report it)
            return NullType::instance(false)->asRealUnionType();
        }
        if ($result->isEmpty()) {
            return $result->nullableClone();
        }
        if ($expr_type->isNull()) {
            return NullType::instance(false)->asRealUnionType();
        }
        if ($expr_type->containsNullableOrUndefined()) {
            return $result->nullableClone();
        }
        return $result;
    }

    /**
     * Visit a node with kind `\ast\AST_METHOD_CALL`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitMethodCall(Node $node): UnionType
    {
        $method_name = $node->children['method'] ?? '';

        // Give up on any complicated nonsense where the
        // method name is a variable such as in
        // `$variable->$function_name()`.
        if ($method_name instanceof Node) {
            $method_name = $this->__invoke($method_name)->asSingleScalarValueOrNullOrSelf();
            if (!is_string($method_name)) {
                return UnionType::empty();
            }
        }

        // Method names can some times turn up being
        // other method calls.
        if (!is_string($method_name)) {
            $method_name = (string)$method_name;
        }

        try {
            $static_class_node = $node->children['class'] ?? null;
            $class_node = $static_class_node ?? $node->children['expr'];
            if (!($class_node instanceof Node)) {
                // E.g. `'string_literal'->method()`
                // Other places will also emit NonClassMethodCall for the same node
                $this->emitIssue(
                    Issue::NonClassMethodCall,
                    $node->lineno,
                    $method_name,
                    UnionTypeVisitor::unionTypeFromNode(
                        $this->code_base,
                        $this->context,
                        $class_node,
                        $this->should_catch_issue_exception
                    )
                );
                return UnionType::empty();
            }
            $combined_union_type = null;
            // If $class_node is a class-string whose represented type carries information that
            // classListFromNode() discards when reducing it to a Clazz for member lookup, a
            // `static` return type must resolve back to that richer type rather than to the
            // resolved class. Two cases:
            //  - `class-string<T>` for an unresolved (bounded) template T - resolve to T, not to
            //    T's bound, to preserve genericity for a template-aware caller (e.g. `@return T`).
            //  - `class-string<Box<int>>` - resolve to `Box<int>`, not to bare `Box`, to preserve
            //    the generic arguments.
            // Keyed by the FQSEN the type reduces to, so that a union such as
            // `class-string<T>|class-string<U>` maps each resolved class back to its own
            // represented type rather than applying whichever was seen last to all of them. Each
            // entry is a *list*, since distinct represented types may reduce to the same class
            // (e.g. `@template T of Foo` and `@template U of Foo` both key on `\Foo`).
            // @var array<string,non-empty-list<Type>> $represented_template_types
            $represented_template_types = [];
            if ($static_class_node !== null) {
                // FQSENs also reachable through a *non*-class-string alternative of the receiver
                // (e.g. `Foo|class-string<T>` where T is bounded by Foo). Both alternatives
                // resolve to the same Clazz, so substituting `static` with T there would wrongly
                // discard the plain `Foo` alternative's own result - leave those classes alone.
                $concretely_referenced_fqsens = [];
                foreach (UnionTypeVisitor::unionTypeFromNode(
                    $this->code_base,
                    $this->context,
                    $class_node,
                    $this->should_catch_issue_exception
                )->getTypeSet() as $type) {
                    if (!($type instanceof ClassStringType)) {
                        // getUniqueFlattenedTypeSet() splits an intersection alternative (e.g.
                        // `(Foo&Marker)|class-string<T>`) into its constituents - an
                        // IntersectionType has no single FQSEN of its own, but classListFromNode()
                        // flattens it and resolves the same classes, so each part counts as
                        // concretely referenced.
                        foreach ($type->asPHPDocUnionType()->getUniqueFlattenedTypeSet() as $concrete_type) {
                            if (!$concrete_type->isObjectWithKnownFQSEN()) {
                                continue;
                            }
                            try {
                                $concretely_referenced_fqsens[(string)$concrete_type->asFQSEN()] = true;
                            } catch (FQSENException) {
                                // A malformed class name such as `('??')::foo()` - it can't
                                // correspond to any resolved class, so nothing to record.
                            }
                        }
                        continue;
                    }
                    foreach ($type->getClassUnionType()->getTypeSet() as $inner_type) {
                        if ($inner_type instanceof TemplateType) {
                            // A bounded template reduces to (each type in) its bound.
                            $reduces_to_union_type = $inner_type->getBoundUnionType();
                            if (!$reduces_to_union_type) {
                                continue;
                            }
                        } elseif ($inner_type->getTemplateParameterTypeList() && $inner_type->isObjectWithKnownFQSEN()) {
                            // A generic type such as `Box<int>` reduces to bare `Box`. Types
                            // without generic arguments are skipped: they reduce to themselves,
                            // so the normal resolution below already produces the right answer.
                            $reduces_to_union_type = $inner_type->asPHPDocUnionType();
                        } else {
                            continue;
                        }
                        // getUniqueFlattenedTypeSet() splits an intersection bound (e.g.
                        // `@template T of I&J`) into its constituents, matching how member lookup
                        // flattens it - an IntersectionType itself has no single FQSEN, so it must
                        // be associated with each part it can be resolved through.
                        foreach ($reduces_to_union_type->getUniqueFlattenedTypeSet() as $reduced_type) {
                            if (!$reduced_type->isObjectWithKnownFQSEN()) {
                                continue;
                            }
                            $reduced_fqsen_string = (string)$reduced_type->asFQSEN();
                            if (!\in_array($inner_type, $represented_template_types[$reduced_fqsen_string] ?? [], true)) {
                                $represented_template_types[$reduced_fqsen_string][] = $inner_type;
                            }
                        }
                    }
                }
                foreach ($concretely_referenced_fqsens as $fqsen_string => $_) {
                    unset($represented_template_types[$fqsen_string]);
                }
            }
            // Whether a plugin gave the type of the call for one of the classes (see ContextNode::getMagicMethodFromPlugins()),
            // and whether a plugin was asked for another class but did not know it.
            $has_magic_method_type = false;
            $has_unknown_magic_method = false;
            $is_static_call = $node->kind === ast\AST_STATIC_CALL;
            $class_list_without_method = [];
            $class_count = 0;
            foreach ($this->classListFromNode($class_node, $static_class_node !== null) as $class) {
                $class_count++;
                if (!$class->hasMethodWithName($this->code_base, $method_name, true)) {
                    $asked = false;
                    $magic_method = ContextNode::getMagicMethodFromPlugins($this->code_base, $this->context, $class, $node, $method_name, $is_static_call, null, $asked);
                    if ($magic_method) {
                        $has_magic_method_type = true;
                        $union_type = $this->getDependentReturnTypeOfCall($magic_method, $node);
                        if ($union_type->isEmpty()) {
                            // The plugin knows the method, but not the type of the call: neither is the type of a call on a union
                            $has_unknown_magic_method = true;
                        }
                        $combined_union_type = $combined_union_type instanceof UnionType ? $combined_union_type->withUnionType($union_type) : $union_type;
                    } elseif ($asked) {
                        $has_unknown_magic_method = true;
                    } else {
                        $class_list_without_method[] = $class;
                    }
                    continue;
                }

                try {
                    $method = $class->getMethodByName(
                        $this->code_base,
                        $method_name
                    );
                    $asked = false;
                    $magic_method = ContextNode::getMagicMethodFromPlugins($this->code_base, $this->context, $class, $node, $method_name, $is_static_call, $method, $asked);
                    if ($magic_method) {
                        $has_magic_method_type = true;
                        $union_type = $this->getDependentReturnTypeOfCall($magic_method, $node);
                        if ($union_type->isEmpty()) {
                            // The plugin knows the method, but not the type of the call: neither is the type of a call on a union
                            $has_unknown_magic_method = true;
                        }
                        $combined_union_type = $combined_union_type instanceof UnionType ? $combined_union_type->withUnionType($union_type) : $union_type;
                        continue;
                    } elseif ($asked) {
                        // (Phan's type for a method that PHP may not call: kept, as without the plugin)
                        $has_unknown_magic_method = true;
                    }
                    $method->analyzeReturnTypes($this->code_base);  // For daemon/server mode, call this to consistently ensure accurate return types.

                    // For parent::foo() in a class with `(at)extends Base<X>`, map the template types of Base
                    // in the signature of foo() to the arguments of `(at)extends`, before the template types of foo()
                    // itself are resolved from the arguments. This is what a class does for the methods it inherits.
                    $parent_method = !$method->isStatic() && $this->isParentClassNode($static_class_node)
                        ? $this->withParentClassTemplateTypes($method)
                        : null;
                    if ($parent_method) {
                        $method = $parent_method;
                    } elseif ($method->hasTemplateType()) {
                        try {
                            $object_union_type = UnionTypeVisitor::unionTypeFromNode(
                                $this->code_base,
                                $this->context,
                                $class_node,
                                $this->should_catch_issue_exception
                            );
                            if ($static_class_node !== null) {
                                // e.g. for `$class::method()` where $class is `class-string<Box<int>>`,
                                // resolve template types (e.g. T) against `Box<int>`, not against
                                // the class-string type itself (which isn't an object with a known
                                // FQSEN, and so contributes nothing to the template parameter map).
                                $object_union_type = self::expandClassStringTypes($object_union_type);
                            }
                            $object_union_type = $this->objectTypesOfClass($object_union_type, $class);
                            if (!self::hasObjectWithoutTemplateArgumentsBesideOthers($object_union_type, $class, $method)) {
                                $method = $method->resolveTemplateType(
                                    $this->code_base,
                                    $object_union_type
                                );
                            }
                            $method = $method->withConditionalReturnTypeResolvedForObject($this->code_base, $object_union_type);
                        } catch (RecursionDepthException) {
                        }
                    }

                    $union_type = $this->getDependentReturnTypeOfCall($method, $node);

                    // Map template types to concrete types and resolve static types
                    // TODO: When the template types are part of the method doc comment, don't look it up in the class union type
                    if (isset($node->children['expr'])) {
                        $expression_type = null;

                        // Handle static return types by preserving intersection types and generics
                        if (!$method->isStatic() && $union_type->hasTypeMatchingCallback(
                            function (Type $type): bool {
                                return $type->hasStaticOrSelfTypesRecursive($this->code_base);
                            }
                        )) {
                            // Get the type of the object calling the method
                            $expression_type = UnionTypeVisitor::unionTypeFromNode(
                                $this->code_base,
                                $this->context,
                                $node->children['expr'],
                                $this->should_catch_issue_exception
                            );

                            // A method call like `$foo->returnThis()` returns the same type as
                            // `$foo`, filtered to only the subtypes of the class we're analyzing.
                            // This preserves intersection types and generic type parameters,
                            // but avoids introducing impossible cases when `$foo` was a union.
                            $class_fqsen = $class->getFQSEN();
                            // (Each of the types of a union, `Builder<A>|Builder<B>`, is the object for its own result)
                            $static_types_for_this_call = [];
                            foreach ($expression_type->getTypeSet() as $type) {
                                if (!$type->isObject()) {
                                    continue;
                                }
                                // Check if this type is the class itself or a subclass
                                if ($type->asFQSEN() === $class_fqsen || $type->isSubclassOf($class_fqsen->asType(), $this->code_base)) {
                                    $static_types_for_this_call[] = $type;
                                }
                            }
                            if ($static_types_for_this_call) {
                                $class_type = $class_fqsen->asType();
                                $declared_union_type = $method->getUnionTypeWithUnmodifiedStatic();
                                // Remove the base class type if present (Method::getUnionType() may add it),
                                // unless the method declares it (`(at)return Box<static>|self`).
                                // For a conditional return type, that is the branch chosen for this call (`($x is null ? static : self)`).
                                $args_for_call = ArgumentType::normalizeNamedArgs($node->children['args']->children ?? [], $method);
                                $declared_for_call = $declared_union_type;
                                if ($method->getConditionalReturnType()) {
                                    $declared_for_call = $method->resolveConditionalReturnTypeWithUnmodifiedStatic(
                                        $this->code_base,
                                        $this->context,
                                        $args_for_call
                                    ) ?? $declared_union_type;
                                }
                                // A template type of the return type may have the type that is added for `static` (`(at)return Box<static>|T` with `$c->m($c)`):
                                // the types that the template types have for this call are kept. (null if those are not known)
                                $template_types_for_call = $declared_for_call->hasTemplateTypeRecursive()
                                    ? $this->getTypesOfTemplateTypesForCall($method, $declared_for_call, $args_for_call, $expression_type, $class)
                                    : UnionType::empty();
                                $template_type_strings = [];
                                foreach ($template_types_for_call?->getTypeSet() ?? [] as $type) {
                                    $template_type_strings[$type->__toString()] = true;
                                }
                                // Only a bare `static` adds the bare class.
                                if ($template_types_for_call
                                    && !isset($template_type_strings[$class_type->__toString()])
                                    && !$declared_for_call->hasType($class_type)
                                    && $declared_for_call->hasTypeMatchingCallback(static function (Type $type): bool {
                                        return $type instanceof StaticType;
                                    })) {
                                    $union_type = $union_type->withoutType($class_type);
                                }
                                // The same for a type that has `static` nested in it, e.g. Closure():\A next to Closure():static,
                                // unless the method declares that type itself (`(at)return array{v:static}|array{v:\A}`).
                                // Types are compared as strings: callable types are not unique instances.
                                $declared_types_for_class = [];
                                // Not for a return type that depends on the arguments (`(at)return array{v:static}|T`):
                                // an argument may give the same type, which cannot be told apart from the added one.
                                // (A conditional return type without template types has fixed branches, like a plain return type)
                                $conditional_return_type = $method->getConditionalReturnType();
                                $is_dependent = ($method->hasDependentReturnType() && (!$conditional_return_type || $conditional_return_type->hasTemplateTypeRecursive()))
                                    || $declared_union_type->hasTemplateTypeRecursive();
                                foreach ($is_dependent ? [] : $union_type->getTypeSet() as $type) {
                                    if (!$type->hasStaticOrSelfTypesRecursive($this->code_base)) {
                                        continue;
                                    }
                                    $type_for_class = $type->withStaticResolvedTo($class_type);
                                    if ($type_for_class === $type) {
                                        continue;
                                    }
                                    $type_for_class_string = $type_for_class->__toString();
                                    $has_same_string = static function (Type $other_type) use ($type_for_class_string): bool {
                                        return $other_type->__toString() === $type_for_class_string;
                                    };
                                    if ($declared_for_call->hasTypeMatchingCallback($has_same_string)) {
                                        $declared_types_for_class[] = $type_for_class;
                                    }
                                    foreach ($union_type->getTypeSet() as $other_type) {
                                        if ($has_same_string($other_type)) {
                                            $union_type = $union_type->withoutType($other_type);
                                        }
                                    }
                                }
                                if (\count($static_types_for_this_call) === 1) {
                                    $union_type = $union_type->withStaticResolvedTo($static_types_for_this_call[0]);
                                } else {
                                    $union_type = UnionType::merge(\array_map(static function (Type $static_type) use ($union_type): UnionType {
                                        return $union_type->withStaticResolvedTo($static_type);
                                    }, $static_types_for_this_call));
                                }
                                if ($declared_types_for_class) {
                                    // (Keeping the real types)
                                    $union_type = UnionType::of(\array_merge($union_type->getTypeSet(), $declared_types_for_class), $union_type->getRealTypeSet());
                                }
                            }
                        }

                        if ($union_type->hasTemplateTypeRecursive()) {
                            if (!$expression_type) {
                                $expression_type = UnionTypeVisitor::unionTypeFromNode(
                                    $this->code_base,
                                    $this->context,
                                    $node->children['expr'],
                                    $this->should_catch_issue_exception
                                );
                            }
                            // Map template types to concrete types
                            $union_type = $union_type->withTemplateParameterTypeMapKeepingUnknownMembers(
                                $this->objectTypesOfClass($expression_type, $class)->getTemplateParameterTypeMap($this->code_base)
                            );
                        }
                    }

                    // Resolve any references to `static` or `static[]`
                    if ($this->context->isInClassScope() &&
                        $static_class_node instanceof Node &&
                        $static_class_node->kind === ast\AST_NAME &&
                        \strcasecmp($static_class_node->children['name'], 'parent') === 0) {
                        // If parent::foo() returns `static`, then use the current class instead of the parent class
                        $union_type = $union_type->withStaticResolvedInContext($this->context);
                    } elseif (($class_template_types = $represented_template_types[(string)$class->getFQSEN()] ?? null)
                        && $union_type->hasTypeMatchingCallback(
                            function (Type $type): bool {
                                return $type->hasStaticOrSelfTypesRecursive($this->code_base);
                            }
                        )
                    ) {
                        // Method::getUnionType() unions the declared return type with its own
                        // declaring-class resolution of `static` - `static` becomes `static|Foo`,
                        // and `static[]` becomes `static[]|Foo[]`. Substituting on that would
                        // leave the resolved counterpart behind (`T|Foo`, `T[]|Foo[]`), so use the
                        // unmodified return type, which keeps `static` abstract and has no
                        // expansion to strip. Fall back to removing just the bare class type when
                        // the return type came from a dependent-return-type plugin instead.
                        // Only `static` maps to the template; a `self` return type always means the
                        // class that *declared* the method - not the receiver - so an inherited
                        // `Base::make(): self` called through `class-string<Child>` stays `Base`.
                        // Several distinct templates may share this bound, in which case the call
                        // could return any of them, so union the substitution for each.
                        if ($method->hasDependentReturnType()) {
                            // The dependent result must be kept - it carries the
                            // argument-derived template substitutions - but such closures
                            // typically derive it from Method::getUnionType(), so it has the same
                            // expansion appended. Subtract exactly the types that expansion added
                            // (comparing against the unmodified return type), which also covers
                            // nested forms like `static[]` that a bare-class-type removal misses.
                            //
                            // The two origins are indistinguishable by equality alone: for
                            // `@return static|U`, if an argument makes U resolve to the declaring
                            // class, the genuine result type coincides with the expansion type and
                            // must not be dropped. Keep any type that an argument could have
                            // produced - erring toward a wider (sound) type rather than silently
                            // discarding a real one.
                            $base_union_type = $union_type;
                            $unmodified_union_type = $method->getUnionTypeWithUnmodifiedStatic();
                            $argument_union_types = [];
                            foreach ($node->children['args']->children ?? [] as $argument_node) {
                                $argument_union_types[] = UnionTypeVisitor::unionTypeFromNode(
                                    $this->code_base,
                                    $this->context,
                                    $argument_node,
                                    $this->should_catch_issue_exception
                                );
                            }
                            foreach ($method->getUnionType()->getTypeSet() as $expanded_type) {
                                if ($unmodified_union_type->hasType($expanded_type)) {
                                    continue;
                                }
                                foreach ($argument_union_types as $argument_union_type) {
                                    if ($argument_union_type->hasType($expanded_type)) {
                                        continue 2;
                                    }
                                }
                                $base_union_type = $base_union_type->withoutType($expanded_type);
                            }
                        } else {
                            $base_union_type = $method->getUnionTypeWithUnmodifiedStatic();
                        }
                        $self_context = $class->getInternalContext();
                        if ($method->hasDefiningFQSEN()) {
                            $defining_class_fqsen = $method->getDefiningClassFQSEN();
                            if ($this->code_base->hasClassWithFQSEN($defining_class_fqsen)) {
                                $self_context = $this->code_base->getClassByFQSEN($defining_class_fqsen)->getInternalContext();
                            }
                        }
                        $substituted_union_types = [];
                        foreach ($class_template_types as $class_template_type) {
                            $substituted_union_types[] = $base_union_type
                                ->withStaticResolvedTo($class_template_type)
                                ->withSelfResolvedInContext($self_context);
                        }
                        // Note: UnionType::merge() is used instead of folding with withUnionType()
                        // because the latter erases the real type set when starting from an empty
                        // union type, and merge() short-circuits correctly for the single-template
                        // case (which is by far the most common).
                        $union_type = UnionType::merge($substituted_union_types);
                    } else {
                        $union_type = $union_type->withStaticResolvedInContext($class->getInternalContext());
                    }

                    if ($combined_union_type) {
                        '@phan-var UnionType $combined_union_type';
                        $combined_union_type = $combined_union_type->withUnionType($union_type);
                    } else {
                        $combined_union_type = $union_type;
                    }
                } catch (IssueException) {
                    continue;
                }
            }
            // `$this->foo->expects()` for a property declared as Foo that the class assigns a MockObject&Foo (as in ContextNode::getMethodListInternal())
            if ($class_count === 1 && $class_list_without_method && !$is_static_call
                && ($assigned_method = AssignedPropertyIntersectionTypes::findMethod($this->code_base, $this->context, $node, $class_list_without_method[0]->getFQSEN(), $method_name))) {
                $combined_union_type = $this->getDependentReturnTypeOfCall($assigned_method, $node);
            }
            if ($has_magic_method_type && $has_unknown_magic_method) {
                // E.g. `$model->where()` on a union of two classes, of which only one forwards the call to a known method:
                // the type of the call is only known if it is known for every class.
                return UnionType::empty();
            }
        } catch (IssueException) {
            // Swallow it
        } catch (CodeBaseException $exception) {
            $exception_fqsen = $exception->getFQSEN();
            $this->emitIssueWithSuggestion(
                Issue::UndeclaredClassMethod,
                $node->lineno,
                [$method_name, (string)$exception->getFQSEN()],
                ($exception_fqsen instanceof FullyQualifiedClassName
                    ? IssueFixSuggester::suggestSimilarClassForMethod($this->code_base, $this->context, $exception_fqsen, $method_name, $node->kind === \ast\AST_STATIC_CALL)
                    : null)
            );
        }

        // ($combined_union_type is undefined if the lookup threw before the loop)
        $result = $combined_union_type ?? null;
        if ($result === null) {
            $class_node = $node->children['class'] ?? $node->children['expr'];
            if ($class_node instanceof Node && (new ContextNode($this->code_base, $this->context, $node))->isShortCircuitedNullsafeChain($class_node)) {
                // e.g. `->other()` in `$x?->method()->other()` when $x is null: PHP short-circuits the whole chain to null
                // (and ContextNode::getMethod() does not report it).
                return NullType::instance(false)->asRealUnionType();
            }
            return UnionType::empty();
        }
        return $result;
    }

    /**
     * Visit a node with kind `\ast\AST_ASSIGN`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitAssign(Node $node): UnionType
    {
        // XXX typed properties/references will change the type of the result from the right hand side
        return self::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node->children['expr'],
            $this->should_catch_issue_exception
        );
    }

    /**
     * Visit a node with kind `\ast\AST_UNARY_OP`
     *
     * @param Node $node
     * A node of the type indicated by the method name that we'd
     * like to figure out the type that it produces.
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     */
    public function visitUnaryOp(Node $node): UnionType
    {
        $result = self::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node->children['expr'],
            $this->should_catch_issue_exception
        );

        // Shortcut some easy operators
        $flags = $node->flags;
        if ($flags === \ast\flags\UNARY_BOOL_NOT) {
            return $result->applyUnaryNotOperator();
        }

        if ($flags === \ast\flags\UNARY_MINUS) {
            $this->warnAboutInvalidUnaryOp(
                $node,
                static function (Type $type): bool {
                    return $type->isValidNumericOperand();
                },
                $result,
                '-',
                Issue::TypeInvalidUnaryOperandNumeric
            );
            $new_result = $result->applyUnaryMinusOperator();
            return $new_result;
        } elseif ($flags === \ast\flags\UNARY_PLUS) {
            $this->warnAboutInvalidUnaryOp(
                $node,
                static function (Type $type): bool {
                    // NOTE: Don't be as strict because this is a way to cast to a number
                    return $type->isValidNumericOperand() || \get_class($type) === StringType::class;
                },
                $result,
                '+',
                Issue::TypeInvalidUnaryOperandNumeric
            );
            return $result->applyUnaryPlusOperator();
        } elseif ($flags === \ast\flags\UNARY_BITWISE_NOT) {
            $this->warnAboutInvalidUnaryOp(
                $node,
                static function (Type $type): bool {
                    // Adding $type instanceof StringType in case it becomes necessary later
                    return ($type->isValidNumericOperand() && $type->isValidBitwiseOperand()) || $type instanceof StringType;
                },
                $result,
                '~',
                Issue::TypeInvalidUnaryOperandBitwiseNot
            );
            return $result->applyUnaryBitwiseNotOperator();
        }
        // UNARY_SILENCE
        return $result;
    }

    /**
     * @param Node $node with type AST_BINARY_OP
     * @param Closure(Type):bool $is_valid_type
     */
    private function warnAboutInvalidUnaryOp(
        Node $node,
        Closure $is_valid_type,
        UnionType $type,
        string $operator,
        string $issue_type
    ): void {
        if ($type->isEmpty()) {
            return;
        }
        if (!$type->hasTypeMatchingCallback($is_valid_type)) {
            $this->emitIssue(
                $issue_type,
                $node->children['left']->lineno ?? $node->lineno,
                $operator,
                $type
            );
        }
    }

    /**
     * `print($str)` always returns 1.
     * See https://secure.php.net/manual/en/function.print.php#refsect1-function.print-returnvalues
     * @param Node $node @phan-unused-param
     */
    public function visitPrint(Node $node): UnionType
    {
        return LiteralIntType::instanceForValue(1, false)->asRealUnionType();
    }

    /**
     * @param Node $node
     * A node holding a class name
     *
     * @return UnionType
     * The set of types that are possibly produced by the
     * given node
     *
     * @throws IssueException
     * An exception is thrown if we can't find a class for
     * the given type
     */
    private function visitClassNameNode(Node $node): UnionType
    {
        $kind = $node->kind;
        // Anonymous class of form `new class { ... }`
        if ($kind === \ast\AST_CLASS
            && ($node->flags & \ast\flags\CLASS_ANONYMOUS)
        ) {
            // Generate a stable name for the anonymous class
            $anonymous_class_name =
                (new ContextNode(
                    $this->code_base,
                    (clone $this->context)->withLineNumberStart($node->lineno),
                    $node
                ))->getUnqualifiedNameForAnonymousClass();

            // Turn that into a fully qualified name, and that into a union type
            // @phan-suppress-next-line PhanThrowTypeMismatchForCall
            $fqsen = FullyQualifiedClassName::fromStringInContext(
                $anonymous_class_name,
                $this->context
            );

            // Turn that into a union type
            return $fqsen->asType()->asRealUnionType();
        }

        // Things of the form `new $className()`, `new $obj()`, `new (foo())()`, etc.
        if ($kind !== \ast\AST_NAME) {
            return $this->classTypesForNonName($node);
        }

        // Get the name of the class
        $class_name = $node->children['name'];

        // If this is a straight-forward class name, recurse into the
        // class node and get its type
        if (Type::isStaticTypeString($class_name)) {
            return StaticType::instance(false)->asRealUnionType();
        }
        if (!Type::isSelfTypeString($class_name)) {
            // @phan-suppress-next-line PhanThrowTypeMismatchForCall assuming FQSENException won't be thrown optimistically for valid ASTs
            return self::unionTypeFromClassNode(
                $this->code_base,
                $this->context,
                $node
            );
        }

        // This node references `self` or `static`
        if (!$this->context->isInClassScope()) {
            $this->emitIssue(
                Issue::ContextNotObject,
                $node->lineno,
                $class_name
            );

            return UnionType::empty();
        }

        // Reference to a parent class
        if (\strcasecmp($class_name, 'parent') === 0) {
            $class = $this->context->getClassInScope(
                $this->code_base
            );

            $parent_type_option = $class->getParentTypeOption();
            if (!$parent_type_option->isDefined()) {
                $this->emitIssue(
                    Issue::ParentlessClass,
                    $node->lineno,
                    (string)$class->getFQSEN()
                );

                return UnionType::empty();
            }

            return $parent_type_option->get()->asRealUnionType();
        }

        return $this->context->getClassFQSEN()->asType()->asRealUnionType();
    }

    /**
     * @param Node $node @phan-unused-param
     * A node containing a throw expression.
     *
     * @return UnionType
     * `void` is as close as possible to `no-return` or `never` for types currently available in Phan.
     */
    public function visitThrow(Node $node): UnionType
    {
        return NeverType::instance(false)->asRealUnionType();
    }

    private function classTypesForNonName(Node $node): UnionType
    {
        $node_type = UnionTypeVisitor::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node,
            $this->should_catch_issue_exception
        );
        if ($node_type->isEmpty()) {
            return UnionType::empty();
        }
        $result = UnionType::empty();
        $is_valid = true;
        foreach ($node_type->getTypeSet() as $sub_type) {
            if ($sub_type instanceof LiteralStringType) {
                $value = $sub_type->getValue();
                if (!\preg_match('/\\\\?[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff\\\\]*/', $value)) {
                    $is_valid = false;
                    continue;
                }
                try {
                    $fqsen = FullyQualifiedClassName::fromFullyQualifiedString($value);
                } catch (FQSENException $e) {
                    $this->emitIssue(
                        $e instanceof EmptyFQSENException ? Issue::EmptyFQSENInClasslike : Issue::InvalidFQSENInClasslike,
                        $node->lineno,
                        $e->getFQSEN()
                    );
                    continue;
                }
                if (!$this->code_base->hasClassWithFQSEN($fqsen)) {
                    $is_valid = false;
                    continue;
                }
                $result = $result->withType($fqsen->asType());
            } elseif (\get_class($sub_type) === Type::class || $sub_type instanceof ClosureType || $sub_type instanceof StaticType) {
                $result = $result->withType($sub_type);
            } elseif ($sub_type instanceof ObjectType) {
                // `new $obj()` creates an instance of the class of $obj (see #1926). With a plain
                // `object` (e.g. a value narrowed by method_exists()) that class is unknown, but
                // the expression is valid and creates an object.
                $result = $result->withType($sub_type->withIsNullable(false));
            } else {
                if ($sub_type instanceof StringType) {
                    if ($sub_type instanceof ClassStringType) {
                        $result = $result->withUnionType($sub_type->getClassUnionType());
                    }
                    continue;
                }
                if (!($sub_type instanceof MixedType)) {
                    $is_valid = false;
                }
            }
        }
        if ($result->isEmpty() && !$is_valid) {
            // See https://github.com/phan/phan/issues/1926 - `new $obj()` is valid PHP and documented in the manual.
            $this->emitIssue(
                Issue::TypeExpectedObjectOrClassName,
                $node->lineno,
                ASTReverter::toShortString($node),
                $node_type
            );
        }
        return $result;
    }

    /**
     * @param CodeBase $code_base
     * The code base within which we're operating
     *
     * @param Context $context
     * The context of the parser at the node for which we'd
     * like to determine a type
     *
     * @param Node|mixed $node
     * The node which we'd like to determine the type of.
     *
     * @return UnionType
     * The UnionType of the class for the node representing
     * a usage of a class in the given Context within the given CodeBase
     *
     * @throws IssueException
     * An exception is thrown if we can't find a class for
     * the given type
     *
     * @throws FQSENException
     * An exception is thrown if we can find a class name,
     * but it is empty/invalid
     */
    public static function unionTypeFromClassNode(
        CodeBase $code_base,
        Context $context,
        mixed $node
    ): UnionType {
        // If this is a list, build a union type by
        // recursively visiting the child nodes
        if ($node instanceof Node
            && $node->kind === \ast\AST_NAME_LIST
        ) {
            $union_type = UnionType::empty();
            foreach ($node->children as $child_node) {
                $union_type = $union_type->withUnionType(
                    self::unionTypeFromClassNode(
                        $code_base,
                        $context,
                        $child_node
                    )
                );
            }
            return $union_type;
        }

        // For simple nodes or very complicated nodes,
        // recurse
        if (!($node instanceof Node)
            || $node->kind !== \ast\AST_NAME
        ) {
            return self::unionTypeFromNode(
                $code_base,
                $context,
                $node
            );
        }

        $class_name = (string)$node->children['name'];

        if (\strcasecmp('parent', $class_name) === 0) {
            if (!$context->isInClassScope()) {
                throw new IssueException(
                    Issue::fromType(Issue::ContextNotObject)(
                        $context->getFile(),
                        $node->lineno ?? $context->getLineNumberStart(),
                        [$class_name]
                    )
                );
            }

            $class = $context->getClassInScope($code_base);

            if ($class->isTrait()) {
                throw new IssueException(
                    Issue::fromType(Issue::TraitParentReference)(
                        $context->getFile(),
                        $node->lineno ?? $context->getLineNumberStart(),
                        [(string)$context->getClassFQSEN() ]
                    )
                );
            }

            if (!$class->hasParentType()) {
                throw new IssueException(
                    Issue::fromType(Issue::ParentlessClass)(
                        $context->getFile(),
                        $node->lineno ?? $context->getLineNumberStart(),
                        [ (string)$context->getClassFQSEN() ]
                    )
                );
            }

            $parent_class_fqsen = $class->getParentClassFQSEN();

            if (!$code_base->hasClassWithFQSEN($parent_class_fqsen)) {
                throw new IssueException(
                    Issue::fromType(Issue::UndeclaredClass)(
                        $context->getFile(),
                        $node->lineno ?? $context->getLineNumberStart(),
                        [ (string)$parent_class_fqsen ],
                        IssueFixSuggester::suggestSimilarClass($code_base, $context, $parent_class_fqsen)
                    )
                );
            } else {
                $parent_class = $code_base->getClassByFQSEN(
                    $parent_class_fqsen
                );

                return $parent_class->getUnionType();
            }
        }

        // We're going to convert the class reference to a type

        // Check to see if the name is fully qualified
        if ($node->flags & \ast\flags\NAME_NOT_FQ) {
            self::checkValidClassFQSEN($context, $node, $class_name);
            $type = self::typeFromNotFullyQualifiedName($class_name, $context, $code_base);
        } elseif ($node->flags & \ast\flags\NAME_RELATIVE) {
            // Relative to current namespace
            if (!str_starts_with($class_name, '\\')) {
                $class_name = '\\' . $class_name;
            }

            $type = Type::fromFullyQualifiedString(
                $context->getNamespace() . $class_name
            );
        } else {
            // Fully qualified
            if (!str_starts_with($class_name, '\\')) {
                $class_name = '\\' . $class_name;
            }

            self::checkValidClassFQSEN($context, $node, $class_name);
            $type = Type::fromFullyQualifiedString(
                $class_name
            );
        }

        return $type->asRealUnionType();
    }

    /**
     * @var array<string,Type> the types of valid class names of nodes with the flag NAME_NOT_FQ, other than `self`/`static`/`parent` and native types,
     * keyed by the name and the FQSEN of the `use` statement for its first part (or else the namespace): fromStringInContext() resolves them from only these.
     * (Pure: the keys do not refer to a file, and types are never freed)
     */
    private static $not_fully_qualified_name_types = [];

    /**
     * Equivalent to Type::fromStringInContext($name, $context, Type::FROM_NODE, $code_base) for the name of a node with the flag NAME_NOT_FQ
     * @throws FQSENException
     */
    private static function typeFromNotFullyQualifiedName(string $name, Context $context, CodeBase $code_base): Type
    {
        if ($context->getTypeAlias($name)) {
            // fromStringInContext() warns about a type alias used outside of a comment
            return Type::fromStringInContext($name, $context, Type::FROM_NODE, $code_base);
        }
        $entry = $context->getNamespaceMapEntryForClassName($name);
        $key = $entry ? $name . '|' . $entry->fqsen->__toString() : $name . '#' . $context->getNamespace();
        $type = self::$not_fully_qualified_name_types[$key] ?? null;
        if ($type) {
            if ($entry) {
                // fromStringInContext() marks the `use` statement as used
                $entry->is_used = true;
            }
            return $type;
        }
        $type = Type::fromStringInContext($name, $context, Type::FROM_NODE, $code_base);
        if (\preg_match(FullyQualifiedGlobalStructuralElement::VALID_STRUCTURAL_ELEMENT_REGEX, $name)
            && !Type::isSelfTypeString($name)
            && !Type::isInternalTypeString($name, Type::FROM_NODE)
        ) {
            self::$not_fully_qualified_name_types[$key] = $type;
        }
        return $type;
    }

    /**
     * @throws FQSENException if invalid
     */
    private static function checkValidClassFQSEN(Context $context, Node $node, string $class_name): void
    {
        if (\preg_match(FullyQualifiedGlobalStructuralElement::VALID_STRUCTURAL_ELEMENT_REGEX, $class_name)) {
            return;
        }
        throw new IssueException(
            Issue::fromType($class_name === '\\' ? Issue::EmptyFQSENInClasslike : Issue::InvalidFQSENInClasslike)(
                $context->getFile(),
                $node->lineno,
                [ $class_name ]
            )
        );
    }

    /**
     * @return \Generator|Clazz[]
     */
    public static function classListFromNodeAndContext(CodeBase $code_base, Context $context, Node $node, bool $expand_class_string_type = false): \Generator|array
    {
        return (new UnionTypeVisitor($code_base, $context, true))->classListFromNode($node, $expand_class_string_type);
    }

    /**
     * Expand any `class-string<Foo>` in $union_type into `Foo`, e.g. for the class part of a
     * static call `$class::method()` used in class-name syntax. Callers are responsible for
     * only doing this in contexts that accept a class name (not instance-call syntax), since
     * $class is genuinely a string at runtime.
     */
    public static function expandClassStringTypes(UnionType $union_type): UnionType
    {
        if (!$union_type->hasTypeMatchingCallback(static fn(Type $type): bool => $type instanceof ClassStringType)) {
            return $union_type;
        }
        $expanded_union_type = UnionType::empty();
        foreach ($union_type->getTypeSet() as $type) {
            if ($type instanceof ClassStringType) {
                $expanded_union_type = $expanded_union_type->withUnionType($type->getClassUnionTypeResolvingBounds());
            } else {
                $expanded_union_type = $expanded_union_type->withType($type);
            }
        }
        return $expanded_union_type;
    }

    /**
     * @phan-return \Generator<Clazz>
     * @return \Generator|Clazz[]
     * A list of classes associated with the given node
     *
     * @throws IssueException
     * An exception is thrown if we can't find a class for
     * the given type
     */
    private function classListFromNode(Node $node, bool $expand_class_string_type = false): \Generator
    {
        // Get the types associated with the node
        $union_type = self::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node,
            $this->should_catch_issue_exception
        )->withStaticResolvedInContext($this->context);

        // Expand `class-string<Foo>` into the classes it represents (nonNativeTypes() below
        // would otherwise drop it, since class-string is itself a native/string type).
        // Only do this when the caller tells us $node is used in class-name syntax (e.g. the
        // class part of a static call) - $class is genuinely a string at runtime, so e.g.
        // `$class->method()` (instance-call syntax) must not resolve this as if it were an
        // instance of Foo.
        if ($expand_class_string_type) {
            $union_type = self::expandClassStringTypes($union_type);
        }

        // Iterate over each viable class type to see if any
        // have the constant we're looking for
        foreach ($union_type->nonNativeTypes()->getUniqueFlattenedTypeSet() as $class_type) {
            if (!$class_type->isObjectWithKnownFQSEN()) {
                continue;
            }
            // Get the class FQSEN
            try {
                $class_fqsen = FullyQualifiedClassName::fromType($class_type);
            } catch (InvalidFQSENException $e) {
                throw new IssueException(
                    Issue::fromType($e instanceof EmptyFQSENException ? Issue::EmptyFQSENInClasslike : Issue::InvalidFQSENInClasslike)(
                        $this->context->getFile(),
                        $node->lineno,
                        [ (string)$class_type ]
                    )
                );
            }

            // See if the class exists
            if (!$this->code_base->hasClassWithFQSEN($class_fqsen)) {
                throw new IssueException(
                    Issue::fromType(Issue::UndeclaredClassReference)(
                        $this->context->getFile(),
                        $node->lineno,
                        [ (string)$class_fqsen ]
                    )
                );
            }

            yield $this->code_base->getClassByFQSEN($class_fqsen);
        }
    }

    /**
     * @param CodeBase $code_base
     * @param Context $context
     * @param int|string|float|Node $node the node to fetch CallableType instances for.
     * @param bool $log_error whether or not to log errors while searching
     * @return list<FunctionInterface>
     */
    public static function functionLikeListFromNodeAndContext(CodeBase $code_base, Context $context, Node|float|int|string $node, bool $log_error): array
    {
        try {
            $function_fqsens = (new UnionTypeVisitor($code_base, $context, true))->functionLikeFQSENListFromNode($node, $log_error);
        } catch (FQSENException $e) {
            if ($log_error) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    $e instanceof EmptyFQSENException ? Issue::EmptyFQSENInCallable : Issue::InvalidFQSENInCallable,
                    $context->getLineNumberStart(),
                    $e->getFQSEN()
                );
            }
            return [];
        } catch (\InvalidArgumentException) {
            if ($log_error) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::InvalidFQSENInCallable,
                    $context->getLineNumberStart(),
                    '(unknown)'
                );
            }
            return [];
        }
        $functions = [];
        foreach ($function_fqsens as $fqsen) {
            if ($fqsen instanceof FullyQualifiedMethodName) {
                if (!$code_base->hasMethodWithFQSEN($fqsen)) {
                    // TODO: error PhanArrayMapClosure
                    continue;
                }
                $functions[] = $code_base->getMethodByFQSEN($fqsen);
            } else {
                if (!($fqsen instanceof FullyQualifiedFunctionName)) {
                    throw new TypeError('Expected fqsen to be a FullyQualifiedFunctionName or FullyQualifiedMethodName');
                }
                if (!$code_base->hasFunctionWithFQSEN($fqsen)) {
                    // TODO: error PhanArrayMapClosure
                    continue;
                }
                $functions[] = $code_base->getFunctionByFQSEN($fqsen);
            }
        }
        return $functions;
    }

    /**
     * Fetch known classes for a place where a class name was provided as a string or string expression.
     * Warn if this is an invalid class name.
     * @param \ast\Node|string|int|float $node
     * @param bool $log_error whether or not to log errors while searching
     * @return list<Clazz>
     */
    public static function classListFromClassNameNode(CodeBase $code_base, Context $context, Node|float|int|string $node, bool $log_error = true): array
    {
        $results = [];
        $strings = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $node)->asStringScalarValues();
        foreach ($strings as $string) {
            try {
                $fqsen = FullyQualifiedClassName::fromFullyQualifiedString($string);
            } catch (FQSENException $e) {
                if ($log_error) {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        $e instanceof EmptyFQSENException ? Issue::EmptyFQSENInClasslike : Issue::InvalidFQSENInClasslike,
                        $context->getLineNumberStart(),
                        $e->getFQSEN()
                    );
                }
                continue;
            } catch (\InvalidArgumentException) {
                if ($log_error) {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::InvalidFQSENInClasslike,
                        $context->getLineNumberStart(),
                        '(unknown)'
                    );
                }
                continue;
            }
            if (!$code_base->hasClassWithFQSEN($fqsen)) {
                // TODO: Different issue type?
                if ($log_error) {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::UndeclaredClassReference,
                        $context->getLineNumberStart(),
                        (string)$fqsen
                    );
                }
                continue;
            }
            $results[] = $code_base->getClassByFQSEN($fqsen);
        }
        return $results;
    }

    /**
     * @param CodeBase $code_base
     * @param Context $context
     * @param string|Node $node the node to fetch CallableType instances for.
     * @return list<FullyQualifiedFunctionLikeName>
     * @suppress PhanUnreferencedPublicMethod may be used in the future.
     */
    public static function functionLikeFQSENListFromNodeAndContext(CodeBase $code_base, Context $context, Node|string $node): array
    {
        return (new UnionTypeVisitor($code_base, $context, true))->functionLikeFQSENListFromNode($node, true);
    }

    /**
     * @return list<FullyQualifiedMethodName>
     * A list of CallableTypes associated with the given node
     */
    private function methodFQSENListFromObjectAndMethodName(Node|string|int|float $class_or_expr, string $method_name, bool $log_error): array
    {
        $code_base = $this->code_base;
        $context = $this->context;

        $union_type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $class_or_expr, $this->should_catch_issue_exception);
        if ($union_type->isEmpty()) {
            return [];
        }
        $object_types = $union_type->objectTypes();
        if ($object_types->isEmpty()) {
            if (!$union_type->canCastToUnionType(StringType::instance(false)->asPHPDocUnionType(), $code_base)) {
                if ($log_error) {
                    $this->emitIssue(
                        Issue::TypeInvalidCallableObjectOfMethod,
                        $context->getLineNumberStart(),
                        (string)$union_type,
                        $method_name
                    );
                }
            }
            return [];
        }
        $result_types = [];
        $class = null;
        foreach ($object_types->getUniqueFlattenedTypeSet() as $object_type) {
            // TODO: support templates here.
            if ($object_type instanceof ObjectType || $object_type instanceof TemplateType) {
                continue;
            }
            $class_fqsen = FullyQualifiedClassName::fromType($object_type);
            if ($object_type instanceof StaticOrSelfType) {
                if (!$context->isInClassScope()) {
                    if ($log_error) {
                        $this->emitIssue(
                            Issue::ContextNotObjectInCallable,
                            $context->getLineNumberStart(),
                            (string)$class_fqsen,
                            "$class_fqsen::$method_name"
                        );
                    }
                    continue;
                }
                $class_fqsen = $context->getClassFQSEN();
            }
            if (!$code_base->hasClassWithFQSEN($class_fqsen)) {
                if ($log_error) {
                    $this->emitIssue(
                        Issue::UndeclaredClassInCallable,
                        $context->getLineNumberStart(),
                        (string)$class_fqsen,
                        "$class_fqsen::$method_name"
                    );
                }
                continue;
            }
            $class = $code_base->getClassByFQSEN($class_fqsen);
            if (!$class->hasMethodWithName($code_base, $method_name, true)) {
                // emit error below
                continue;
            }
            $method_fqsen = FullyQualifiedMethodName::make(
                $class_fqsen,
                $method_name
            );
            $result_types[] = $method_fqsen;
        }
        if (\count($result_types) === 0 && $class instanceof Clazz) {
            // TODO: Include suggestion for method name
            if ($log_error && !ContextNode::isMethodOfReceiverKnownToExist($code_base, $context, $class_or_expr, $method_name)) {
                $this->emitIssue(
                    Issue::UndeclaredMethodInCallable,
                    $context->getLineNumberStart(),
                    $method_name,
                    (string)$union_type
                );
            }
        }
        return $result_types;
    }

    /**
     * @param string $class_name (may also be 'self', 'parent', or 'static')
     * @throws FQSENException
     */
    private function lookupClassOfCallableByName(string $class_name): ?FullyQualifiedClassName
    {
        switch (\strtolower($class_name)) {
            case 'self':
            case 'static':
                $context = $this->context;
                if (!$context->isInClassScope()) {
                    $this->emitIssue(
                        Issue::ContextNotObject,
                        $context->getLineNumberStart(),
                        \strtolower($class_name)
                    );
                    return null;
                }
                return $context->getClassFQSEN();
            case 'parent':
                $context = $this->context;
                if (!$context->isInClassScope()) {
                    $this->emitIssue(
                        Issue::ContextNotObject,
                        $context->getLineNumberStart(),
                        \strtolower($class_name)
                    );
                    return null;
                }
                $class = $context->getClassInScope($this->code_base);
                if ($class->isTrait()) {
                    $this->emitIssue(
                        Issue::TraitParentReference,
                        $context->getLineNumberStart(),
                        (string)$class->getFQSEN()
                    );
                    return null;
                }
                if (!$class->hasParentType()) {
                    $this->emitIssue(
                        Issue::ParentlessClass,
                        $context->getLineNumberStart(),
                        (string)$class->getFQSEN()
                    );
                    return null;
                }
                return $class->getParentClassFQSEN();  // may or may not exist.
            default:
                // TODO: Reject invalid/empty class names earlier
                return FullyQualifiedClassName::fromFullyQualifiedString($class_name);
        }
    }

    /**
     * @param \ast\Node|bool|float|int|null|string $method_name
     */
    private function emitDeprecatedPartiallySupportedCallable(string $class_name, Node|bool|float|int|null|string $method_name): void
    {
        // Only emit this warning if targeting PHP 8.2+ (where this was deprecated)
        if (Config::get_closest_target_php_version_id() < 80200) {
            return;
        }
        if (!is_string($method_name)) {
            $method_name = '(unknown)';
        }
        $class_name = \strtolower($class_name);
        $this->emitIssue(
            Issue::DeprecatedPartiallySupportedCallable,
            $this->context->getLineNumberStart(),
            "$class_name::$method_name",
            $class_name,
            \var_representation($method_name)
        );
    }
    /**
     * @param \ast\Node|bool|float|int|null|string $class_name
     */
    private function emitDeprecatedPartiallySupportedCallableAlternateScope(Node|bool|float|int|null|string $class_name, string $method_name): void
    {
        // Only emit this warning if targeting PHP 8.2+ (where this was deprecated)
        if (Config::get_closest_target_php_version_id() < 80200) {
            return;
        }
        $this->emitIssue(
            Issue::DeprecatedPartiallySupportedCallableAlternateScope,
            $this->context->getLineNumberStart(),
            ASTReverter::toShortString($class_name),
            \var_representation($method_name)
        );
    }

    /**
     * @param \ast\Node|bool|float|int|null|string $method_name
     */
    private function emitNonObjectContextInCallableIssue(string $class_name, Node|bool|float|int|null|string $method_name): void
    {
        if (!is_string($method_name)) {
            $method_name = '(unknown)';
        }
        $this->emitIssue(
            Issue::ContextNotObjectInCallable,
            $this->context->getLineNumberStart(),
            $class_name,
            "$class_name::$method_name"
        );
    }

    /**
     * For a callable `[$c, 'method']` where $c is a `class-string<TheClass>` of one class that has that method
     * (e.g. `$c = static::class`), returns the name of that class, so that the callable is checked as `[TheClass::class, 'method']` is.
     * Returns null otherwise: a subclass or an implementation may declare a method that TheClass does not have,
     * and the signatures of several possible classes are not combined.
     */
    private function classFQSENOfClassStringWithMethod(Node|string|int|float $class_or_expr, string $method_name): ?FullyQualifiedClassName
    {
        if (!$class_or_expr instanceof Node) {
            return null;
        }
        $union_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $class_or_expr, $this->should_catch_issue_exception);
        if ($union_type->typeCount() !== 1) {
            return null;
        }
        $type = $union_type->getTypeSet()[0];
        if (!$type instanceof ClassStringType) {
            return null;
        }
        $class_union_type = $type->getClassUnionTypeResolvingBounds();
        if ($class_union_type->typeCount() !== 1) {
            return null;
        }
        $class_type = $class_union_type->getTypeSet()[0];
        if (!$class_type->isObjectWithKnownFQSEN()) {
            return null;
        }
        $class_fqsen = $class_type->asFQSEN();
        if (!$class_fqsen instanceof FullyQualifiedClassName || !$this->code_base->hasClassWithFQSEN($class_fqsen)) {
            return null;
        }
        return $this->code_base->getClassByFQSEN($class_fqsen)->hasMethodWithName($this->code_base, $method_name, true) ? $class_fqsen : null;
    }

    /**
     * @return list<FullyQualifiedMethodName>
     * A list of `FullyQualifiedMethodName`s associated with the given node
     */
    private function methodFQSENListFromParts(Node|string|int|float $class_or_expr, Node|string|int|float $method_name, bool $from_array, bool $log_error): array
    {
        $code_base = $this->code_base;
        $context = $this->context;

        if (!is_string($method_name)) {
            // $method_name must be a Node at this point
            $original_method_name = $method_name;
            $method_name = UnionTypeVisitor::anyStringLiteralForNode($this->code_base, $this->context, $method_name);
            $method_name = (new ContextNode($code_base, $context, $method_name))
                ->getEquivalentPHPScalarValue($this->should_catch_issue_exception);
            if (!is_string($method_name)) {
                if ($log_error && $from_array) {
                    $method_name_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $original_method_name, false);

                    // Only emit error if we have a known non-string type that cannot cast to string
                    if (!$method_name_type->isEmpty() && !$method_name_type->canCastToUnionType(StringType::instance(false)->asPHPDocUnionType(), $code_base)) {
                        Issue::maybeEmit(
                            $code_base,
                            $context,
                            Issue::TypeInvalidCallableMethodName,
                            $original_method_name->lineno ?? $context->getLineNumberStart(),
                            $method_name_type
                        );
                    }
                }
                return [];
            }
        }
        if ($from_array && str_contains($method_name, '::')) {
            $this->emitDeprecatedPartiallySupportedCallableAlternateScope($class_or_expr, $method_name);
        }
        try {
            if (is_string($class_or_expr)) {
                if (\in_array(\strtolower($class_or_expr), ['static', 'self', 'parent'], true)) {
                    $this->emitDeprecatedPartiallySupportedCallable($class_or_expr, $method_name);
                    // Allow 'static' but not '\static'
                    if (!$context->isInClassScope()) {
                        $this->emitNonObjectContextInCallableIssue($class_or_expr, $method_name);
                        return [];
                    }
                    $class_fqsen = $context->getClassFQSEN();
                } else {
                    $class_fqsen = $this->lookupClassOfCallableByName($class_or_expr);
                    if (!$class_fqsen) {
                        return [];
                    }
                }
            } else {
                $class_fqsen = (new ContextNode($code_base, $context, $class_or_expr))->resolveClassNameInContext()
                    ?? $this->classFQSENOfClassStringWithMethod($class_or_expr, $method_name);
                if (!$class_fqsen) {
                    return $this->methodFQSENListFromObjectAndMethodName($class_or_expr, $method_name, $log_error);
                }
                if (\in_array(\strtolower($class_fqsen->getName()), ['static', 'self', 'parent'], true)) {
                    if (!$context->isInClassScope()) {
                        $this->emitNonObjectContextInCallableIssue((string)$class_fqsen, $method_name);
                        return [];
                    }
                    $class_fqsen = $context->getClassFQSEN();
                }
            }
        } catch (FQSENException $e) {
            if ($log_error) {
                $this->emitIssue(
                    $e instanceof EmptyFQSENException ? Issue::EmptyFQSENInClasslike : Issue::InvalidFQSENInClasslike,
                    $context->getLineNumberStart(),
                    $e->getFQSEN()
                );
            }
            return [];
        }
        if (!$code_base->hasClassWithFQSEN($class_fqsen)) {
            if ($log_error) {
                $this->emitIssue(
                    Issue::UndeclaredClassInCallable,
                    $context->getLineNumberStart(),
                    (string)$class_fqsen,
                    "$class_fqsen::$method_name"
                );
            };
            return [];
        }
        $class = $code_base->getClassByFQSEN($class_fqsen);
        if (!$class->hasMethodWithName($code_base, $method_name, true)) {
            if ($log_error) {
                $this->emitIssue(
                    Issue::UndeclaredStaticMethodInCallable,
                    $context->getLineNumberStart(),
                    "$class_fqsen::$method_name"
                );
            };
            return [];
        }
        $method = $class->getMethodByName($code_base, $method_name);
        if ($log_error && !$method->isStatic()) {
            $this->emitIssue(
                Issue::StaticCallToNonStatic,
                $context->getLineNumberStart(),
                (string)$method->getFQSEN(),
                $method->getFileRef()->getFile(),
                (string)$method->getFileRef()->getLineNumberStart()
            );
        }
        return [$method->getFQSEN()];
    }

    /**
     * @see ContextNode::getFunction() for a similar function
     * @return list<FullyQualifiedFunctionName>
     */
    private function functionFQSENListFromFunctionName(string $function_name, bool $log_error): array
    {
        // TODO: Catch invalid code such as call_user_func('\\\\x\\\\y')
        try {
            $function_fqsen = FullyQualifiedFunctionName::fromFullyQualifiedString($function_name);
        } catch (FQSENException $e) {
            if ($log_error) {
                $this->emitIssue(
                    $e instanceof EmptyFQSENException ? Issue::EmptyFQSENInCallable : Issue::InvalidFQSENInCallable,
                    $this->context->getLineNumberStart(),
                    $function_name
                );
            }
            return [];
        }
        if (!$this->code_base->hasFunctionWithFQSEN($function_fqsen)) {
            if ($log_error) {
                $this->emitIssue(
                    Issue::UndeclaredFunctionInCallable,
                    $this->context->getLineNumberStart(),
                    $function_name
                );
            }
            return [];
        }
        return [$function_fqsen];
    }

    /**
     * @param int|float|string|Node $node
     * @param bool $log_error whether or not to log errors while searching
     *
     * @return list<FullyQualifiedFunctionLikeName>
     * A list of `FullyQualifiedFunctionLikeName`s associated with the given node
     *
     * @throws IssueException
     * An exception is thrown if we can't find a class for
     * the given type
     */
    private function functionLikeFQSENListFromNode(Node|float|int|string $node, bool $log_error): array
    {
        $orig_node = $node;

        // Handle AST_ARRAY nodes directly before trying to resolve them
        if ($node instanceof Node && $node->kind === \ast\AST_ARRAY) {
            $elements = $node->children;
            if (\count($elements) !== 2) {
                if ($log_error) {
                    $this->emitIssue(
                        Issue::TypeInvalidCallableArraySize,
                        $orig_node->lineno ?? $this->context->getLineNumberStart(),
                        \count($elements)
                    );
                }
                return [];
            }
            $i = 0;
            foreach ($elements as $key => $_) {
                if ($key !== $i) {
                    if ($log_error) {
                        $this->emitIssue(
                            Issue::TypeInvalidCallableArrayKey,
                            $orig_node->lineno ?? $this->context->getLineNumberStart(),
                            $i
                        );
                    }
                    return [];
                }
                $i++;
            }
            // Extract the actual values from array elements
            $class_expr = $elements[0] instanceof \ast\Node && $elements[0]->kind === \ast\AST_ARRAY_ELEM
                ? $elements[0]->children['value']
                : $elements[0];
            $method_expr = $elements[1] instanceof \ast\Node && $elements[1]->kind === \ast\AST_ARRAY_ELEM
                ? $elements[1]->children['value']
                : $elements[1];

            return $this->methodFQSENListFromParts($class_expr, $method_expr, true, $log_error);
        }

        if ($node instanceof Node) {
            $node = (new ContextNode($this->code_base, $this->context, $node))
                ->getEquivalentPHPValue(ContextNode::RESOLVE_DEFAULT, $this->should_catch_issue_exception);
        }
        if (is_string($node)) {
            if (str_contains($node, '::')) {
                [$class_name, $method_name] = \explode('::', $node, 2);
                return $this->methodFQSENListFromParts($class_name, $method_name, false, $log_error);
            }
            return $this->functionFQSENListFromFunctionName($node, $log_error);
        }
        if (\is_array($node)) {
            if (\count($node) !== 2) {
                if ($log_error) {
                    $this->emitIssue(
                        Issue::TypeInvalidCallableArraySize,
                        $orig_node->lineno ?? $this->context->getLineNumberStart(),
                        \count($node)
                    );
                }
                return [];
            }
            $i = 0;
            foreach ($node as $key => $_) {
                if ($key !== $i) {
                    if ($log_error) {
                        $this->emitIssue(
                            Issue::TypeInvalidCallableArrayKey,
                            $orig_node->lineno ?? $this->context->getLineNumberStart(),
                            $i
                        );
                    }
                    return [];
                }
                $i++;
            }
            return $this->methodFQSENListFromParts($node[0], $node[1], true, $log_error);
        }
        if (!($node instanceof Node)) {
            // TODO: Warn?
            return [];
        }

        $functions = self::getFunctionLikesFromCallableNode(
            $this->code_base,
            $this->context,
            $node,
            !$this->should_catch_issue_exception && $log_error
        );
        $fqsens = [];
        foreach( $functions as $func ) {
            $fqsens[] = $func->getFQSEN();
        }
        return $fqsens;
    }

    /**
     * @param Node|string|bool|int|float|null $node
     * @param bool $log_error whether or not to log errors while searching
     * @return iterable<FunctionInterface>
     */
    public static function getFunctionLikesFromCallableNode(CodeBase $code_base, Context $context, Node|bool|float|int|null|string $node, bool $log_error): iterable {
        $node_type = self::unionTypeFromNode($code_base, $context, $node, !$log_error)->withStaticResolvedInContext($context);

        if ($node_type->isEmpty()) {
            return;
        }

        // If the union type contains mixed, suppress individual type warnings
        // since mixed permits any value
        $suppress_type_warnings = $node_type->hasMixedOrNonEmptyMixedType();

        $has_type = false;
        foreach ($node_type->getTypeSet() as $type) {
            $func = $type->asFunctionInterfaceOrNull($code_base, $context, $log_error && !$suppress_type_warnings);
            if ($func) {
                yield $func;
                $has_type = true;
            }
        }

        if ($log_error) {
            if ( !$has_type && !$node_type->hasPossiblyCallableType( $code_base ) ) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::TypeInvalidCallable,
                    $node->lineno ?? $context->getLineNumberStart(),
                    $node_type
                );
                return;
            }
            if ( Config::get_strict_method_checking() && $node_type->containsDefiniteNonCallableType( $code_base ) ) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::TypePossiblyInvalidCallable,
                    $node->lineno ?? $context->getLineNumberStart(),
                    $node_type
                );
            }
        }
    }

    /**
     * @return ?UnionType (Returns null when mixed)
     * TODO: Add an equivalent for Traversable and subclasses, once we have template support for Traversable<Key,T>
     */
    public static function unionTypeOfArrayKeyForNode(CodeBase $code_base, Context $context, Node|float|int|string $node): ?UnionType
    {
        $arg_type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $node);
        return self::arrayKeyUnionTypeOfUnionType($arg_type);
    }

    /**
     * @return ?UnionType (Returns null when mixed)
     * TODO: Add an equivalent for Traversable and subclasses, once we have template support for Traversable<Key,T>
     * TODO: Move into UnionType?
     */
    public static function arrayKeyUnionTypeOfUnionType(UnionType $union_type): ?UnionType
    {
        if ($union_type->isEmpty()) {
            return null;
        }
        static $int_type;
        static $string_type;
        static $int_or_string_type;
        if ($int_type === null) {
            $int_type = IntType::instance(false)->asPHPDocUnionType();
            $string_type = StringType::instance(false)->asPHPDocUnionType();
            $int_or_string_type = UnionType::fromFullyQualifiedPHPDocString('int|string');
        }
        $key_enum_type = GenericArrayType::keyTypeFromUnionTypeKeys($union_type);
        switch ($key_enum_type) {
            case GenericArrayType::KEY_INT:
                return $int_type;
            case GenericArrayType::KEY_STRING:
                return $string_type;
            default:
                foreach ($union_type->getTypeSet() as $type) {
                    // The exact class Type is potentially invalid (includes objects) but not the subclass NativeType.
                    // The subclass IterableType of Native type is invalid, but ArrayType is a valid subclass of IterableType.
                    // And we just ignore scalars.
                    // And mixed could be a Traversable.
                    // So, don't infer anything if the union type contains any instances of the four classes.
                    // TODO: Check the expanded union type instead of anything with a class of exactly Type, searching for Traversable?
                    if (\in_array(\get_class($type), [Type::class, IterableType::class, TemplateType::class, MixedType::class, NonEmptyMixedType::class], true)) {
                        return null;
                    }
                }
                return $int_or_string_type;
        }
    }

    /**
     * @param Node|array|string|bool|float|int|null $node
     * @return ?string - One of the values for the LiteralStringType, or null
     */
    public static function anyStringLiteralForNode(
        CodeBase $code_base,
        Context $context,
        Node|array|bool|float|int|null|string $node
    ): ?string {
        if (!($node instanceof Node)) {
            return is_string($node) ? $node : null;
        }
        $node_type = self::unionTypeFromNode(
            $code_base,
            $context,
            $node
        );
        $result = null;
        foreach ($node_type->getTypeSet() as $type) {
            if (!$type instanceof LiteralStringType) {
                // e.g. `''|string`: the value may be any string, not one of the literals.
                return null;
            }
            // Arbitrarily return only the first value.
            // TODO: Rewrite code using this to work with lists of possible values?
            $result ??= $type->getValue();
        }
        return $result;
    }

    /**
     * Returns the union of all union types of expressions in this expression list (ast\AST_EXPR_LIST).
     *
     * This is useful for match arm conditions.
     *
     * For other use cases, get the union type of the last node (if one exists) instead.
     *
     * @override
     */
    public function visitExprList(Node $node): UnionType
    {
        $types = [];
        foreach ($node->children as $child_node) {
            $types[] = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $child_node, $this->should_catch_issue_exception);
        }
        return UnionType::merge($types);
    }

    /**
     * @unused-param $node
     * @override
     */
    public function visitExit(Node $node): UnionType
    {
        return NeverType::instance(false)->asRealUnionType();
    }
}

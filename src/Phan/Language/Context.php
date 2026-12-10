<?php

declare(strict_types=1);

namespace Phan\Language;

use ArrayObject;
use AssertionError;
use ast\Node;
use Closure;
use Exception;
use Phan\Analysis\CommentClassReferences;
use Phan\CodeBase;
use Phan\Exception\CodeBaseException;
use Phan\Issue;
use Phan\Language\Element\ClassElement;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Element\Method;
use Phan\Language\Element\Property;
use Phan\Language\Element\TypedElement;
use Phan\Language\Element\Variable;
use Phan\Language\FQSEN\FullyQualifiedClassConstantName;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedFunctionLikeName;
use Phan\Language\FQSEN\FullyQualifiedFunctionName;
use Phan\Language\FQSEN\FullyQualifiedGlobalConstantName;
use Phan\Language\FQSEN\FullyQualifiedGlobalStructuralElement;
use Phan\Language\FQSEN\FullyQualifiedMethodName;
use Phan\Language\FQSEN\FullyQualifiedPropertyName;
use Phan\Language\Scope\BranchScope;
use Phan\Language\Scope\GlobalScope;
use Phan\Language\Type\ArrayShapeType;
use Phan\Language\Type\LiteralIntType;
use Phan\Language\Type\TrueType;
use Phan\Library\StringUtil;
use RuntimeException;

/**
 * An object representing the context in which any
 * structural element (such as a class or method) lives.
 * @phan-file-suppress PhanPluginDescriptionlessCommentOnPublicMethod
 * @phan-file-suppress PhanPluginNoCommentOnPublicMethod TODO: Add comments
 */
class Context extends FileRef
{
    /**
     * @var string
     * The namespace of the file.
     * To be consistent with what ScopeVisitor sets in visitNamespace(), this is '\\' for the root namespace as well.
     */
    private $namespace = '\\';

    /**
     * @var int
     * The id of the namespace
     */
    private $namespace_id = 0;

    /**
     * @var array<int,array<string,NamespaceMapEntry>>
     * @phan-var associative-array<int,array<string,NamespaceMapEntry>>
     * Maps [int flags => [string name/namespace => NamespaceMapEntry(fqsen, is_used)]]
     * Note that for \ast\USE_CONST (global constants), this is case-sensitive,
     * but the remaining types are case-insensitive (stored with lowercase name).
     */
    private $namespace_map = [];

    /**
     * @var array<int,array<string,NamespaceMapEntry>>
     * @phan-var associative-array<int,array<string,NamespaceMapEntry>>
     * Maps [int flags => [string name/namespace => NamespaceMapEntry(fqsen, is_used)]]
     *
     * (This is used in the analysis phase after the parse phase)
     * @see self::$namespace_map
     */
    private $parse_namespace_map = [];

    /**
     * @var ArrayObject<string,Type> shared among all clones of this context. Can include GenericMultiType.
     */
    private $type_alias_map;

    /**
     * @var int
     * strict_types setting for the file
     */
    protected $strict_types = 0;

    /**
     * @var list<Node>
     * A list of nodes of loop statements that have been entered in the current functionlike scope.
     */
    protected $loop_nodes = [];

    /**
     * @var array<string,non-empty-list<int>> the names of the loop-carried variables (see LoopCarriedVariables) of the loops that this context is in,
     * mapped to the numbers of loops that this context was in when they were added, outermost first
     * (an inner loop that also assigns a loop-carried variable of an outer loop tracks it as well)
     */
    protected $loop_carried_variable_names = [];

    /**
     * @var array<int,array<string,bool>>
     * Tracks per-loop metadata such as which array variables have been written to via dimension assignment.
     * Keyed by spl_object_id($loop_node).
     */
    private static $loop_dim_written_map = [];

    /**
     * @var Scope
     * The current scope in this context
     */
    private $scope;

    /**
     * @var array<mixed,mixed>
     * caches union types for a given node
     */
    private $cache = [];

    /**
     * Create a new context
     */
    public function __construct()
    {
        $this->scope = new GlobalScope();
        $this->type_alias_map = new ArrayObject();
    }

    /**
     * @param string $namespace
     * The namespace of the file
     *
     * @return Context
     * A clone of this context with the given value is returned
     */
    public function withNamespace(string $namespace): Context
    {
        $context = clone($this);
        $context->namespace = $namespace;
        $context->namespace_id += 1;  // Assumes namespaces are walked in order
        $context->namespace_map = [];

        if ($context->namespace_id > 1) {
            $context->type_alias_map = new ArrayObject();
        }
        return $context;
    }

    /**
     * @return string
     * The namespace of the file
     */
    public function getNamespace(): string
    {
        return $this->namespace;
    }

    /**
     * @return int
     * The namespace id within the file (incrementing starting from 0)
     * Used because a file can have duplicate identical namespace declarations.
     */
    public function getNamespaceId(): int
    {
        return $this->namespace_id;
    }

    /**
     * @return bool
     * True if we have a mapped NS for the given named element
     */
    public function hasNamespaceMapFor(int $flags, string $name): bool
    {
        // Look for the mapping on the part before a
        // slash
        $name_parts = \explode('\\', $name, 2);
        if (\count($name_parts) > 1) {
            $name = $name_parts[0];
            // In php, namespaces, functions, and classes are case-insensitive.
            // However, constants are almost always case-insensitive.
            // The name we're looking for is a namespace(USE_NORMAL).
            // The suffix has type $flags
            $flags = \ast\flags\USE_NORMAL;
        }
        if ($flags !== \ast\flags\USE_CONST) {
            $name = \strtolower($name);
        }
        return isset($this->namespace_map[$flags][$name]);
    }

    /**
     * @return ?NamespaceMapEntry the `use` statement that hasNamespaceMapFor(\ast\flags\USE_NORMAL, $name) looks for, without marking it as used
     * @internal
     */
    public function getNamespaceMapEntryForClassName(string $name): ?NamespaceMapEntry
    {
        $pos = \strpos($name, '\\');
        return $this->namespace_map[\ast\flags\USE_NORMAL][\strtolower($pos === false ? $name : \substr($name, 0, $pos))] ?? null;
    }

    /**
     * @return FullyQualifiedGlobalStructuralElement
     * The namespace mapped name for the given flags and name
     */
    public function getNamespaceMapFor(
        int $flags,
        string $name
    ): FullyQualifiedGlobalStructuralElement {

        // Look for the mapping on the part before a
        // slash
        $name_parts = \explode('\\', $name, 2);
        if (\count($name_parts) > 1) {
            $name = $name_parts[0];
            $suffix = $name_parts[1];
            // In php, namespaces, functions, and classes are case-insensitive.
            // However, constants are almost always case-insensitive.
            // The name we're looking for is a namespace(USE_NORMAL).
            // The suffix has type $flags
            $map_flags = \ast\flags\USE_NORMAL;
        } else {
            $suffix = '';
            $map_flags = $flags;
        }
        if ($map_flags !== \ast\flags\USE_CONST) {
            $name_key = \strtolower($name);
        } else {
            $name_key = $name;
        }

        $namespace_map_entry = $this->namespace_map[$map_flags][$name_key] ?? null;

        if (!$namespace_map_entry) {
            throw new AssertionError("No namespace defined for name '$name_key'");
        }
        $fqsen = $namespace_map_entry->fqsen;
        $namespace_map_entry->is_used = true;

        // Create something of the corresponding type (which may or may not be within a suffix)
        if (!StringUtil::isNonZeroLengthString($suffix)) {
            return $fqsen;
        }

        switch ($flags) {
            case \ast\flags\USE_NORMAL:
                // @phan-suppress-next-line PhanThrowTypeAbsentForCall This and the suffix should have already been validated
                return FullyQualifiedClassName::fromFullyQualifiedString(
                    $fqsen->__toString() . '\\' . $suffix
                );
            case \ast\flags\USE_FUNCTION:
                // @phan-suppress-next-line PhanThrowTypeAbsentForCall
                return FullyQualifiedFunctionName::fromFullyQualifiedString(
                    $fqsen->__toString() . '\\' . $suffix
                );
            case \ast\flags\USE_CONST:
                // @phan-suppress-next-line PhanThrowTypeAbsentForCall
                return FullyQualifiedGlobalConstantName::fromFullyQualifiedString(
                    $fqsen->__toString() . '\\' . $suffix
                );
        }

        throw new AssertionError("Unknown flag $flags");
    }

    /**
     * @return Context
     * This context with the given value is returned
     *
     * TODO: Make code_base mandatory in a subsequent release
     */
    public function withNamespaceMap(
        int $flags,
        string $alias,
        FullyQualifiedGlobalStructuralElement $target,
        int $lineno,
        ?CodeBase $code_base = null
    ): Context {
        $original_alias = $alias;
        if ($flags !== \ast\flags\USE_CONST) {
            $alias = \strtolower($alias);
        } else {
            $last_part_index = \strrpos($alias, '\\');
            if ($last_part_index !== false) {
                // Convert the namespace to lowercase, but not the constant name.
                $alias = \strtolower(\substr($alias, 0, $last_part_index + 1)) . \substr($alias, $last_part_index + 1);
            }
        }
        // we may have imported this namespace map from the parse phase, making the target already exist
        // TODO: Warn if namespace_map already exists? Then again, `php -l` already does.
        $parse_entry = $this->parse_namespace_map[$flags][$alias] ?? null;
        if ($parse_entry !== null) {
            // We add entries to namespace_map only after encountering them
            // This is because statements can appear before 'use Foo\Bar;' (and those don't use the 'use' statement.)
            $this->namespace_map[$flags][$alias] = $parse_entry;
            return $this;
        }
        if (isset($this->namespace_map[$flags][$alias])) {
            if ($code_base) {
                $this->warnDuplicateUse($code_base, $target, $lineno, $flags, $alias);
            }
        }
        $this->namespace_map[$flags][$alias] = new NamespaceMapEntry($target, $original_alias, $lineno);
        return $this;
    }

    private function warnDuplicateUse(CodeBase $code_base, FullyQualifiedGlobalStructuralElement $target, int $lineno, int $flags, string $alias): void
    {
        switch ($flags) {
            case \ast\flags\USE_FUNCTION:
                $issue = Issue::DuplicateUseFunction;
                break;
            case \ast\flags\USE_CONST:
                $issue = Issue::DuplicateUseConstant;
                break;
            default:
                $issue = Issue::DuplicateUseNormal;
                break;
        }

        Issue::maybeEmit(
            $code_base,
            $this,
            $issue,
            $lineno,
            $target,
            $alias
        );
    }

    public function addTypeAlias(string $alias_name, Type $type): bool
    {
        if ($this->type_alias_map->offsetExists($alias_name)) {
            return false;
        }
        $this->type_alias_map->offsetSet($alias_name, $type);
        return true;
    }

    public function getTypeAlias(string $alias_name): ?Type
    {
        return $this->type_alias_map[$alias_name] ?? null;
    }

    /**
     * @param int $strict_types
     * The strict_type setting for the file
     *
     * @return Context
     * This context with the given value is returned
     */
    public function withStrictTypes(int $strict_types): Context
    {
        $this->strict_types = $strict_types;
        return $this;
    }

    /**
     * @return bool
     * Returns true if strict_types is set to 1 in this context.
     */
    public function isStrictTypes(): bool
    {
        return (1 === $this->strict_types);
    }

    /**
     * @return Scope
     * An object describing the contents of the current
     * scope.
     */
    public function getScope(): Scope
    {
        return $this->scope;
    }

    /**
     * Set the scope on the context
     */
    public function setScope(Scope $scope): void
    {
        $this->scope = $scope;
        // TODO: Less aggressive? ConditionVisitor creates a lot of scopes
        $this->cache = [];
    }

    /**
     * @return Context
     * A new context with the given scope
     * @phan-pure
     */
    public function withScope(Scope $scope): Context
    {
        $context = clone($this);
        $context->setScope($scope);
        return $context;
    }

    /**
     * @phan-pure
     */
    public function withEnterLoop(Node $node): Context
    {
        $context = clone($this);
        $context->loop_nodes[] = $node;
        return $context;
    }

    public function withExitLoop(Node $node): Context
    {
        $context = clone($this);

        while ($context->loop_nodes) {
            $popped_node = \array_pop($context->loop_nodes);
            if (!($popped_node instanceof Node)) {
                continue;
            }
            self::clearLoopDimWritesForLoop($popped_node);
            if ($popped_node === $node) {
                if ($context->loop_carried_variable_names) {
                    $depth = \count($context->loop_nodes);
                    $names = [];
                    foreach ($context->loop_carried_variable_names as $name => $depths) {
                        $depths = \array_values(\array_filter($depths, static fn(int $loop_depth): bool => $loop_depth <= $depth));
                        if ($depths) {
                            $names[$name] = $depths;
                        }
                    }
                    $context->loop_carried_variable_names = $names;
                }
                if (\count($context->loop_nodes) === 0) {
                    // @phan-suppress-next-line PhanUndeclaredProperty
                    foreach ($node->phan_deferred_checks ?? [] as $cb) {
                        $cb($context);
                    }
                }
                break;
            }
        }
        return $context;
    }

    /**
     * @suppress PhanUndeclaredProperty
     */
    public function deferCheckToOutermostLoop(Closure $closure): void
    {
        $node = $this->loop_nodes[0] ?? null;
        if ($node) {
            if (!isset($node->phan_deferred_checks)) {
                $node->phan_deferred_checks = [];
            }
            $node->phan_deferred_checks[] = $closure;
        }
    }

    /**
     * Returns a context in which the variables named $names are loop-carried variables of the innermost loop
     * (see LoopCarriedVariables)
     * @param list<string> $names
     */
    public function withLoopCarriedVariableNames(array $names): Context
    {
        $context = clone($this);
        $depth = \count($this->loop_nodes);
        foreach ($names as $name) {
            $context->loop_carried_variable_names[$name][] = $depth;
        }
        return $context;
    }

    /**
     * Whether $name is a loop-carried variable of a loop that this context is in (see LoopCarriedVariables)
     */
    public function isLoopCarriedVariableName(string $name): bool
    {
        return isset($this->loop_carried_variable_names[$name]);
    }

    /**
     * Returns the loop that the loop-carried variable $name was added for, if this context is in that loop (see LoopCarriedVariables)
     */
    public function getLoopNodeOfLoopCarriedVariable(string $name): ?Node
    {
        $depths = $this->loop_carried_variable_names[$name] ?? null;
        if ($depths === null) {
            return null;
        }
        return $this->loop_nodes[\end($depths) - 1] ?? null;
    }

    /**
     * Returns the loop that tracks the loop-carried variable $name outside of the loop $loop_node, if any:
     * the loop around $loop_node that also assigns $name (see LoopCarriedVariables)
     */
    public function getOuterLoopNodeOfLoopCarriedVariable(string $name, Node $loop_node): ?Node
    {
        $outer = null;
        foreach ($this->loop_carried_variable_names[$name] ?? [] as $depth) {
            $node = $this->loop_nodes[$depth - 1] ?? null;
            if ($node === $loop_node) {
                return $outer;
            }
            $outer = $node;
        }
        return null;
    }

    /**
     * Is this in a loop of the current function body (or global scope)?
     */
    public function isInLoop(): bool
    {
        return \count($this->loop_nodes) > 0;
    }

    /**
     * Fetches the innermost loop node.
     * @suppress PhanPossiblyFalseTypeReturn
     */
    public function getInnermostLoopNode(): Node
    {
        return \end($this->loop_nodes);
    }

    /**
     * @return list<Node>
     * Returns the list of loop nodes entered for this context, ordered from outermost to innermost.
     */
    public function getLoopNodeList(): array
    {
        return $this->loop_nodes;
    }

    /**
     * Records that the given array variable had a dimension written within the specified loop.
     */
    public function markLoopDimWrite(Node $loop_node, string $variable_name): void
    {
        $loop_id = \spl_object_id($loop_node);
        self::$loop_dim_written_map[$loop_id][$variable_name] = true;
    }

    /**
     * Returns true if the loop node recorded a dimension write for the given variable.
     */
    public function doesLoopRecordDimWrite(Node $loop_node, string $variable_name): bool
    {
        $loop_id = \spl_object_id($loop_node);
        return isset(self::$loop_dim_written_map[$loop_id][$variable_name]);
    }

    public function withoutLoops(): Context
    {
        $context = clone($this);
        $context->loop_nodes = [];
        $context->loop_carried_variable_names = [];
        return $context;
    }

    private static function clearLoopDimWritesForLoop(Node $loop_node): void
    {
        $loop_id = \spl_object_id($loop_node);
        unset(self::$loop_dim_written_map[$loop_id]);
    }

    /**
     * @return Context
     *
     * A new context with the a clone of the current scope.
     * This is useful when using AssignmentVisitor for things that aren't actually assignment operations.
     * (AssignmentVisitor modifies the passed in scope variables in place)
     */
    public function withClonedScope(): Context
    {
        $context = clone($this);
        $context->scope = clone($context->scope);
        return $context;
    }

    /**
     * @param Variable $variable
     * A variable to add to the scope for the new
     * context
     *
     * @return Context
     * A new context based on this with a variable
     * as defined by the parameters in scope
     * @phan-pure
     */
    public function withScopeVariable(
        Variable $variable
    ): Context {
        $scope = $this->scope;
        $new_type = $variable->getUnionType();
        if ($new_type->isEmpty() && !$new_type->isDefinitelyUndefined() && $new_type !== UnionType::impossible()) {
            // The condition visitors narrow a variable with this method. When no type of the variable can satisfy the
            // condition (e.g. `!is_string($s)` on a string, `$array <= 1`, `!in_array($x, [...], true)` removing every
            // literal), the branch is impossible. Mark that with a distinct empty type: an empty type is otherwise
            // indistinguishable from an unknown one (e.g. an assignment with no inferable type), and ContextMergeVisitor
            // must let a dead branch contribute nothing to the merged type while an unknown branch contributes `mixed`.
            $previous = $scope->getVariableByNameOrNull($variable->getName());
            if ($previous && !$previous->getUnionType()->isEmpty()) {
                $variable->setUnionType(UnionType::impossible());
            }
        }
        if ($scope instanceof GlobalScope) {
            // GlobalScope::withVariable() adds the variable to the global scope itself, which every statement of the file
            // (and every function using `global`) shares. The condition visitors use this method to narrow a variable
            // within one branch, e.g. the condition of a ternary used as an argument (ArgumentType) or in a return expression,
            // so narrow in a BranchScope on top of the global scope instead (BlockAnalysisVisitor already does this for
            // statements, and folds the result back into the global scope after the statement).
            $scope = new BranchScope($scope);
        }
        return $this->withScope(
            $scope->withVariable($variable)
        );
    }

    /**
     * @param Variable $variable
     * A variable to add to the scope for the new
     * context
     */
    public function addGlobalScopeVariable(Variable $variable): void
    {
        $this->scope->addGlobalVariable($variable);
    }

    /**
     * Add a variable to this context's scope. Note that
     * this does not create a new context. You're actually
     * injecting the variable into the context. Use with
     * caution.
     *
     * @param Variable $variable
     * A variable to inject into this context
     */
    public function addScopeVariable(
        Variable $variable
    ): void {
        $this->scope->addVariable($variable);
    }

    /**
     * Unset a variable in this context's scope. Note that
     * this does not create a new context. You're actually
     * removing the variable from the context. Use with
     * caution.
     *
     * @param string $variable_name
     * The name of a variable to remove from the context.
     */
    public function unsetScopeVariable(
        string $variable_name
    ): void {
        $this->scope->unsetVariable($variable_name);
    }

    /**
     * Returns a string representing this Context for debugging
     * @suppress PhanUnreferencedPublicMethod kept around to make it easy to dump variables in a context
     */
    public function toDebugString(): string
    {
        $result = (string)$this;
        foreach ($this->scope->getVariableMap() as $variable) {
            $result .= "\n{$variable->getDebugRepresentation()}";
        }
        return $result;
    }

    /**
     * @return bool
     * True if this context is currently within a class
     * scope, else false.
     */
    public function isInClassScope(): bool
    {
        return $this->scope->isInClassScope();
    }

    /**
     * @return FullyQualifiedClassName
     * A fully-qualified structural element name describing
     * the current class in scope.
     */
    public function getClassFQSEN(): FullyQualifiedClassName
    {
        return $this->scope->getClassFQSEN();
    }

    public function getClassFQSENOrNull(): ?FullyQualifiedClassName
    {
        return $this->scope->getClassFQSENOrNull();
    }

    /**
     * @return bool
     * True if this context is currently within a property
     * scope, else false.
     * @suppress PhanUnreferencedPublicMethod
     */
    public function isInPropertyScope(): bool
    {
        return $this->scope->isInPropertyScope();
    }

    /**
     * @return FullyQualifiedPropertyName
     * A fully-qualified structural element name describing
     * the current property in scope.
     */
    public function getPropertyFQSEN(): FullyQualifiedPropertyName
    {
        return $this->scope->getPropertyFQSEN();
    }

    /**
     * @return bool
     * True if this context is currently within a class constant
     * scope, else false.
     * @suppress PhanUnreferencedPublicMethod
     */
    public function isInClassConstantScope(): bool
    {
        return $this->scope->isInClassConstantScope();
    }

    /**
     * @return FullyQualifiedClassConstantName
     * A fully-qualified structural element name describing
     * the current class constant in scope.
     */
    public function getClassConstantFQSEN(): FullyQualifiedClassConstantName
    {
        return $this->scope->getClassConstantFQSEN();
    }

    /**
     * @param CodeBase $code_base
     * The global code base holding all state
     *
     * @return Clazz
     * Get the class in this scope, or fail real hard
     *
     * @throws CodeBaseException
     * Thrown if we can't find the class in scope within the
     * given codebase.
     */
    public function getClassInScope(CodeBase $code_base): Clazz
    {
        if (!$this->scope->isInClassScope()) {
            throw new AssertionError("Must be in class scope to get class");
        }

        if (!$code_base->hasClassWithFQSEN($this->getClassFQSEN())) {
            throw new CodeBaseException(
                $this->getClassFQSEN(),
                "Cannot find class with FQSEN {$this->getClassFQSEN()} in context {$this}"
            );
        }

        return $code_base->getClassByFQSEN(
            $this->getClassFQSEN()
        );
    }

    /**
     * @param CodeBase $code_base
     * The global code base holding all state
     *
     * @return Property
     * Get the property in this scope, or fail real hard
     *
     * @throws CodeBaseException
     * Thrown if we can't find the property in scope within the
     * given codebase.
     */
    public function getPropertyInScope(CodeBase $code_base): Property
    {
        if (!$this->scope->isInPropertyScope()) {
            throw new AssertionError("Must be in property scope to get property");
        }

        $property_fqsen = $this->getPropertyFQSEN();
        if (!$code_base->hasPropertyWithFQSEN($property_fqsen)) {
            throw new CodeBaseException(
                $property_fqsen,
                "Cannot find class with FQSEN {$property_fqsen} in context {$this}"
            );
        }

        return $code_base->getPropertyByFQSEN(
            $property_fqsen
        );
    }

    /**
     * @return bool
     * True if this context is currently within a method,
     * function or closure scope.
     */
    public function isInFunctionLikeScope(): bool
    {
        return $this->scope->isInFunctionLikeScope();
    }

    /**
     * @return bool
     * True if this context is currently within a method.
     */
    public function isInMethodScope(): bool
    {
        return $this->scope->isInMethodLikeScope();
    }

    /**
     * @return FullyQualifiedFunctionLikeName|FullyQualifiedMethodName|FullyQualifiedFunctionName
     * A fully-qualified structural element name describing
     * the current function or method in scope.
     */
    public function getFunctionLikeFQSEN() : FullyQualifiedFunctionLikeName|FullyQualifiedFunctionName|FullyQualifiedMethodName
    {
        $scope = $this->scope;
        if (!$scope->isInFunctionLikeScope()) {
            throw new AssertionError("Must be in function-like scope to get function-like FQSEN");
        }
        return $scope->getFunctionLikeFQSEN();
    }

    /**
     * @param CodeBase $code_base
     * The global code base holding all state
     *
     * @return Element\Func|Element\Method
     * Get the method in this scope or fail real hard
     */
    public function getFunctionLikeInScope(
        CodeBase $code_base
    ): FunctionInterface {
        $fqsen = $this->getFunctionLikeFQSEN();

        if ($fqsen instanceof FullyQualifiedFunctionName) {
            if (!$code_base->hasFunctionWithFQSEN($fqsen)) {
                throw new RuntimeException("The function $fqsen does not exist, but Phan is in that function's scope");
            }
            return $code_base->getFunctionByFQSEN($fqsen);
        }

        if ($fqsen instanceof FullyQualifiedMethodName) {
            if (!$code_base->hasMethodWithFQSEN($fqsen)) {
                throw new RuntimeException("Method $fqsen does not exist");
            }
            return $code_base->getMethodByFQSEN($fqsen);
        }

        throw new AssertionError("FQSEN must be for a function or method");
    }

    /**
     * @return bool
     * True if we're within the scope of a class, method,
     * function or closure. False if we're in the global
     * scope
     * @suppress PhanUnreferencedPublicMethod
     */
    public function isInElementScope(): bool
    {
        return $this->scope->isInElementScope();
    }

    /**
     * @return bool
     * True if we're in the global scope (not in a class,
     * method, function, closure).
     */
    public function isInGlobalScope(): bool
    {
        return !$this->scope->isInElementScope();
    }

    /**
     * @return string a summary of the current symbol scope to use in baselines (class/method/function)
     */
    public function getFileScopeSummaryForBaseline(): string
    {
        if ($this->scope->isInFunctionLikeScope()) {
            $fqsen = (string)$this->scope->getFunctionLikeFQSEN();
            return self::normalizeBaselineSymbol($fqsen);
        }
        if ($this->scope->isInClassScope()) {
            $class_fqsen = (string)$this->scope->getClassFQSEN();
            return self::normalizeBaselineSymbol($class_fqsen);
        }
        return FileRef::getProjectRelativePathForPath($this->file);
    }

    private static function normalizeBaselineSymbol(string $symbol): string
    {
        // The regexes can only match if these substrings occur, and most symbols contain neither.
        if (\stripos($symbol, 'anonymous_class_') !== false) {
            $symbol = \preg_replace('/anonymous_class_[0-9a-f]+/i', 'anonymous_class', $symbol) ?? $symbol;
        }
        if (\stripos($symbol, '\\closure_') !== false) {
            $symbol = \preg_replace('/\\\\closure_[0-9a-f]+/i', '\\closure', $symbol) ?? $symbol;
        }
        return $symbol;
    }

    /**
     * @param CodeBase $code_base
     * The code base from which to retrieve a class constant in scope
     *
     * @return Element\ClassConstant
     * Get the class constant in this scope, or fail real hard
     *
     * @throws CodeBaseException
     * Thrown if we can't find the class constant in scope within the
     * given codebase.
     */
    public function getClassConstantInScope(CodeBase $code_base): Element\ClassConstant
    {
        if (!$this->scope->isInClassConstantScope()) {
            throw new AssertionError("Must be in class constant scope to get class constant");
        }

        $constant_fqsen = $this->scope->getClassConstantFQSEN();
        if (!$code_base->hasClassConstantWithFQSEN($constant_fqsen)) {
            throw new CodeBaseException(
                $constant_fqsen,
                "Cannot find class constant with FQSEN {$constant_fqsen} in context {$this}"
            );
        }

        return $code_base->getClassConstantByFQSEN(
            $constant_fqsen
        );
    }

    /**
     * @param CodeBase $code_base
     * The code base from which to retrieve the TypedElement
     *
     * @return TypedElement
     * The element whose scope we're in. If we're in the global
     * scope this method will go down in flames and take your
     * process with it.
     *
     * @throws CodeBaseException if this was called without first checking
     * if this context is in an element scope
     */
    public function getElementInScope(CodeBase $code_base): TypedElement
    {
        if ($this->scope->isInFunctionLikeScope()) {
            return $this->getFunctionLikeInScope($code_base);
        } elseif ($this->scope->isInPropertyScope()) {
            return $this->getPropertyInScope($code_base);
        } elseif ($this->scope->isInClassConstantScope()) {
            return $this->getClassConstantInScope($code_base);
        } elseif ($this->scope->isInClassScope()) {
            return $this->getClassInScope($code_base);
        }

        throw new CodeBaseException(
            null,
            "Cannot get element in scope if we're in the global scope"
        );
    }

    /**
     * @param CodeBase $code_base
     * The code base from which to retrieve a possible TypedElement
     * that contains an issue suppression list
     *
     * @param string $issue_name
     * The name of the issue which is being checked for membership
     * in an issue suppression list.
     *
     * @return bool
     * True if issues with the given name are suppressed within
     * this context.
     */
    public function hasSuppressIssue(
        CodeBase $code_base,
        string $issue_name
    ): bool {
        ++Issue::$emit_attempt_count;
        if ($code_base->hasFileLevelSuppression($this->file, $issue_name)) {
            return true;
        }
        if (!$this->scope->isInElementScope()) {
            return false;
        }

        try {
            $element = $this->getElementInScope($code_base);
        } catch (Exception) {
            return false;
        }
        if ($element instanceof ClassElement) {
            $defining_fqsen = $element->getRealDefiningFQSEN();
            if ($defining_fqsen !== $element->getFQSEN()) {
                if ($defining_fqsen instanceof FullyQualifiedMethodName) {
                    $element = $code_base->getMethodByFQSEN($defining_fqsen);
                } elseif ($defining_fqsen instanceof FullyQualifiedPropertyName) {
                    $element = $code_base->getPropertyByFQSEN($defining_fqsen);
                } elseif ($defining_fqsen instanceof FullyQualifiedClassConstantName) {
                    $element = $code_base->getClassConstantByFQSEN($defining_fqsen);
                }
            }
        }
        $has_suppress_issue = $element->hasSuppressIssue($issue_name);

        // For magic methods from PHPDoc, also check the parent class's suppressions
        // This allows class-level @suppress annotations to apply to @method tags
        if (!$has_suppress_issue && $element instanceof Method && $element->isFromPHPDoc()) {
            try {
                $class = $element->getClass($code_base);
                $has_suppress_issue = $class->hasSuppressIssue($issue_name);
                if ($has_suppress_issue) {
                    $class->incrementSuppressIssueCount($issue_name);
                }
            } catch (Exception) {
                // If we can't get the class, just use the method's suppression status
            }
        }

        // Increment the suppression use count
        if ($has_suppress_issue && !($element instanceof Method && $element->isFromPHPDoc())) {
            $element->incrementSuppressIssueCount($issue_name);
        }

        return $has_suppress_issue;
    }

    /**
     * $this->cache is reused for multiple types of caches
     * We xor the node ids with the following bits so that the values don't overlap.
     * (The node id is based on \spl_object_id(), which is the object ID number.
     *
     * (This caching scheme makes a reasonable assumption
     * that there are less than 1 billion Node objects on 32-bit systems,
     * (It'd run out of memory with more than 4 bytes needed per Node)
     * and less than (1 << 62) objects on 64-bit systems.)
     *
     * It also assumes that nodes won't be freed while this Context still exists
     *
     * 0x00(node_id) is used for getUnionTypeOfNodeIfCached(int $node_id, false)
     * 0x10(node_id) is used for getUnionTypeOfNodeIfCached(int $node_id, true)
     * 0x01(node_id) is used for getCachedClassListOfNode(int $node_id)
     */
    public const HIGH_BIT_1 = (1 << (\PHP_INT_SIZE * 8) - 1);
    public const HIGH_BIT_2 = (1 << (\PHP_INT_SIZE * 8) - 2);

    /**
     * @param int $node_id \spl_object_id($node)
     * @param bool $should_catch_issue_exception the value passed to UnionTypeVisitor
     */
    public function getUnionTypeOfNodeIfCached(int $node_id, bool $should_catch_issue_exception): ?UnionType
    {
        if ($should_catch_issue_exception) {
            return $this->cache[$node_id] ?? null;
        }
        return $this->cache[$node_id ^ self::HIGH_BIT_1] ?? null;
    }

    /**
     * TODO: This may be unsafe? Clear the cache after a function goes out of scope.
     *
     * A UnionType is only cached if there is no exception.
     *
     * @param int $node_id \spl_object_id($node)
     * @param UnionType $type the type to cache.
     * @param bool $should_catch_issue_exception the value passed to UnionTypeVisitor
     */
    public function setCachedUnionTypeOfNode(int $node_id, UnionType $type, bool $should_catch_issue_exception): void
    {
        if (!$should_catch_issue_exception) {
            $this->cache[$node_id ^ self::HIGH_BIT_1] = $type;
            // If we weren't suppressing exceptions and setCachedUnionTypeOfNode was called,
            // that would mean that there were no exceptions to catch.
            // So, that means the UnionType for should_catch_issue_exception = true will be the same
        }
        $this->cache[$node_id] = $type;
    }

    /**
     * @return ?array{0:UnionType,1:Clazz[]} $result
     */
    public function getCachedClassListOfNode(int $node_id): ?array
    {
        return $this->cache[$node_id ^ self::HIGH_BIT_2] ?? null;
    }

    /**
     * TODO: This may be unsafe? Clear the cache after a function goes out of scope.
     * @param int $node_id \spl_object_id($node)
     * @param array{0:UnionType,1:Clazz[]} $result
     */
    public function setCachedClassListOfNode(int $node_id, array $result): void
    {
        $this->cache[$node_id ^ self::HIGH_BIT_2] = $result;
    }

    public function clearCachedUnionTypes(): void
    {
        $this->cache = [];
    }

    /**
     * Gets Phan's internal representation of all of the 'use elem;' statements in a namespace.
     * Use hasNamespaceMapFor and getNamespaceMapFor instead.
     *
     * @internal
     *
     * @return array<int,array<string,NamespaceMapEntry>> maps use kind flags to the entries.
     * @phan-return associative-array<int,array<string,NamespaceMapEntry>> maps use kind flags to the entries.
     */
    public function getNamespaceMap(): array
    {
        return $this->namespace_map;
    }

    /**
     * Warn about any unused \ast\AST_USE or \ast\AST_GROUP_USE nodes (`use Foo\Bar;`)
     * This should be called after analyzing the end of a namespace (And before analyzing the next namespace)
     *
     * @param CodeBase $code_base
     * The code base within which we're operating
     *
     * @internal
     */
    public function warnAboutUnusedUseElements(CodeBase $code_base): void
    {
        $names_in_comments = null;
        foreach ($this->namespace_map as $flags => $entries_for_flag) {
            foreach ($entries_for_flag as $alias => $namespace_map_entry) {
                if ($namespace_map_entry->is_used) {
                    continue;
                }
                if ($flags === \ast\flags\USE_NORMAL) {
                    // The type of the comment of a statement (`/** (at)var Foo $x */` above an assignment) is not part of the AST.
                    // (The comments are only read for a file with a `use` statement that nothing else refers to)
                    $names_in_comments ??= CommentClassReferences::namesInNamespace($this->file, $this->namespace_id);
                    // (A comment on a line before the `use` statement does not refer to it)
                    if (($names_in_comments[$alias] ?? 0) >= $namespace_map_entry->lineno) {
                        $namespace_map_entry->is_used = true;
                        continue;
                    }
                }
                switch ($flags) {
                    case \ast\flags\USE_NORMAL:
                    default:
                        $issue_type = Issue::UnreferencedUseNormal;
                        break;
                    case \ast\flags\USE_FUNCTION:
                        $issue_type = Issue::UnreferencedUseFunction;
                        break;
                    case \ast\flags\USE_CONST:
                        $issue_type = Issue::UnreferencedUseConstant;
                        break;
                }
                Issue::maybeEmit(
                    $code_base,
                    $this,
                    $issue_type,
                    $namespace_map_entry->lineno,
                    $namespace_map_entry->original_name,
                    (string)$namespace_map_entry->fqsen
                );
            }
        }
    }

    /**
     * @internal
     */
    public function importNamespaceMapFromParsePhase(CodeBase $code_base): void
    {
        $this->parse_namespace_map = $code_base->getNamespaceMapFromParsePhase($this->file, $this->namespace, $this->namespace_id);
    }

    /**
     * Copy private properties of $other to this
     */
    final protected function copyPropertiesFrom(Context $other): void
    {
        $this->file = $other->file;
        $this->line_number_start = $other->line_number_start;
        $this->namespace = $other->namespace;
        $this->namespace_id = $other->namespace_id;
        $this->namespace_map = $other->namespace_map;
        $this->parse_namespace_map = $other->parse_namespace_map;
        $this->strict_types = $other->strict_types;
        $this->loop_nodes = $other->loop_nodes;
        $this->scope = $other->scope;
        $this->cache = $other->cache;
    }

    /**
     * This name is internally used by Phan to track the properties of $this similarly to the way array shapes are represented.
     */
    public const VAR_NAME_THIS_PROPERTIES = "phan\0\$this";

    /** The name of the variable for the properties of `$this` that `method_exists($this->name, ...)` showed a method of */
    public const VAR_NAME_THIS_PROPERTIES_WITH_METHODS = "phan\0\$this->properties with methods";

    /**
     * This name is internally used by Phan to track narrowed types of class constants (e.g., after `if (static::CONST !== null)`)
     */
    public const VAR_NAME_CLASS_CONSTANTS = "phan\0class_const";

    /**
     * This name is internally used by Phan to track narrowed types of static properties (e.g., after `if (self::$prop !== null)`)
     */
    public const VAR_NAME_STATIC_PROPERTIES = "phan\0static_prop";

    /**
     * The name of the pseudo-variable recording that a call such as `extract($array)` with keys Phan does not know
     * may have defined variables of any name in this scope.
     * Its type is the type such variables may have.
     */
    public const VAR_NAME_UNKNOWN_VARIABLES = "phan\0unknown variables";

    /** The prefix of the names of pseudo-variables recording that variables whose names start with a prefix may be defined (`extract($a, EXTR_PREFIX_ALL, 'p')`) */
    private const VAR_NAME_UNKNOWN_VARIABLES_WITH_PREFIX = "phan\0unknown variables with prefix ";

    /** The name of the pseudo-variable recording that one of the pseudo-variables above was added in this function */
    private const VAR_NAME_HAS_UNKNOWN_VARIABLES = "phan\0has unknown variables";

    /**
     * The prefix of the names of pseudo-variables recording that a variable was unset after such variables may have been defined.
     * Its type is the literal 1 while it applies, and 0 after a later `extract()` may define the variable again
     * (so that a merge of branches where it does and doesn't apply has a type with 1 and something else).
     */
    private const VAR_NAME_UNSET_AFTER_UNKNOWN_VARIABLES = "phan\0unset after unknown variables ";

    /**
     * Record that variables Phan does not know the names of may have been defined in this scope from here on,
     * with the given type (e.g. after `extract($array)`).
     *
     * @param ?string $prefix if non-null, only variables with names starting with this prefix may have been defined
     */
    public function addUnknownVariablesOfType(UnionType $type, ?string $prefix = null): void
    {
        $name = $prefix === null ? self::VAR_NAME_UNKNOWN_VARIABLES : self::VAR_NAME_UNKNOWN_VARIABLES_WITH_PREFIX . $prefix;
        $existing = $this->scope->getVariableByNameOrNull($name);
        if ($existing) {
            $type = $type->withUnionType($existing->getUnionType()->withIsPossiblyUndefined(false));
        }
        $this->scope->addVariable(new Variable($this, $name, $type->withIsPossiblyUndefined(false), 0));
        $this->scope->addVariable(new Variable($this, self::VAR_NAME_HAS_UNKNOWN_VARIABLES, UnionType::empty(), 0));
        // Any variable (with the prefix) may have been given another value: what was inferred about the properties of its value no longer applies
        foreach ($this->scope->getVariableMap() as $variable_name => $_) {
            $variable_name = (string)$variable_name;
            if (\str_starts_with($variable_name, "phan\0\$") && \str_ends_with($variable_name, '->properties')) {
                $name = \substr($variable_name, 6, -\strlen('->properties'));
                if ($prefix === null || \str_starts_with($name, $prefix)) {
                    $no_overrides = $this->variableWithoutPropertyOverrides($name);
                    if ($no_overrides) {
                        $this->scope->addVariable($no_overrides);
                    }
                }
            }
        }
        // The variables unset before may be defined again
        foreach ($this->scope->getVariableMap() as $variable_name => $_) {
            $variable_name = (string)$variable_name;
            if (\str_starts_with($variable_name, self::VAR_NAME_UNSET_AFTER_UNKNOWN_VARIABLES)
                && ($prefix === null || \str_starts_with(\substr($variable_name, \strlen(self::VAR_NAME_UNSET_AFTER_UNKNOWN_VARIABLES)), $prefix))) {
                $this->scope->addVariable(new Variable($this, $variable_name, LiteralIntType::instanceForValue(0, false)->asRealUnionType(), 0));
            }
        }
    }

    /**
     * Record that the variable $variable_name was unset: it is not one of the variables that an earlier `extract()` may have defined.
     */
    public function recordUnsetOfPossiblyUnknownVariable(string $variable_name): void
    {
        if ($this->getTypeOfPossiblyUnknownVariable($variable_name) !== null) {
            $this->scope->addVariable(new Variable($this, self::VAR_NAME_UNSET_AFTER_UNKNOWN_VARIABLES . $variable_name, LiteralIntType::instanceForValue(1, false)->asRealUnionType(), 0));
        }
    }

    /**
     * Returns the type that the variable $variable_name may have if it is not in the scope, because a call such as
     * `extract($array)` with keys Phan does not know may have defined it, or null if nothing may have defined it.
     *
     * The type is possibly undefined if that is only so on some of the branches that lead here
     * (the read of such a variable is at most possibly undeclared).
     */
    public function getTypeOfPossiblyUnknownVariable(string $variable_name): ?UnionType
    {
        if ($variable_name === 'this' || !$this->scope->hasVariableWithName(self::VAR_NAME_HAS_UNKNOWN_VARIABLES)) {
            return null;
        }
        // Whether unset($x) after extract() applies on all (or some) of the branches that lead here
        $is_possibly_unset = false;
        $unset = $this->scope->getVariableByNameOrNull(self::VAR_NAME_UNSET_AFTER_UNKNOWN_VARIABLES . $variable_name);
        if ($unset) {
            $unset_type = $unset->getUnionType();
            if ($unset_type->hasTypeMatchingCallback(static fn(Type $type): bool => $type instanceof LiteralIntType && $type->getValue() === 1)) {
                if (!$unset_type->isPossiblyUndefined() && $unset_type->typeCount() === 1) {
                    // unset($x) after extract()
                    return null;
                }
                $is_possibly_unset = true;
            }
        }
        $types = [];
        $is_possibly_undefined = true;
        foreach ($this->scope->getVariableMap() as $name => $variable) {
            $name = (string)$name;
            if ($name !== self::VAR_NAME_UNKNOWN_VARIABLES) {
                if (!\str_starts_with($name, self::VAR_NAME_UNKNOWN_VARIABLES_WITH_PREFIX)
                    || !\str_starts_with($variable_name, \substr($name, \strlen(self::VAR_NAME_UNKNOWN_VARIABLES_WITH_PREFIX)))) {
                    continue;
                }
            }
            $type = $variable->getUnionType();
            $is_possibly_undefined = $is_possibly_undefined && $type->isPossiblyUndefined();
            $types[] = $type->withIsPossiblyUndefined(false);
        }
        if (!$types) {
            return null;
        }
        return UnionType::merge($types)->withIsPossiblyUndefined($is_possibly_undefined || $is_possibly_unset);
    }

    /**
     * Returns true if a call such as `extract($array)` with keys Phan does not know has defined the variable $variable_name
     * on all of the branches that lead here (Phan can't prove that it is undeclared).
     */
    public function isVariablePossiblyDefinedByUnknownVariables(string $variable_name): bool
    {
        $type = $this->getTypeOfPossiblyUnknownVariable($variable_name);
        return $type !== null && !$type->isPossiblyUndefined();
    }

    /**
     * Analyzes the side effects of setting the type of $this->property to $type
     * @suppress PhanUnreferencedPublicMethod this might be used in the future
     */
    public function withThisPropertySetToType(Property $property, UnionType $type): Context
    {
        $old_union_type = $property->getUnionType();
        if ($this->scope->hasVariableWithName(self::VAR_NAME_THIS_PROPERTIES)) {
            $variable = clone($this->scope->getVariableByName(self::VAR_NAME_THIS_PROPERTIES));
            $old_type = $variable->getUnionType();
            $override_type = ArrayShapeType::fromFieldTypes([$property->getName() => $type], false);
            $override_type = self::addArrayShapeTypes($override_type, $old_type->getTypeSet(), $old_type->isPossiblyUndefined());

            $variable->setUnionType($override_type->asPHPDocUnionType());
        } else {
            // There is nothing inferred about any type

            if ($old_union_type->isEqualTo($type)) {
                // And this new type is what we already inferred, so there's nothing to do
                return $this;
            }
            $override_type = ArrayShapeType::fromFieldTypes([$property->getName() => $type], false);
            $variable = new Variable(
                $this,
                self::VAR_NAME_THIS_PROPERTIES,
                $override_type->asPHPDocUnionType(),
                0
            );
        }
        $context = $this->withScopeVariable($variable);
        $context->forgetPropertyOverridesOfReceiverInPlace('this->' . $property->getName());
        return $context;
    }

    /**
     * Analyzes the side effects of setting the type of $this->property_name to $type
     *
     * The caller should check if it is necessary to do this.
     */
    public function withThisPropertySetToTypeByName(string $property_name, UnionType $type): Context
    {
        if ($this->scope->hasVariableWithName(self::VAR_NAME_THIS_PROPERTIES)) {
            $variable = clone($this->scope->getVariableByName(self::VAR_NAME_THIS_PROPERTIES));
            $old_type = $variable->getUnionType();
            $override_type = ArrayShapeType::fromFieldTypes([$property_name => $type], false);
            $override_type = self::addArrayShapeTypes($override_type, $old_type->getTypeSet(), $old_type->isPossiblyUndefined());

            $variable->setUnionType($override_type->asPHPDocUnionType());
        } else {
            // There is nothing inferred about any type

            $override_type = ArrayShapeType::fromFieldTypes([$property_name => $type], false);
            $variable = new Variable(
                $this,
                self::VAR_NAME_THIS_PROPERTIES,
                $override_type->asPHPDocUnionType(),
                0
            );
        }
        $context = $this->withScopeVariable($variable);
        $context->forgetPropertyOverridesOfReceiverInPlace('this->' . $property_name);
        return $context;
    }

    /**
     * @param list<Type> $type_set
     * @param bool $type_set_is_possibly_undefined whether nothing was inferred on some of the branches that lead here
     * (the fields of $type_set are then possibly undefined)
     */
    private static function addArrayShapeTypes(ArrayShapeType $override_type, array $type_set, bool $type_set_is_possibly_undefined = false): ArrayShapeType
    {
        if (!$type_set) {
            return $override_type;
        }
        $array_shape_type_set = [];
        foreach ($type_set as $type) {
            if ($type instanceof ArrayShapeType) {
                $array_shape_type_set[] = $type;
            }
        }
        if ($array_shape_type_set) {
            // Add in all of the locally known types for other properties
            $override_type = ArrayShapeType::combineWithPrecedence($override_type, self::unionOfOverrides($array_shape_type_set, $type_set_is_possibly_undefined));
        }
        return $override_type;
    }

    /**
     * Returns the union of the array shapes of the types inferred for properties (or constants) on different branches.
     * A field that is missing from one of the shapes, or possibly undefined in one of them, is possibly undefined in the result
     * (unlike in ArrayShapeType::union()): on that branch, nothing may have been inferred, so the property may have its declared type.
     *
     * @param non-empty-list<ArrayShapeType> $array_shape_type_set
     * @param bool $is_possibly_undefined whether nothing was inferred on some of the branches (all fields are then possibly undefined)
     */
    private static function unionOfOverrides(array $array_shape_type_set, bool $is_possibly_undefined): ArrayShapeType
    {
        $union = ArrayShapeType::union($array_shape_type_set);
        if (\count($array_shape_type_set) === 1 && !$is_possibly_undefined) {
            return $union;
        }
        $field_types = $union->getFieldTypes();
        $changed = false;
        foreach ($field_types as $key => $field_type) {
            if ($field_type->isPossiblyUndefined()) {
                continue;
            }
            if ($is_possibly_undefined) {
                $field_types[$key] = $field_type->withIsPossiblyUndefined(true);
                $changed = true;
                continue;
            }
            foreach ($array_shape_type_set as $type) {
                $type_field_type = $type->getFieldTypes()[$key] ?? null;
                if (!$type_field_type || $type_field_type->isPossiblyUndefined()) {
                    $field_types[$key] = $field_type->withIsPossiblyUndefined(true);
                    $changed = true;
                    break;
                }
            }
        }
        return $changed ? ArrayShapeType::fromFieldTypes($field_types, false) : $union;
    }

    /**
     * @return list<string> the names of the properties of $this that may have an inferred type in this context
     * (getThisPropertyIfOverridden returns the type, or null if a type is only inferred in some of the branches)
     */
    public function getThisPropertyOverrideNames(): array
    {
        if (!$this->scope->hasVariableWithName(self::VAR_NAME_THIS_PROPERTIES)) {
            return [];
        }
        $names = [];
        foreach ($this->scope->getVariableByName(self::VAR_NAME_THIS_PROPERTIES)->getUnionType()->getTypeSet() as $type) {
            if ($type instanceof ArrayShapeType) {
                foreach ($type->getFieldTypes() as $name => $_) {
                    $names[(string)$name] = (string)$name;
                }
            }
        }
        return \array_values($names);
    }

    /**
     * @param list<string> $property_names
     * @return Context this context without what was inferred about these properties of $this
     */
    public function withoutThisPropertyOverrides(array $property_names): Context
    {
        $context = $this;
        if ($this->scope->hasVariableWithName(self::VAR_NAME_THIS_PROPERTIES_WITH_METHODS)) {
            foreach ($property_names as $property_name) {
                // (What `method_exists($this->name, 'method')` showed was about the value before)
                $context = $context->withoutVariableMethodsKnownToExist('this->' . $property_name);
            }
        }
        if (!$property_names || !$context->scope->hasVariableWithName(self::VAR_NAME_THIS_PROPERTIES)) {
            return $context;
        }
        // (The variable is replaced in this scope, and not removed: it can be a variable of a parent scope of a branch)
        $variable = clone($context->scope->getVariableByName(self::VAR_NAME_THIS_PROPERTIES));
        $type = $variable->getUnionType();
        foreach ($property_names as $property_name) {
            $type = $type->withoutArrayShapeField($property_name);
        }
        $variable->setUnionType($type);
        $context = $context->withScopeVariable($variable);
        foreach ($property_names as $property_name) {
            $context->forgetPropertyOverridesOfReceiverInPlace('this->' . $property_name);
        }
        return $context;
    }

    public function getThisPropertyIfOverridden(string $name): ?UnionType
    {
        if (!$this->scope->hasVariableWithName(self::VAR_NAME_THIS_PROPERTIES)) {
            return null;
        }
        $types = $this->scope->getVariableByName(self::VAR_NAME_THIS_PROPERTIES)->getUnionType();
        if ($types->isEmpty() || $types->isPossiblyUndefined()) {
            return null;
        }

        $result = null;
        foreach ($types->getTypeSet() as $type) {
            if (!$type instanceof ArrayShapeType) {
                return null;
            }
            $extra = $type->getFieldTypes()[$name] ?? null;
            if (!$extra || ($extra->isPossiblyUndefined() && !$extra->isDefinitelyUndefined())) {
                return null;
            }
            if ($result) {
                '@phan-var UnionType $result';
                // (`?Conn` on one branch and `Conn` on another is `?Conn`)
                $result = $result->withUnionType($extra)->withoutNonNullableDuplicates();
            } else {
                $result = $extra;
            }
        }
        // After `if (!$this->prop) { ... }` on mixed, `non-empty-mixed` and the falsey values are mixed again, as they are for a variable
        // (whose merged type is normalized). The merge of the branches may have combined the fields of the two shapes into one.
        return $result?->withFalseyAndNonEmptyMixedAsMixed();
    }

    /**
     * Set the type of a variable's property in this context after narrowing (e.g., in a conditional)
     * For example, after `if ($param->prop !== null)`, this tracks that `$param->prop` is non-null.
     *
     * Property narrowing correctly doesn't leak outside the conditional block where it was established.
     *
     * LIMITATION: Narrowing persists after variable reassignment within the same scope:
     * - if ($x->v !== null) { $x = new Item(); }  // The override for $x->v remains (wrong!)
     *
     * TODO:  track reassignments through BranchScope's parent fallback mechanism to try to fix above limitation
     *
     * @param string $variable_name the name of the variable (e.g., 'param')
     * @param string $property_name the name of the property (e.g., 'v')
     * @param UnionType $type the narrowed type
     */
    public function withVariablePropertySetToTypeByName(string $variable_name, string $property_name, UnionType $type): Context
    {
        $override_var_name = "phan\0\$" . $variable_name . "->properties";
        if ($this->scope->hasVariableWithName($override_var_name)) {
            $variable = clone($this->scope->getVariableByName($override_var_name));
            $old_type = $variable->getUnionType();
            $override_type = ArrayShapeType::fromFieldTypes([$property_name => $type], false);
            $override_type = self::addArrayShapeTypes($override_type, $old_type->getTypeSet(), $old_type->isPossiblyUndefined());

            $variable->setUnionType($override_type->asPHPDocUnionType());
        } else {
            // There is nothing inferred about any type

            $override_type = ArrayShapeType::fromFieldTypes([$property_name => $type], false);
            $variable = new Variable(
                $this,
                $override_var_name,
                $override_type->asPHPDocUnionType(),
                0
            );
        }
        $context = $this->withScopeVariable($variable);
        $context->forgetPropertyOverridesOfReceiverInPlace($variable_name . '->' . $property_name);
        return $context;
    }

    /**
     * Record that the object (or class) in this variable is known to have a method, in this context:
     * in the code that `method_exists($variable, 'name')` guards.
     * The method does not have to be declared by a class that Phan knows of: a call to it is not reported as undeclared.
     *
     * @param string $variable_name the name of the variable (e.g. 'e'), or what ContextNode::receiverOfMethodExists()
     * returns for a property of `$this` or for a class (`method_exists($this->driver, 'name')`, `method_exists(self::class, 'name')`)
     * @param string $method_name the name of the method
     */
    public function withVariableMethodKnownToExist(string $variable_name, string $method_name): Context
    {
        $known_var_name = "phan\0\$" . $variable_name . "->methods";
        $known_type = ArrayShapeType::fromFieldTypes([\strtolower($method_name) => TrueType::instance(false)->asPHPDocUnionType()], false);
        if ($this->scope->hasVariableWithName($known_var_name)) {
            $variable = clone($this->scope->getVariableByName($known_var_name));
            $old_type = $variable->getUnionType();
            if (!$old_type->isEmpty() && !$old_type->isPossiblyUndefined()) {
                // (Without the methods that are only known for some of the branches that lead here)
                $certain_types = [];
                foreach ($old_type->getTypeSet() as $old_shape) {
                    if ($old_shape instanceof ArrayShapeType) {
                        $certain_fields = [];
                        foreach ($old_shape->getFieldTypes() as $key => $field) {
                            if (!$field->isPossiblyUndefined()) {
                                $certain_fields[$key] = $field;
                            }
                        }
                        $certain_types[] = ArrayShapeType::fromFieldTypes($certain_fields, false);
                    }
                }
                if (\count($certain_types) === 1) {
                    $known_type = self::addArrayShapeTypes($known_type, $certain_types);
                }
            }
            $variable->setUnionType($known_type->asPHPDocUnionType());
        } else {
            $variable = new Variable($this, $known_var_name, $known_type->asPHPDocUnionType(), 0);
        }
        $context = $this->withScopeVariable($variable);
        if (\str_starts_with($variable_name, 'this->')) {
            // The properties of `$this` that this is known for, for a call of a method that assigns them.
            $names = [];
            foreach ($this->getThisPropertyNamesWithMethodsKnownToExist() as $name) {
                $names[$name] = TrueType::instance(false)->asPHPDocUnionType();
            }
            $names[\substr($variable_name, 6)] = TrueType::instance(false)->asPHPDocUnionType();
            $context = $context->withScopeVariable(new Variable(
                $this,
                self::VAR_NAME_THIS_PROPERTIES_WITH_METHODS,
                ArrayShapeType::fromFieldTypes($names, false)->asPHPDocUnionType(),
                0
            ));
        }
        return $context;
    }

    /**
     * @return list<string> the names of the properties of `$this` that a method may be known to exist for in this context
     * (isVariableMethodKnownToExist() with `'this->' . $name` tells whether it is)
     */
    public function getThisPropertyNamesWithMethodsKnownToExist(): array
    {
        if (!$this->scope->hasVariableWithName(self::VAR_NAME_THIS_PROPERTIES_WITH_METHODS)) {
            return [];
        }
        $names = [];
        foreach ($this->scope->getVariableByName(self::VAR_NAME_THIS_PROPERTIES_WITH_METHODS)->getUnionType()->getTypeSet() as $type) {
            if ($type instanceof ArrayShapeType) {
                foreach ($type->getFieldTypes() as $name => $_) {
                    $names[(string)$name] = (string)$name;
                }
            }
        }
        return \array_values($names);
    }

    /**
     * @return bool whether the object (or class) in this variable is known to have this method in this context
     * (see withVariableMethodKnownToExist()). Not when that is only known for some of the branches that lead here.
     */
    public function isVariableMethodKnownToExist(string $variable_name, string $method_name): bool
    {
        $known_var_name = "phan\0\$" . $variable_name . "->methods";
        if (!$this->scope->hasVariableWithName($known_var_name)) {
            return false;
        }
        $types = $this->scope->getVariableByName($known_var_name)->getUnionType();
        if ($types->isEmpty() || $types->isPossiblyUndefined()) {
            return false;
        }
        $method_name = \strtolower($method_name);
        foreach ($types->getTypeSet() as $type) {
            if (!$type instanceof ArrayShapeType) {
                return false;
            }
            $field = $type->getFieldTypes()[$method_name] ?? null;
            if (!$field || $field->isPossiblyUndefined()) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return Context this context without what is known about the methods of the variable (it is assigned another value)
     */
    public function withoutVariableMethodsKnownToExist(string $variable_name): Context
    {
        $context = $this;
        $no_property_overrides = $this->variableWithoutPropertyOverrides($variable_name);
        if ($no_property_overrides) {
            $context = $context->withScopeVariable($no_property_overrides);
            // (And for the properties of its properties, `$x->a->b`: see forgetPropertyOverridesOfReceiverInPlace())
            foreach ($this->getVariablePropertyOverrideNames($variable_name) as $name) {
                $context->forgetPropertyOverridesOfReceiverInPlace($variable_name . '->' . $name);
            }
        }
        $known_var_name = "phan\0\$" . $variable_name . "->methods";
        if (!$context->scope->hasVariableWithName($known_var_name) || $context->hasNoMethodsKnownToExist($known_var_name)) {
            return $context;
        }
        return $context->withScopeVariable($context->variableForNoMethodsKnownToExist($known_var_name));
    }

    /**
     * When a variable is assigned another value, what was inferred about the properties of the object it held (`$x->prop`) no longer applies.
     * (Also for a property that is a receiver, `this->a`: see PropertyWrites::getReceiverKey())
     * @return ?Variable the replacement for the variable holding those types, or null if nothing was inferred
     * (The variable is replaced, and not removed: it can be a variable of a parent scope of a branch)
     */
    private function variableWithoutPropertyOverrides(string $variable_name): ?Variable
    {
        $override_var_name = "phan\0\$" . $variable_name . "->properties";
        if (!$this->scope->hasVariableWithName($override_var_name)) {
            return null;
        }
        $variable = $this->scope->getVariableByName($override_var_name);
        $empty = ArrayShapeType::fromFieldTypes([], false)->asPHPDocUnionType();
        if ($variable->getUnionType()->isIdenticalTo($empty)) {
            return null;
        }
        $variable = clone($variable);
        $variable->setUnionType($empty);
        return $variable;
    }

    /**
     * What was inferred about the properties of a property (`$this->a->b`) applies while the type inferred for that property (`$this->a`)
     * is unchanged (see PropertyWrites::getReceiverKey()). When that type is set or forgotten, this forgets, modifying this context,
     * the types inferred for the properties of the receiver $receiver (`this->a`, `x->a`, the key of a static property),
     * and for the properties of those properties (`this->a->b`).
     */
    private function forgetPropertyOverridesOfReceiverInPlace(string $receiver): void
    {
        $variable = $this->variableWithoutPropertyOverrides($receiver);
        if (!$variable) {
            return;
        }
        foreach ($this->getVariablePropertyOverrideNames($receiver) as $name) {
            $this->forgetPropertyOverridesOfReceiverInPlace($receiver . '->' . $name);
        }
        $this->addScopeVariable($variable);
    }

    /**
     * @return Context this context without what was inferred for the properties of the receiver $receiver and of the receivers below it,
     * as in forgetPropertyOverridesOfReceiverInPlace(): a call may have changed the object (`$this->engine` in `$this->clearEngineLabel()`).
     * The type inferred for the receiver itself is kept.
     */
    public function withoutPropertyOverridesOfReceiver(string $receiver): Context
    {
        $variable = $this->variableWithoutPropertyOverrides($receiver);
        if (!$variable) {
            return $this;
        }
        $context = $this->withScopeVariable($variable);
        foreach ($this->getVariablePropertyOverrideNames($receiver) as $name) {
            $context->forgetPropertyOverridesOfReceiverInPlace($receiver . '->' . $name);
        }
        return $context;
    }

    /**
     * Forget what is known about the methods of the variable and the types inferred for its properties, in the scope of this context:
     * the variable is assigned another value by something that adds the variable to the scope
     * (an element of `[$a, $b] = ...`, an argument that is passed by reference, the variable of a `catch`).
     */
    public function forgetVariableMethodsKnownToExist(string $variable_name): void
    {
        $this->forgetPropertyOverridesOfReceiverInPlace($variable_name);
        $known_var_name = "phan\0\$" . $variable_name . "->methods";
        if ($this->scope->hasVariableWithName($known_var_name) && !$this->hasNoMethodsKnownToExist($known_var_name)) {
            $this->addScopeVariable($this->variableForNoMethodsKnownToExist($known_var_name));
        }
    }

    /**
     * Forget what is known about the methods of a property of `$this`, in the scope of this context
     * (an element of `[$this->a, $b] = ...`, an argument that is passed by reference).
     * @param Node $node a node for a property
     */
    public function forgetMethodsKnownToExistOfThisPropertyNode(Node $node): void
    {
        if (!$this->scope->hasVariableWithName(self::VAR_NAME_THIS_PROPERTIES_WITH_METHODS)) {
            return;
        }
        $expr = $node->children['expr'] ?? null;
        $name = $node->children['prop'] ?? null;
        if ($node->kind === \ast\AST_PROP && $expr instanceof Node && $expr->kind === \ast\AST_VAR && $expr->children['name'] === 'this' && \is_string($name)) {
            $this->forgetVariableMethodsKnownToExist('this->' . $name);
        }
    }

    /**
     * @return bool whether what was known about the methods is already forgotten in this scope (see variableForNoMethodsKnownToExist())
     */
    private function hasNoMethodsKnownToExist(string $known_var_name): bool
    {
        $types = $this->scope->getVariableByName($known_var_name)->getUnionType()->getTypeSet();
        if (\count($types) !== 1) {
            return false;
        }
        $type = \reset($types);
        return $type instanceof ArrayShapeType && !$type->getFieldTypes();
    }

    /**
     * The variable is replaced in the scope, and not removed: it can be a variable of a parent scope of a branch.
     * Its type is an array shape without fields, and not the empty union type:
     * when a branch with it is merged with one where methods are known, their fields are possibly undefined after that.
     */
    private function variableForNoMethodsKnownToExist(string $known_var_name): Variable
    {
        $variable = clone($this->scope->getVariableByName($known_var_name));
        $variable->setUnionType(ArrayShapeType::fromFieldTypes([], false)->asPHPDocUnionType());
        return $variable;
    }

    /**
     * @return list<string> the names of the properties of the variable that may have a narrowed type in this context
     * (getVariablePropertyIfOverridden returns the type, or null if a type is only inferred in some of the branches)
     */
    public function getVariablePropertyOverrideNames(string $variable_name): array
    {
        $override_var_name = "phan\0\$" . $variable_name . "->properties";
        if (!$this->scope->hasVariableWithName($override_var_name)) {
            return [];
        }
        $names = [];
        foreach ($this->scope->getVariableByName($override_var_name)->getUnionType()->getTypeSet() as $type) {
            if ($type instanceof ArrayShapeType) {
                foreach ($type->getFieldTypes() as $name => $_) {
                    $names[(string)$name] = (string)$name;
                }
            }
        }
        return \array_values($names);
    }

    /**
     * Sets (or with null, forgets) the type of `self::$prop` (also `static::$prop` and `parent::$prop`) in the scope of this context,
     * modifying this context (for the effects of a call on the arguments it is passed by reference).
     */
    public function setStaticPropertyTypeInPlace(string $property_name, ?UnionType $type): void
    {
        $new_context = $type !== null ? $this->withStaticPropertySetToTypeByName($property_name, $type) : $this->withoutStaticPropertyOverrides([$property_name]);
        if ($new_context !== $this && $new_context->scope->hasVariableWithName(self::VAR_NAME_STATIC_PROPERTIES)) {
            $this->addScopeVariable($new_context->scope->getVariableByName(self::VAR_NAME_STATIC_PROPERTIES));
            // (Only that variable is copied from $new_context)
            $this->forgetPropertyOverridesOfReceiverInPlace($property_name);
        }
    }

    /**
     * Sets (or with null, forgets) the type of `$this->prop` (for $variable_name 'this') or `$variable_name->prop` in the scope of this context,
     * modifying this context (for the effects of a call on the arguments it is passed by reference).
     */
    public function setPropertyTypeInPlace(string $variable_name, string $property_name, ?UnionType $type): void
    {
        if ($variable_name === 'this') {
            $override_var_name = self::VAR_NAME_THIS_PROPERTIES;
            $new_context = $type !== null ? $this->withThisPropertySetToTypeByName($property_name, $type) : $this->withoutThisPropertyOverrides([$property_name]);
        } else {
            $override_var_name = "phan\0\$" . $variable_name . "->properties";
            $new_context = $type !== null
                ? $this->withVariablePropertySetToTypeByName($variable_name, $property_name, $type)
                : $this->withoutVariablePropertyOverrides($variable_name, [$property_name]);
        }
        if ($new_context !== $this && $new_context->scope->hasVariableWithName($override_var_name)) {
            $this->addScopeVariable($new_context->scope->getVariableByName($override_var_name));
            // (Only that variable is copied from $new_context)
            $this->forgetPropertyOverridesOfReceiverInPlace($variable_name . '->' . $property_name);
        }
    }

    /**
     * A write to `$receiver->$property_name` may write the same object that another variable (or `$this`) refers to
     * (`$b = $a; $b->data = [...];` changes `$a->data`). Modifies this context:
     * the type inferred for `->$property_name` of the other receivers also gets $written_type (the type the property may have after the write),
     * or, for null (anything may have been written), is forgotten.
     * A receiver whose classes cannot be those of the written object (unrelated classes, a final class) is left as it is.
     */
    public function widenPropertyOverridesOfOtherReceiversInPlace(CodeBase $code_base, string $receiver, string $property_name, ?UnionType $written_type): void
    {
        $this->widenPropertyOverridesOfReceiversInPlace($code_base, $this->getTypeOfReceiver($receiver), $receiver, $property_name, $written_type);
    }

    /**
     * A write to `->$property_name` of a receiver that is not tracked (`$list[0]->prop`, `$x->getA()->prop`: see PropertyWrites::getReceiverKey())
     * may write the object that a tracked receiver refers to. Modifies this context as widenPropertyOverridesOfOtherReceiversInPlace() does,
     * for each tracked receiver that may be an object of the type $receiver_type (any object if it is null: see mayBeSameObject()).
     * The caller checks hasPropertyOverrideOfAnyReceiver() first, before it computes the type of the receiver.
     */
    public function widenPropertyOverridesOfReceiversOfTypeInPlace(CodeBase $code_base, ?UnionType $receiver_type, string $property_name, ?UnionType $written_type): void
    {
        $this->widenPropertyOverridesOfReceiversInPlace($code_base, $receiver_type, null, $property_name, $written_type);
    }

    /**
     * As widenPropertyOverridesOfOtherReceiversInPlace(), for a receiver $receiver that may be an instance of several classes with the property:
     * each other receiver gets the types of the properties of the classes that it may be (see getTypeWrittenByCandidates()).
     * @param non-empty-list<array{0:UnionType,1:?UnionType}> $written_types_of_candidates each class with the property that $receiver
     *        may be an instance of (as a type), with the type of its property after the write (null if not known)
     */
    public function widenPropertyOverridesOfOtherReceiversPerClassInPlace(CodeBase $code_base, string $receiver, string $property_name, array $written_types_of_candidates): void
    {
        $this->widenPropertyOverridesOfReceiversInPlace($code_base, $this->getTypeOfReceiver($receiver), $receiver, $property_name, null, $written_types_of_candidates);
    }

    /**
     * As widenPropertyOverridesOfReceiversOfTypeInPlace(), for a receiver that is not tracked that may be an instance of several classes
     * with the property: each tracked receiver gets the types of the properties of the classes that it may be (see getTypeWrittenByCandidates()).
     * @param non-empty-list<array{0:UnionType,1:?UnionType}> $written_types_of_candidates each class with the property that the receiver
     *        may be an instance of (as a type), with the type of its property after the write (null if not known)
     */
    public function widenPropertyOverridesOfReceiversOfTypePerClassInPlace(CodeBase $code_base, ?UnionType $receiver_type, string $property_name, array $written_types_of_candidates): void
    {
        $this->widenPropertyOverridesOfReceiversInPlace($code_base, $receiver_type, null, $property_name, null, $written_types_of_candidates);
    }

    /**
     * Returns true if a type is inferred in this scope for the property $property_name of a receiver (`$this`, a variable,
     * or a property that is a receiver: see PropertyWrites::getReceiverKey()): see widenPropertyOverridesOfReceiversOfTypeInPlace()
     */
    public function hasPropertyOverrideOfAnyReceiver(string $property_name): bool
    {
        // (Without building the combined map of a branch. A variable of a parent scope that the branch replaced is checked too:
        // then the caller finds nothing to widen)
        foreach ($this->scope->getVariableMapsInnermostFirst() as $variable_map) {
            foreach ($variable_map as $variable_name => $variable) {
                $variable_name = (string)$variable_name;
                if ($variable_name !== self::VAR_NAME_THIS_PROPERTIES
                    && !(\str_starts_with($variable_name, "phan\0\$") && \str_ends_with($variable_name, '->properties'))) {
                    continue;
                }
                foreach ($variable->getUnionType()->getTypeSet() as $type) {
                    if ($type instanceof ArrayShapeType && \array_key_exists($property_name, $type->getFieldTypes())) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * @param ?UnionType $receiver_type the type of the written receiver (null if not known)
     * @param ?string $except_receiver the written receiver if it is tracked: what is inferred for it is set by the caller
     * @param ?non-empty-list<array{0:UnionType,1:?UnionType}> $written_types_of_candidates for a written receiver that may be an instance
     *        of several classes with the property: used instead of $written_type (see getTypeWrittenByCandidates())
     * @see widenPropertyOverridesOfOtherReceiversInPlace()
     */
    private function widenPropertyOverridesOfReceiversInPlace(CodeBase $code_base, ?UnionType $receiver_type, ?string $except_receiver, string $property_name, ?UnionType $written_type, ?array $written_types_of_candidates = null): void
    {
        foreach ($this->scope->getVariableMap() as $variable_name => $_) {
            $variable_name = (string)$variable_name;
            if ($variable_name === self::VAR_NAME_THIS_PROPERTIES) {
                $other = 'this';
            } elseif (\str_starts_with($variable_name, "phan\0\$") && \str_ends_with($variable_name, '->properties')) {
                $other = \substr($variable_name, 6, -\strlen('->properties'));
            } else {
                continue;
            }
            if ($other === $except_receiver) {
                continue;
            }
            $type_of_other = $this->getTypeOfReceiver($other);
            if ($receiver_type !== null && !self::mayBeSameObject($code_base, $receiver_type, $type_of_other)) {
                continue;
            }
            // (What is inferred for the properties of `$other->a` may have been forgotten in this loop, after `$other` was widened)
            $variable = $this->scope->getVariableByName($variable_name);
            $type = $variable->getUnionType();
            $new_type = $type->withoutArrayShapeField($property_name);
            if ($new_type === $type || $new_type->isIdenticalTo($type)) {
                // Nothing is inferred about this property of $other
                continue;
            }
            $written_type_of_other = $written_types_of_candidates !== null
                ? self::getTypeWrittenByCandidates($code_base, $written_types_of_candidates, $type_of_other)
                : $written_type;
            if ($written_type_of_other !== null) {
                $old_type = $other === 'this' ? $this->getThisPropertyIfOverridden($property_name) : $this->getVariablePropertyIfOverridden($other, $property_name);
                if ($old_type !== null) {
                    $this->setPropertyTypeInPlace($other, $property_name, $old_type->withUnionType($written_type_of_other)->asNormalizedTypes());
                    continue;
                }
            }
            $variable = clone($variable);
            $variable->setUnionType($new_type->isEmpty() ? ArrayShapeType::fromFieldTypes([], false)->asPHPDocUnionType() : $new_type);
            $this->addScopeVariable($variable);
            $this->forgetPropertyOverridesOfReceiverInPlace($other . '->' . $property_name);
        }
    }

    /**
     * The type of the receiver $receiver (see PropertyWrites::getReceiverKey()): the type of the variable,
     * or the type inferred for the property that is the receiver (`this->a`, `x->a`, the key of a static property). Null if not known.
     */
    private function getTypeOfReceiver(string $receiver): ?UnionType
    {
        $variable = $this->scope->getVariableByNameOrNull($receiver);
        if ($variable) {
            return $variable->getUnionType();
        }
        $pos = \strrpos($receiver, '->');
        if ($pos === false) {
            // (The key of a static property has no `->`)
            $is_possibly_undefined = false;
            $type = $this->getStaticPropertyIfOverridden($receiver, $is_possibly_undefined);
            return $is_possibly_undefined ? null : $type;
        }
        $name = \substr($receiver, $pos + 2);
        $parent = \substr($receiver, 0, $pos);
        return $parent === 'this' ? $this->getThisPropertyIfOverridden($name) : $this->getVariablePropertyIfOverridden($parent, $name);
    }

    /**
     * The type that a write through a receiver that may be an instance of several classes with the property gives to that property
     * of another receiver whose type is $type_of_other (that may be the written object): the union of the types after the write
     * of the classes that it may be (the other classes do not contribute). Null (what was inferred is forgotten) if that is not known
     * for one of them, or if it may be none of them (the written object may still be its object as an instance of another type
     * of the written receiver, such as an interface without the property).
     * @param non-empty-list<array{0:UnionType,1:?UnionType}> $written_types_of_candidates
     */
    private static function getTypeWrittenByCandidates(CodeBase $code_base, array $written_types_of_candidates, ?UnionType $type_of_other): ?UnionType
    {
        /** @var ?UnionType $result */
        $result = null;
        foreach ($written_types_of_candidates as [$class_type, $written_type]) {
            if (!self::mayBeSameObject($code_base, $class_type, $type_of_other)) {
                continue;
            }
            if ($written_type === null) {
                return null;
            }
            $result = $result !== null ? $result->withUnionType($written_type) : $written_type;
        }
        return $result;
    }

    /**
     * Returns false if no object can have a type of $a and a type of $b: each pair of their classes is unrelated
     * (neither is a subtype of the other) and either both are classes or one is a final class or an enum.
     * When in doubt (a type that is not a known class, an interface that a subclass may implement), returns true:
     * the other receiver is widened, which can only make its type less precise, not stale.
     */
    private static function mayBeSameObject(CodeBase $code_base, UnionType $a, ?UnionType $b): bool
    {
        if ($b === null) {
            return true;
        }
        $classes_a = self::getClassesOfObjectType($code_base, $a);
        $classes_b = self::getClassesOfObjectType($code_base, $b);
        if ($classes_a === null || $classes_b === null) {
            return true;
        }
        foreach ($classes_a as $class_a) {
            foreach ($classes_b as $class_b) {
                // (Compared without template arguments: `CBox<Child>` and `CBox<Base>` may be the same object)
                $type_a = $class_a->getFQSEN()->asType();
                $type_b = $class_b->getFQSEN()->asType();
                if ($class_a === $class_b || $type_a->asExpandedTypes($code_base)->hasType($type_b) || $type_b->asExpandedTypes($code_base)->hasType($type_a)) {
                    return true;
                }
                $is_class_a = !$class_a->isInterface() && !$class_a->isTrait();
                $is_class_b = !$class_b->isInterface() && !$class_b->isTrait();
                $is_final_a = $is_class_a && ($class_a->isFinal() || $class_a->isEnum());
                $is_final_b = $is_class_b && ($class_b->isFinal() || $class_b->isEnum());
                if (!(($is_class_a && $is_class_b) || $is_final_a || $is_final_b)) {
                    // e.g. an interface and a class that is not final: a subclass may implement it
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @return ?list<Clazz> the classes of the object types (not null), or null if a type is not a known class
     */
    private static function getClassesOfObjectType(CodeBase $code_base, UnionType $union_type): ?array
    {
        $result = [];
        foreach ($union_type->getTypeSet() as $type) {
            if ($type->isNullable() && $type instanceof \Phan\Language\Type\NullType) {
                continue;
            }
            if (!$type->isObjectWithKnownFQSEN()) {
                return null;
            }
            $fqsen = FullyQualifiedClassName::fromType($type);
            if (!$code_base->hasClassWithFQSEN($fqsen)) {
                return null;
            }
            $result[] = $code_base->getClassByFQSEN($fqsen);
        }
        return $result ?: null;
    }

    /**
     * @param list<string> $property_names
     * @return Context this context without what was inferred about these properties of the variable
     */
    public function withoutVariablePropertyOverrides(string $variable_name, array $property_names): Context
    {
        $override_var_name = "phan\0\$" . $variable_name . "->properties";
        if (!$property_names || !$this->scope->hasVariableWithName($override_var_name)) {
            return $this;
        }
        // (The variable is replaced in this scope, and not removed: it can be a variable of a parent scope of a branch)
        $variable = clone($this->scope->getVariableByName($override_var_name));
        $type = $variable->getUnionType();
        foreach ($property_names as $property_name) {
            $type = $type->withoutArrayShapeField($property_name);
        }
        $variable->setUnionType($type);
        $context = $this->withScopeVariable($variable);
        foreach ($property_names as $property_name) {
            $context->forgetPropertyOverridesOfReceiverInPlace($variable_name . '->' . $property_name);
        }
        return $context;
    }

    /**
     * Get the type of a variable's property if it was overridden in this context (e.g., narrowed in a conditional)
     *
     * @param string $variable_name the name of the variable (e.g., 'param')
     * @param string $property_name the name of the property (e.g., 'v')
     * @return ?UnionType the narrowed type, or null if not narrowed
     */
    public function getVariablePropertyIfOverridden(string $variable_name, string $property_name): ?UnionType
    {
        $override_var_name = "phan\0\$" . $variable_name . "->properties";
        if (!$this->scope->hasVariableWithName($override_var_name)) {
            return null;
        }
        $types = $this->scope->getVariableByName($override_var_name)->getUnionType();
        if ($types->isEmpty() || $types->isPossiblyUndefined()) {
            return null;
        }

        $result = null;
        foreach ($types->getTypeSet() as $type) {
            if (!$type instanceof ArrayShapeType) {
                return null;
            }
            $extra = $type->getFieldTypes()[$property_name] ?? null;
            if (!$extra || ($extra->isPossiblyUndefined() && !$extra->isDefinitelyUndefined())) {
                return null;
            }
            if ($result) {
                '@phan-var UnionType $result';
                $result = $result->withUnionType($extra);
            } else {
                $result = $extra;
            }
        }
        // (`?Conn` on one branch and `Conn` on another is `?Conn`, and the falsey values next to non-empty-mixed are mixed,
        // as in getThisPropertyIfOverridden(). The merge of the branches may have combined the fields of the two shapes into one)
        return $result ? $result->withoutNonNullableDuplicates()->withFalseyAndNonEmptyMixedAsMixed() : null;
    }

    /**
     * Set the type of a class constant in this context after narrowing (e.g., in a conditional)
     *
     * @param string $constant_name the name of the constant (e.g., 'CONST_NAME' or 'self::CONST_NAME')
     * @param UnionType $type the narrowed type
     */
    public function withClassConstantSetToType(string $constant_name, UnionType $type): Context
    {
        if ($this->scope->hasVariableWithName(self::VAR_NAME_CLASS_CONSTANTS)) {
            $variable = clone($this->scope->getVariableByName(self::VAR_NAME_CLASS_CONSTANTS));
            $old_type = $variable->getUnionType();
            $override_type = ArrayShapeType::fromFieldTypes([$constant_name => $type], false);
            $override_type = self::addArrayShapeTypes($override_type, $old_type->getTypeSet(), $old_type->isPossiblyUndefined());

            $variable->setUnionType($override_type->asPHPDocUnionType());
        } else {
            // There is nothing inferred about any constant type

            $override_type = ArrayShapeType::fromFieldTypes([$constant_name => $type], false);
            $variable = new Variable(
                $this,
                self::VAR_NAME_CLASS_CONSTANTS,
                $override_type->asPHPDocUnionType(),
                0
            );
        }
        return $this->withScopeVariable($variable);
    }

    /**
     * Get the overridden type of a class constant if it has been narrowed in this context
     *
     * @param string $name the name of the constant (e.g., 'CONST_NAME' or 'self::CONST_NAME')
     * @param bool $is_possibly_undefined set to true if the type is narrowed only on some of the branches that lead here
     * (on the others, the constant has its declared type)
     */
    public function getClassConstantIfOverridden(string $name, bool &$is_possibly_undefined = false): ?UnionType
    {
        if (!$this->scope->hasVariableWithName(self::VAR_NAME_CLASS_CONSTANTS)) {
            return null;
        }
        $types = $this->scope->getVariableByName(self::VAR_NAME_CLASS_CONSTANTS)->getUnionType();
        $is_possibly_undefined = $types->isPossiblyUndefined();
        if ($types->isEmpty()) {
            return null;
        }

        $result = null;
        foreach ($types->getTypeSet() as $type) {
            if (!$type instanceof ArrayShapeType) {
                return null;
            }
            $extra = $type->getFieldTypes()[$name] ?? null;
            if (!$extra || ($extra->isPossiblyUndefined() && !$extra->isDefinitelyUndefined())) {
                return null;
            }
            if ($result) {
                '@phan-var UnionType $result';
                $result = $result->withUnionType($extra);
            } else {
                $result = $extra;
            }
        }
        return $result;
    }

    /**
     * Analyzes the side effects of setting the type of a static property to $type
     *
     * @param string $property_name the name of the static property (without the $)
     * @param UnionType $type the narrowed type
     */
    public function withStaticPropertySetToTypeByName(string $property_name, UnionType $type): Context
    {
        if ($this->scope->hasVariableWithName(self::VAR_NAME_STATIC_PROPERTIES)) {
            $variable = clone($this->scope->getVariableByName(self::VAR_NAME_STATIC_PROPERTIES));
            $old_type = $variable->getUnionType();
            $override_type = ArrayShapeType::fromFieldTypes([$property_name => $type], false);
            $override_type = self::addArrayShapeTypes($override_type, $old_type->getTypeSet(), $old_type->isPossiblyUndefined());

            $variable->setUnionType($override_type->asPHPDocUnionType());
        } else {
            // There is nothing inferred about any static property type

            $override_type = ArrayShapeType::fromFieldTypes([$property_name => $type], false);
            $variable = new Variable(
                $this,
                self::VAR_NAME_STATIC_PROPERTIES,
                $override_type->asPHPDocUnionType(),
                0
            );
        }
        $context = $this->withScopeVariable($variable);
        $context->forgetPropertyOverridesOfReceiverInPlace($property_name);
        return $context;
    }

    /**
     * Get the overridden type of a static property if it has been narrowed in this context
     *
     * @param string $name the name of the static property (without the $)
     */
    public function getStaticPropertyIfOverridden(string $name, bool &$is_possibly_undefined = false): ?UnionType
    {
        if (!$this->scope->hasVariableWithName(self::VAR_NAME_STATIC_PROPERTIES)) {
            return null;
        }
        $types = $this->scope->getVariableByName(self::VAR_NAME_STATIC_PROPERTIES)->getUnionType();
        $is_possibly_undefined = $types->isPossiblyUndefined();
        if ($types->isEmpty()) {
            return null;
        }

        $result = null;
        foreach ($types->getTypeSet() as $type) {
            if (!$type instanceof ArrayShapeType) {
                return null;
            }
            $extra = $type->getFieldTypes()[$name] ?? null;
            if (!$extra || ($extra->isPossiblyUndefined() && !$extra->isDefinitelyUndefined())) {
                return null;
            }
            if ($result) {
                '@phan-var UnionType $result';
                $result = $result->withUnionType($extra);
            } else {
                $result = $extra;
            }
        }
        // (The falsey values next to non-empty-mixed are mixed, as in getThisPropertyIfOverridden())
        return $result?->withFalseyAndNonEmptyMixedAsMixed();
    }

    /**
     * @return list<string> the names of the static properties (without the $) that may have a narrowed type in this context
     * (getStaticPropertyIfOverridden returns the type, or null if a type is only inferred in some of the branches)
     */
    public function getStaticPropertyOverrideNames(): array
    {
        if (!$this->scope->hasVariableWithName(self::VAR_NAME_STATIC_PROPERTIES)) {
            return [];
        }
        $names = [];
        foreach ($this->scope->getVariableByName(self::VAR_NAME_STATIC_PROPERTIES)->getUnionType()->getTypeSet() as $type) {
            if ($type instanceof ArrayShapeType) {
                foreach ($type->getFieldTypes() as $name => $_) {
                    $names[(string)$name] = (string)$name;
                }
            }
        }
        return \array_values($names);
    }

    /**
     * Forgets, modifying this context, the types inferred for the static properties with these keys (all of them for null).
     * @param list<string>|null $keys
     */
    public function forgetStaticPropertyOverridesInPlace(?array $keys = null): void
    {
        if (!$this->scope->hasVariableWithName(self::VAR_NAME_STATIC_PROPERTIES)) {
            return;
        }
        $variable = clone($this->scope->getVariableByName(self::VAR_NAME_STATIC_PROPERTIES));
        $keys_of_receivers = $keys ?? $this->getStaticPropertyOverrideNames();
        if ($keys === null) {
            $type = ArrayShapeType::fromFieldTypes([], false)->asPHPDocUnionType();
        } else {
            $type = $variable->getUnionType();
            foreach ($keys as $key) {
                $type = $type->withoutArrayShapeField($key);
            }
        }
        $variable->setUnionType($type);
        $this->addScopeVariable($variable);
        foreach ($keys_of_receivers as $key) {
            $this->forgetPropertyOverridesOfReceiverInPlace($key);
        }
    }

    /**
     * Returns a clone of this context without overrides for the provided static property names.
     * If no property names are provided, removes all static property overrides.
     *
     * @param list<string>|null $property_names
     */
    public function withoutStaticPropertyOverrides(?array $property_names = null): Context
    {
        if (!$this->scope->hasVariableWithName(self::VAR_NAME_STATIC_PROPERTIES)) {
            return $this;
        }
        if ($property_names !== null && !$property_names) {
            return $this;
        }
        // (The variable is replaced, and not removed: in a branch, removing it would expose the types inferred in the parent scope)
        $variable = clone($this->scope->getVariableByName(self::VAR_NAME_STATIC_PROPERTIES));
        $keys_of_receivers = $property_names ?? $this->getStaticPropertyOverrideNames();
        if ($property_names === null) {
            $type = ArrayShapeType::fromFieldTypes([], false)->asPHPDocUnionType();
        } else {
            $type = $variable->getUnionType();
            foreach ($property_names as $property_name) {
                $type = $type->withoutArrayShapeField($property_name);
            }
            if ($type->isEmpty()) {
                $type = ArrayShapeType::fromFieldTypes([], false)->asPHPDocUnionType();
            }
        }

        $variable->setUnionType($type);
        $new_scope = clone($this->scope);
        $new_scope->addVariable($variable);
        $context = $this->withScope($new_scope);
        foreach ($keys_of_receivers as $key) {
            $context->forgetPropertyOverridesOfReceiverInPlace($key);
        }
        return $context;
    }
}

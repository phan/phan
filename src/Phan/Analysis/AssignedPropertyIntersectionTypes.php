<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\Node;
use Phan\AST\ContextNode;
use Phan\AST\Parser;
use Phan\AST\UnionTypeVisitor;
use Phan\CodeBase;
use Phan\Config;
use Phan\Exception\CodeBaseException;
use Phan\Exception\IssueException;
use Phan\Exception\NodeException;
use Phan\Exception\RecursionDepthException;
use Phan\Issue;
use Phan\Language\Context;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\Method;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\Type\IntersectionType;
use Phan\Library\FileCache;
use Phan\Output\Collector\NullCollector;
use Phan\Phan;
use Throwable;

/**
 * Finds a method for `$this->prop->method()` when the declared type of the property lacks the method,
 * but the class assigns the property a value of an intersection type with the declared class and a type that has it,
 * e.g. `$this->foo = $this->createMock(Foo::class)` (`MockObject&Foo`) in setUp() for a property declared as `Foo`.
 *
 * This is only done when the method is not found (the declared type of the property is not changed by assignments).
 * The methods declared in the class and in its parent classes up to the class declaring the property are scanned:
 * from the AST of the class while it is analyzed, or else from the nodes of the methods
 * (quick mode does not keep the nodes of methods: the file of the class is parsed again).
 * Only values without variables other than `$this` (or a local variable assigned once before from such a value),
 * whose calls all have declared return types and whose property reads in arguments have declared types, are used,
 * so the result does not depend on the order of analysis.
 */
final class AssignedPropertyIntersectionTypes
{
    /** @var array<string,array<string,list<IntersectionType>>> by class FQSEN, the intersection types assigned to `$this->prop` by its methods, by property name */
    private static $cache = [];

    /** @var array<string,Node> by class FQSEN, the AST_CLASS node of each class whose declaration is being analyzed */
    private static $class_nodes = [];

    /**
     * Records the node of a class declaration while it is analyzed (or forgets it with null)
     */
    public static function setClassNodeBeingAnalyzed(FullyQualifiedClassName $class_fqsen, ?Node $node): void
    {
        if ($node) {
            self::$class_nodes[$class_fqsen->__toString()] = $node;
        } else {
            unset(self::$class_nodes[$class_fqsen->__toString()]);
        }
    }

    /**
     * Forgets what was found (for the daemon and the language server, when files changed)
     */
    public static function reset(): void
    {
        self::$cache = [];
    }

    /**
     * @return ?Node the AST_CLASS node of $class while its declaration is analyzed (see setClassNodeBeingAnalyzed())
     */
    public static function getClassNodeBeingAnalyzed(Clazz $class): ?Node
    {
        return self::$class_nodes[$class->getFQSEN()->__toString()] ?? null;
    }

    /**
     * @param Node $node a call of an instance method
     * @param FullyQualifiedClassName $class_fqsen the class of the receiver that lacks the method
     * @return ?Method the method of a type intersected with $class_fqsen in a value that the class assigns to the property of the receiver `$this->prop`
     */
    public static function findMethod(CodeBase $code_base, Context $context, Node $node, FullyQualifiedClassName $class_fqsen, string $method_name): ?Method
    {
        $receiver = $node->children['expr'] ?? null;
        if (!$receiver instanceof Node || $receiver->kind !== ast\AST_PROP || !self::isThis($receiver->children['expr'])) {
            return null;
        }
        $property_name = $receiver->children['prop'];
        if (!\is_string($property_name) || !$context->isInClassScope() || self::isAssignedInFunctionInScope($code_base, $context, $property_name)) {
            return null;
        }
        $class = $context->getClassInScope($code_base);
        if (!$class->hasPropertyWithName($code_base, $property_name)) {
            return null;
        }
        $property = $class->getPropertyByName($code_base, $property_name);
        if ($property->isStatic() || $property->getUnionType()->isEmpty()) {
            return null;
        }
        // The methods of the classes from the class in scope to the class declaring the property assign it (not a private property of a parent class)
        $assigned_types = self::getAssignedTypes($code_base, $class)[$property_name] ?? [];
        $defining_fqsen = $property->getDefiningClassFQSEN();
        for ($ancestor = $class, $depth = 0; !$property->isPrivate() && $ancestor->getFQSEN() !== $defining_fqsen && $ancestor->hasParentType() && $depth < 20; $depth++) {
            if (!$code_base->hasClassWithFQSEN($ancestor->getParentClassFQSEN())) {
                break;
            }
            $ancestor = $code_base->getClassByFQSEN($ancestor->getParentClassFQSEN());
            \array_push($assigned_types, ...self::getAssignedTypes($code_base, $ancestor)[$property_name] ?? []);
        }
        foreach ($assigned_types as $type) {
            $part_fqsens = [];
            foreach ($type->getTypeParts() as $part) {
                if ($part->isObjectWithKnownFQSEN()) {
                    // (the class of `Box<int>` is Box)
                    $part_fqsens[] = FullyQualifiedClassName::fromType($part);
                }
            }
            if (!\in_array($class_fqsen, $part_fqsens, true)) {
                continue;
            }
            foreach ($part_fqsens as $part_fqsen) {
                if ($part_fqsen !== $class_fqsen && $code_base->hasClassWithFQSEN($part_fqsen)) {
                    $part_class = $code_base->getClassByFQSEN($part_fqsen);
                    if ($part_class->hasMethodWithName($code_base, $method_name, true)) {
                        return $part_class->getMethodByName($code_base, $method_name);
                    }
                }
            }
        }
        return null;
    }

    /**
     * Whether the type of `$this->$property_name` may be inferred from an assignment in the function in scope (e.g. `$this->foo = new Foo()`):
     * then that type is used. A type that is only narrowed (`if ($this->foo instanceof Foo)`) is the declared type.
     */
    private static function isAssignedInFunctionInScope(CodeBase $code_base, Context $context, string $property_name): bool
    {
        if (!\in_array($property_name, $context->getThisPropertyOverrideNames(), true)) {
            return false;
        }
        if (!$context->isInFunctionLikeScope()) {
            return true;
        }
        $function = $context->getFunctionLikeInScope($code_base);
        $function_node = $function->getNode() ?? FallbackMethodTypesVisitor::getNodeBeingAnalyzed($function);
        return !$function_node instanceof Node || self::findAssignedValues($function_node, $property_name, false);
    }

    /**
     * @return array<string,list<IntersectionType>> the intersection types of the values of `$this->prop = <call>`
     * in the methods declared in $class, by property name
     */
    private static function getAssignedTypes(CodeBase $code_base, Clazz $class): array
    {
        $key = $class->getFQSEN()->__toString();
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        // The methods declared in the class: from the node of the class while it is analyzed, or else from the nodes of the methods.
        // Quick mode does not keep the nodes of methods: the file of a class that is not being analyzed (e.g. a parent class) is parsed again.
        $class_node = self::$class_nodes[$key] ?? (Config::get_quick_mode() ? self::parseClassNode($code_base, $class) : null);
        if (!$class_node && Config::get_quick_mode()) {
            return self::$cache[$key] = [];
        }
        $method_nodes = [];
        foreach ($class_node?->children['stmts']?->children ?? [] as $stmt) {
            if ($stmt instanceof Node && $stmt->kind === ast\AST_METHOD) {
                $method_nodes[(string)$stmt->children['name']] = $stmt;
            }
        }
        if (!$class_node) {
            // The entries, not getMethodMap(): that would create the copies of all of the lazily inherited methods of the class.
            foreach ($class->getMethodEntryMap($code_base) as $method) {
                if ($method instanceof Method && $method->getDefiningClassFQSEN() === $class->getFQSEN() && ($method_node = $method->getNode())) {
                    $method_nodes[$method->getName()] = $method_node;
                }
            }
        }
        self::$cache[$key] = [];  // for a recursive lookup while the values are inferred
        $types = [];
        $collector = Phan::getIssueCollector();
        // The values are inferred outside of the analysis of their methods: those report their own issues.
        Phan::setIssueCollector(new NullCollector());
        try {
            foreach ($method_nodes as $name => $method_node) {
                $stmts = $method_node->children['stmts'];
                if (!$stmts instanceof Node || ($method_node->flags & ast\flags\MODIFIER_STATIC) || !$class->hasMethodWithName($code_base, $name, true)) {
                    continue;
                }
                $method_context = null;
                foreach (self::findAssignedValues($stmts, null, true) as [$property_name, $value]) {
                    if ($value->kind === ast\AST_VAR) {
                        // `$mock = $this->createMock(Foo::class); ... $this->foo = $mock;`: the value of the only assignment to the variable,
                        // a statement before the one with the read in the same list (other uses than as the object of a method call or property access may change it)
                        $uses = [];
                        $variable_name = (string)$value->children['name'];
                        foreach ($method_node->children['params']->children ?? [] as $param) {
                            if ($param instanceof Node && $param->children['name'] === $variable_name) {
                                // A parameter is not a local variable of the method (e.g. two parameters by reference may be the same variable)
                                continue 2;
                            }
                        }
                        self::collectVariableUses($stmts, $variable_name, $uses);
                        if (\count($uses) !== 2 || $uses[1] !== $value || !($value = self::findValueBefore($stmts, $uses[0], $value))) {
                            continue;
                        }
                    }
                    $method_context ??= self::createContextWithThis($code_base, $class->getMethodByName($code_base, $name));
                    try {
                        if (!self::usesDeclaredTypes($code_base, $method_context, $value)) {
                            continue;
                        }
                        $union_type = UnionTypeVisitor::unionTypeFromNode($code_base, $method_context, $value, false);
                    } catch (IssueException | RecursionDepthException | CodeBaseException | NodeException) {
                        continue;
                    }
                    foreach ($union_type->getTypeSet() as $type) {
                        if ($type instanceof IntersectionType && !\in_array($type, $types[$property_name] ?? [], true)) {
                            $types[$property_name][] = $type;
                        }
                    }
                }
            }
        } finally {
            Phan::setIssueCollector($collector);
        }
        return self::$cache[$key] = $types;
    }

    /**
     * @param ?string $only_property_name if set, only the assignments to that property are returned
     * @param bool $only_calls whether only values that are calls without variables other than `$this` (or local variables) are returned
     * @return list<array{0:string,1:Node}> the property names and values of `$this->prop = <value>` in $node
     */
    private static function findAssignedValues(Node $node, ?string $only_property_name, bool $only_calls): array
    {
        $values = [];
        foreach ($node->children as $child) {
            if (!$child instanceof Node || $child->kind === ast\AST_CLASS) {
                continue;
            }
            if ($child->kind === ast\AST_ASSIGN) {
                $var = $child->children['var'];
                $value = $child->children['expr'];
                if ($var instanceof Node && $var->kind === ast\AST_PROP && \is_string($var->children['prop']) && self::isThis($var->children['expr'])
                    && ($only_property_name === null || $var->children['prop'] === $only_property_name)
                    && $value instanceof Node
                    && (!$only_calls || self::isCallUsingOnlyThis($value) || ($value->kind === ast\AST_VAR && \is_string($value->children['name']) && $value->children['name'] !== 'this'))) {
                    $values[] = [$var->children['prop'], $value];
                }
            }
            \array_push($values, ...self::findAssignedValues($child, $only_property_name, $only_calls));
        }
        return $values;
    }

    private static function isCallUsingOnlyThis(Node|string|int|float|null $node): bool
    {
        return $node instanceof Node && \in_array($node->kind, [ast\AST_METHOD_CALL, ast\AST_STATIC_CALL, ast\AST_CALL], true) && self::usesOnlyThis($node, false);
    }

    /**
     * Whether $node reads no variables other than `$this` and no properties other than `$this->prop` in arguments, and declares no functions or classes
     * (the value is inferred outside of its method: a variable would not have its type there. usesDeclaredTypes() checks that the properties have declared types)
     */
    private static function usesOnlyThis(Node $node, bool $in_args): bool
    {
        switch ($node->kind) {
            case ast\AST_VAR:
                return $node->children['name'] === 'this';
            case ast\AST_PROP:
                return $in_args && self::isThis($node->children['expr']) && \is_string($node->children['prop']);
            case ast\AST_NULLSAFE_PROP:
            case ast\AST_NULLSAFE_METHOD_CALL:
            case ast\AST_STATIC_PROP:
            case ast\AST_CLOSURE:
            case ast\AST_ARROW_FUNC:
            case ast\AST_CLASS:
                return false;
        }
        $in_args = $in_args || $node->kind === ast\AST_ARG_LIST;
        foreach ($node->children as $child) {
            if ($child instanceof Node && !self::usesOnlyThis($child, $in_args)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<Node> $uses the uses of $name in $node (not in closures, except variables they use by reference), in the order of the code
     */
    private static function collectVariableUses(Node $node, string $name, array &$uses): void
    {
        foreach ($node->children as $key => $child) {
            if (!$child instanceof Node) {
                continue;
            }
            switch ($child->kind) {
                case ast\AST_VAR:
                    // (`$$var` may be any variable)
                    if (!\is_string($child->children['name'])
                        || ($child->children['name'] === $name && !($key === 'expr' && \in_array($node->kind, [ast\AST_METHOD_CALL, ast\AST_PROP, ast\AST_NULLSAFE_METHOD_CALL, ast\AST_NULLSAFE_PROP], true)))) {
                        $uses[] = $child;
                    }
                    continue 2;
                case ast\AST_CLOSURE:
                    foreach ($child->children['uses']->children ?? [] as $use) {
                        if ($use instanceof Node && ($use->flags & ast\flags\CLOSURE_USE_REF) && $use->children['name'] === $name) {
                            $uses[] = $use;
                        }
                    }
                    continue 2;
                case ast\AST_ARROW_FUNC:
                case ast\AST_CLASS:
                case ast\AST_FUNC_DECL:
                    // Their own scope
                    continue 2;
                case ast\AST_INCLUDE_OR_EVAL:
                    $uses[] = $child;
                    break;
                case ast\AST_CALL:
                    $function_name = $child->children['expr']->children['name'] ?? null;
                    if (\is_string($function_name) && \strcasecmp(\ltrim($function_name, '\\'), 'extract') === 0) {
                        $uses[] = $child;
                    }
                    break;
            }
            self::collectVariableUses($child, $name, $uses);
        }
    }

    /**
     * @return ?Node the value of the statement `$var = <call>` in a statement list in $node, if a later statement in that list contains $read
     */
    private static function findValueBefore(Node $node, Node $var, Node $read): ?Node
    {
        $assign = null;
        foreach ($node->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($assign) {
                if (self::contains($child, $read)) {
                    return self::isCallUsingOnlyThis($assign->children['expr']) ? $assign->children['expr'] : null;
                }
            } elseif ($node->kind === ast\AST_STMT_LIST && $child->kind === ast\AST_ASSIGN && $child->children['var'] === $var) {
                $assign = $child;
            } elseif ($value = self::findValueBefore($child, $var, $read)) {
                return $value;
            }
        }
        return null;
    }

    private static function contains(Node $node, Node $descendant): bool
    {
        if ($node === $descendant) {
            return true;
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node && self::contains($child, $descendant)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The node of the declaration of $class in its file, parsed again (for quick mode, which does not keep the nodes of methods:
     * also see PostOrderAnalysisVisitor::getThisPropertyWritesOfBodyInQuickMode()). Null if the file can't be read or parsed.
     */
    public static function parseClassNode(CodeBase $code_base, Clazz $class): ?Node
    {
        $class_context = $class->getContext();
        $root = self::parseFile($code_base, $class_context->getFile());
        return $root ? self::findClassNode($root, $class->getDeclId(), $class_context->getLineNumberStart()) : null;
    }

    /**
     * The node of the file $file_path, parsed again (for quick mode, which does not keep the nodes of functions). Null if it can't be read or parsed,
     * or if its contents do not match the regular expression $pattern (it is then not parsed).
     */
    public static function parseFile(CodeBase $code_base, string $file_path, ?string $pattern = null): ?Node
    {
        $old_is_discarding_issues = Issue::$is_discarding_issues;
        // Whatever is wrong with this file is reported when it is analyzed.
        Issue::$is_discarding_issues = true;
        try {
            $contents = FileCache::getOrReadEntry(Config::projectPath($file_path))->getContents();
            if ($pattern !== null && \preg_match($pattern, $contents) === 0) {
                return null;
            }
            return Parser::parseCode($code_base, (new Context())->withFile($file_path), null, $file_path, $contents, true);
        } catch (Throwable) {
            return null;
        } finally {
            Issue::$is_discarding_issues = $old_is_discarding_issues;
        }
    }

    /**
     * @return ?Node the node of the class declared at that line with that declaration id, as PreOrderAnalysisVisitor::visitClass() finds the class of a node.
     * (Not by name: an anonymous class has none, and classes with the same name can be declared on one line in different namespaces)
     */
    private static function findClassNode(Node $node, int $decl_id, int $lineno): ?Node
    {
        foreach ($node->children as $child) {
            if ($child instanceof Node) {
                if ($child->kind === ast\AST_CLASS && $child->lineno === $lineno && (int)$child->children['__declId'] === $decl_id) {
                    return $child;
                }
                if ($found = self::findClassNode($child, $decl_id, $lineno)) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * Whether each call in $node is of functions or methods with declared return types
     * (a type inferred from the body of a function depends on whether the body was analyzed yet),
     * and each `$this->prop` read has a declared type (which assignments do not change)
     * @throws IssueException|CodeBaseException|NodeException if a callee can't be found
     */
    private static function usesDeclaredTypes(CodeBase $code_base, Context $context, Node $node): bool
    {
        if ($node->kind === ast\AST_PROP) {
            $class = $context->getClassInScope($code_base);
            $property_name = $node->children['prop'];
            if (Config::get_track_all_inferred_types() || !\is_string($property_name) || !$class->hasPropertyWithName($code_base, $property_name)
                || $class->getPropertyByName($code_base, $property_name)->getPHPDocUnionType()->isEmpty()) {
                return false;
            }
        } elseif ($node->kind === ast\AST_METHOD_CALL || $node->kind === ast\AST_STATIC_CALL) {
            $method_name = $node->children['method'];
            if (!\is_string($method_name)) {
                return false;
            }
            // (Each of the methods that the call may be of, for a receiver with more than one class)
            foreach ((new ContextNode($code_base, $context, $node))->getMethodList($method_name, $node->kind === ast\AST_STATIC_CALL, true) as $method) {
                if ($method->isReturnTypeUndefined()) {
                    return false;
                }
            }
        } elseif ($node->kind === ast\AST_CALL) {
            foreach ((new ContextNode($code_base, $context, $node->children['expr']))->getFunctionFromNode() as $function) {
                if ($function->isReturnTypeUndefined()) {
                    return false;
                }
            }
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node && !self::usesDeclaredTypes($code_base, $context, $child)) {
                return false;
            }
        }
        return true;
    }

    private static function isThis(Node|string|int|float|null $node): bool
    {
        return $node instanceof Node && $node->kind === ast\AST_VAR && $node->children['name'] === 'this';
    }

    /** A context in $method with only `$this` in its scope (as PreOrderAnalysisVisitor::visitMethod() adds it) */
    private static function createContextWithThis(CodeBase $code_base, Method $method): Context
    {
        $method->ensureScopeInitialized($code_base);
        $scope = clone $method->getInternalScope();
        $context = $method->getContext()->withScope($scope);
        if (!$scope->hasVariableWithName('this')) {
            $class_scope = $method->getClass($code_base)->getInternalScope();
            if ($class_scope->hasVariableWithName('this')) {
                $context->addScopeVariable($class_scope->getVariableByName('this'));
            }
        }
        return $context;
    }
}

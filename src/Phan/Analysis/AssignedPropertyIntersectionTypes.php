<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\Node;
use Phan\AST\ContextNode;
use Phan\AST\UnionTypeVisitor;
use Phan\CodeBase;
use Phan\Config;
use Phan\Exception\CodeBaseException;
use Phan\Exception\IssueException;
use Phan\Exception\NodeException;
use Phan\Exception\RecursionDepthException;
use Phan\Language\Context;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\Method;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\Type\IntersectionType;
use Phan\Output\Collector\NullCollector;
use Phan\Phan;

/**
 * Finds a method for `$this->prop->method()` when the declared type of the property lacks the method,
 * but the class assigns the property a value of an intersection type with the declared class and a type that has it,
 * e.g. `$this->foo = $this->createMock(Foo::class)` (`MockObject&Foo`) in setUp() for a property declared as `Foo`.
 *
 * This is only done when the method is not found (the declared type of the property is not changed by assignments).
 * Only the methods declared in the class are scanned: from the AST of the class while it is analyzed
 * (quick mode does not keep the nodes of methods), or else from the nodes of the methods.
 * Only values without variables other than `$this` whose calls all have declared return types are used,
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
        foreach (self::getAssignedTypes($code_base, $class)[$property_name] ?? [] as $type) {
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
        // In quick mode, neither may be available (e.g. for a method analyzed from elsewhere): nothing is cached then,
        // so that a later lookup with the node of the class does not use an incomplete result.
        $class_node = self::$class_nodes[$key] ?? null;
        if (!$class_node && Config::get_quick_mode()) {
            return [];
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
                    $method_context ??= self::createContextWithThis($code_base, $class->getMethodByName($code_base, $name));
                    try {
                        if (!self::callsHaveDeclaredReturnTypes($code_base, $method_context, $value)) {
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
     * @param bool $only_calls whether only values that are calls without variables other than `$this` are returned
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
                    && (!$only_calls || (\in_array($value->kind, [ast\AST_METHOD_CALL, ast\AST_STATIC_CALL, ast\AST_CALL], true) && self::usesOnlyThis($value)))) {
                    $values[] = [$var->children['prop'], $value];
                }
            }
            \array_push($values, ...self::findAssignedValues($child, $only_property_name, $only_calls));
        }
        return $values;
    }

    /** Whether $node reads no variables other than `$this` and no properties, and declares no functions or classes */
    private static function usesOnlyThis(Node $node): bool
    {
        switch ($node->kind) {
            case ast\AST_VAR:
                return $node->children['name'] === 'this';
            case ast\AST_PROP:
            case ast\AST_NULLSAFE_PROP:
            case ast\AST_NULLSAFE_METHOD_CALL:
            case ast\AST_STATIC_PROP:
            case ast\AST_CLOSURE:
            case ast\AST_ARROW_FUNC:
            case ast\AST_CLASS:
                return false;
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node && !self::usesOnlyThis($child)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether each call in $node is of functions or methods with declared return types
     * (a type inferred from the body of a function depends on whether the body was analyzed yet)
     * @throws IssueException|CodeBaseException|NodeException if a callee can't be found
     */
    private static function callsHaveDeclaredReturnTypes(CodeBase $code_base, Context $context, Node $node): bool
    {
        if ($node->kind === ast\AST_METHOD_CALL || $node->kind === ast\AST_STATIC_CALL) {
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
            if ($child instanceof Node && !self::callsHaveDeclaredReturnTypes($code_base, $context, $child)) {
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

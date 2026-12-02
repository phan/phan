<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\Node;
use Exception;
use Phan\CodeBase;
use Phan\Language\Context;
use Phan\Language\Element\Flags;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Element\Method;
use Phan\Language\Element\Variable;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedFunctionName;
use Phan\Language\Scope;
use Phan\Language\Type;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\BoolType;
use Phan\Language\Type\FalseType;
use Phan\Language\Type\FloatType;
use Phan\Language\Type\IntRangeType;
use Phan\Language\Type\IntType;
use Phan\Language\Type\LiteralIntType;
use Phan\Language\Type\LiteralStringType;
use Phan\Language\Type\NegativeIntType;
use Phan\Language\Type\NonEmptyStringType;
use Phan\Language\Type\NonFalsyStringType;
use Phan\Language\Type\NonZeroIntType;
use Phan\Language\Type\NullType;
use Phan\Language\Type\ObjectType;
use Phan\Language\Type\PositiveIntType;
use Phan\Language\Type\StringType;
use Phan\Language\Type\TrueType;
use Phan\Language\UnionType;
use WeakMap;

/**
 * Tracks when a variable that is possibly undefined after an `if` statement is defined, in terms of the values of
 * the variables that the conditions of that statement tested:
 *
 *     if ($event === 'push') { $branch = ...; }
 *     if ($event === 'pull_request') { $branch = ...; $action = ...; }
 *     if (!in_array($event, ['push', 'pull_request'])) { return; }
 *     use($branch);                                   // $event is 'push' or 'pull_request': $branch is defined
 *     if ($event === 'pull_request') { use($action); } // $action is defined
 *
 * When an `if` statement is merged, each branch that leaves a variable undefined records the tests in the conditions that
 * lead to it (truthiness, `===`, `!==`, false `==` and false `in_array()` with literals). Where the variable is read and
 * each of those cases is impossible for the current types of the tested variables, it is not reported as possibly undeclared.
 *
 * Soundness: a test is only recorded for an effectively constant variable of the function (see getConstantVariables()):
 * a parameter passed by value that is never modified, or a local variable that is assigned once, by a statement of the
 * function body itself, before it is used. Since VariableWriteScanner sees every write of the function (including calls
 * that may take the variable by reference, references and `unset()`, and anything that can modify any variable), the
 * variable has the same value wherever a test of it is recorded or checked, and a test (a comparison with a literal) has the
 * same truth value at every point of the function. No invalidation is needed. A record says only "if the variable is
 * undefined, one of these cases holds": assignments make the variable defined and can't make it false, and merges
 * recompute or drop it (recordMerge()); a variable that the function may `unset()` has no records.
 */
final class CorrelatedDefinedness
{
    /** The variable was truthy */
    private const TRUTHY = 1;
    /** The variable was falsey */
    private const FALSEY = 2;
    /** The variable was identical to the value */
    private const IDENTICAL = 3;
    /** The variable was not identical to the value */
    private const NOT_IDENTICAL = 4;

    /** The maximum number of cases recorded for a variable */
    private const MAX_CASES = 8;
    /** The maximum number of tests in a case */
    private const MAX_TESTS = 12;

    /**
     * @var ?WeakMap<Variable,array{0:int,1:list<list<array{0:string,1:int,2:int|string|bool|null}>>}>
     * for a possibly undefined variable object, the cases in which it is undefined, and the state version of the object
     * when they were recorded. They are only valid for that state (see getCases()): a merge that modifies the object
     * in place (e.g. ContextMergeVisitor::mergeCatchContext()) makes them invalid, and a copy of the object doesn't have them.
     */
    private static $records = null;

    /** @var ?WeakMap<Node,array{constant:array<string,true>,unset:array<string,true>,none:bool}> see getFunctionInfo(), for each declaration node */
    private static $function_info = null;

    /** @var ?Context the context of the condition whose tests are collected (to resolve the names of called functions) */
    private static $scan_context = null;

    /** @var ?CodeBase */
    private static $scan_code_base = null;

    /**
     * Forgets what was cached about the declarations, and the records of variables.
     * Called before an analysis, since a daemon or language server that does not fork may have parsed other versions
     * of the files that declare the functions that a scanned function calls (whose reference parameters may have changed).
     */
    public static function reset(): void
    {
        self::$function_info = null;
        self::$records = null;
    }

    /**
     * @return list<array{0:string,1:int,2:int|string|bool|null}>
     * the tests of effectively constant variables that are true when $cond_node is truthy (if $truthy) or falsey (if !$truthy).
     * (An empty list if there are none)
     */
    public static function testsForCondition(Node|int|string|float|null $cond_node, bool $truthy, Context $context, CodeBase $code_base): array
    {
        if (!$cond_node instanceof Node || $context->isInGlobalScope()) {
            return [];
        }
        $tests = [];
        self::$scan_context = $context;
        self::$scan_code_base = $code_base;
        try {
            self::collectTests($cond_node, $truthy, $tests);
        } finally {
            self::$scan_context = null;
            self::$scan_code_base = null;
        }
        if (!$tests) {
            return [];
        }
        $info = self::getFunctionInfo($context, $code_base);
        if (!$info) {
            return [];
        }
        $scope = $context->getScope();
        $result = [];
        foreach ($tests as $test) {
            $name = (string)$test[0];
            if (!isset($info['constant'][$name])) {
                continue;
            }
            $variable = $scope->getVariableByNameOrNull($name);
            if (!$variable || !self::isDefinedVariable($variable)) {
                // (e.g. a test before the assignment of the local variable)
                continue;
            }
            $result[] = [$name, $test[1], $test[2]];
        }
        return $result;
    }

    private static function isDefinedVariable(Variable $variable): bool
    {
        $type = $variable->getUnionType();
        return !$type->isPossiblyUndefined() && !$type->isEmpty() && !$variable->getPhanFlagsHasState(Flags::HAS_REFERENCE);
    }

    /**
     * @return ?array{constant:array<string,true>,unset:array<string,true>,none:bool}
     * the effectively constant variables of the function-like scope of $context and the variables that it may unset,
     * or null if nothing is tracked in it
     */
    private static function getFunctionInfo(Context $context, CodeBase $code_base): ?array
    {
        if ($context->isInGlobalScope() || !$context->isInFunctionLikeScope()) {
            return null;
        }
        try {
            $function = $context->getFunctionLikeInScope($code_base);
        } catch (Exception) {
            return null;
        }
        // (--quick does not keep the nodes of functions, but the node of the function being analyzed is known)
        $node = $function->getNode() ?? FallbackMethodTypesVisitor::getNodeBeingAnalyzed($function);
        if (!$node instanceof Node) {
            return null;
        }
        // (Cached for the declaration node, which a new parse of the file in the language server or daemon replaces)
        $cache = self::$function_info ??= new WeakMap();
        $info = $cache[$node] ?? null;
        if ($info === null) {
            $info = self::computeFunctionInfo($node, $context, $code_base);
            $cache[$node] = $info;
        }
        return $info['none'] ? null : $info;
    }

    /**
     * @return array{constant:array<string,true>,unset:array<string,true>,none:bool}
     */
    private static function computeFunctionInfo(Node $node, Context $context, CodeBase $code_base): array
    {
        $none = ['constant' => [], 'unset' => [], 'none' => true];
        $stmts = $node->children['stmts'] ?? null;
        if (!$stmts instanceof Node || ($node->flags & ast\flags\FUNC_RETURNS_REF) || $node->kind === ast\AST_ARROW_FUNC) {
            // (A generator that returns by reference yields references to its variables: `function &gen() { yield $x; }`)
            return $none;
        }
        $scan = VariableWriteScanner::scan($stmts, $context, $code_base);
        if ($scan['all']) {
            // `$$name`, `extract()`, `eval()`, `include`, `goto`, ...
            return $none;
        }
        $candidates = [];
        // Parameters passed by value that are never modified
        foreach ($node->children['params']->children ?? [] as $param) {
            if ($param instanceof Node && !($param->flags & (ast\flags\PARAM_REF | ast\flags\PARAM_VARIADIC))) {
                $name = $param->children['name'];
                if (\is_string($name) && !isset($scan['write_counts'][$name])) {
                    $candidates[$name] = true;
                }
            }
        }
        // Local variables assigned once, by an assignment statement of the function body, before any other use of them
        // (Not parameters: a parameter passed by reference that is assigned once is not a local variable)
        $uses = [];
        foreach ($node->children['params']->children ?? [] as $param) {
            if ($param instanceof Node && \is_string($param->children['name'])) {
                $uses[$param->children['name']] = true;
            }
        }
        $closure_uses = $node->kind === ast\AST_CLOSURE ? $node->children['uses'] : null;
        if ($closure_uses instanceof Node) {
            foreach ($closure_uses->children as $use) {
                if ($use instanceof Node && \is_string($use->children['name'])) {
                    // (A variable that the closure uses is not a local variable assigned by the body)
                    $uses[$use->children['name']] = true;
                }
            }
        }
        $seen = [];
        foreach ($stmts->children as $stmt) {
            if (!$stmt instanceof Node) {
                continue;
            }
            if ($stmt->kind === ast\AST_TRY) {
                // The statements of the body of a `try` statement of the function body may also assign a local variable once.
                // (Where that assignment may not have run (in `catch`, `finally` and after the `try`), the variable is possibly undefined
                // for Phan, and its tests are neither recorded nor used: see isDefinedVariable())
                $try_stmts = $stmt->children['try'];
                if ($try_stmts instanceof Node) {
                    foreach ($try_stmts->children as $try_stmt) {
                        if ($try_stmt instanceof Node) {
                            self::addAssignedLocal($try_stmt, $scan, $uses, $seen, $candidates);
                            self::collectVariableNames($try_stmt, $seen);
                        }
                    }
                }
            } else {
                self::addAssignedLocal($stmt, $scan, $uses, $seen, $candidates);
            }
            self::collectVariableNames($stmt, $seen);
        }
        $constant = [];
        foreach ($candidates as $name => $_) {
            $name = (string)$name;
            if ($name === 'this' || isset($scan['references'][$name]) || isset($scan['unset'][$name]) || Variable::isHardcodedGlobalVariableWithName($name)) {
                continue;
            }
            $calls = $scan['calls'][$name] ?? [];
            foreach ($calls as $call) {
                if (!self::isCallSafeForArgument($call, $name, $context, $code_base)) {
                    continue 2;
                }
            }
            $constant[$name] = true;
        }
        return ['constant' => $constant, 'unset' => $scan['unset'], 'none' => false];
    }

    /**
     * Adds the local variable that the statement $stmt assigns to $candidates, if this is its only write and it is not used before.
     *
     * @param array{write_counts:array<string,int>} $scan
     * @param array<string,true> $uses the variables that the closure uses
     * @param array<string,true> $seen the variables used by the statements before $stmt
     * @param array<string,true> $candidates
     */
    private static function addAssignedLocal(Node $stmt, array $scan, array $uses, array $seen, array &$candidates): void
    {
        if ($stmt->kind !== ast\AST_ASSIGN) {
            return;
        }
        $var = $stmt->children['var'];
        $name = $var instanceof Node && $var->kind === ast\AST_VAR ? $var->children['name'] : null;
        if (!\is_string($name) || isset($seen[$name]) || isset($uses[$name]) || isset($candidates[$name])
            || ($scan['write_counts'][$name] ?? 0) !== 1) {
            return;
        }
        $expr = $stmt->children['expr'];
        $expr_names = [];
        if ($expr instanceof Node) {
            self::collectVariableNames($expr, $expr_names);
        }
        if (!isset($expr_names[$name])) {
            $candidates[$name] = true;
        }
    }

    /**
     * @param array<string,true> $names
     */
    private static function collectVariableNames(Node $node, array &$names): void
    {
        if ($node->kind === ast\AST_VAR) {
            $name = $node->children['name'];
            if (\is_string($name)) {
                $names[$name] = true;
            }
        } elseif ($node->kind === ast\AST_CLOSURE_VAR) {
            $name = $node->children['name'];
            if (\is_string($name)) {
                $names[$name] = true;
            }
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node) {
                self::collectVariableNames($child, $names);
            }
        }
    }

    /**
     * @return bool true if the call $call can't modify the variable $name that is passed to it:
     * a call of a single known function, of a static method of `self::`, `parent::` or a named class, or a method of `$this`,
     * which is private or final (or of a final class), whose parameters at the positions where $name is passed are not
     * references. Not `static::`, methods of other objects, closures, dynamic calls or `new`.
     */
    private static function isCallSafeForArgument(Node $call, string $name, Context $context, CodeBase $code_base): bool
    {
        $positions = self::argumentPositions($call, $name);
        if ($positions === null) {
            return false;
        }
        try {
            switch ($call->kind) {
                case ast\AST_CALL:
                    $name_node = $call->children['expr'];
                    if (!$name_node instanceof Node || $name_node->kind !== ast\AST_NAME) {
                        return false;
                    }
                    $function = self::getCalledFunction($name_node, $context, $code_base);
                    return $function !== null && self::areParametersByValue($function, $positions);
                case ast\AST_STATIC_CALL:
                    $class_node = $call->children['class'];
                    $method_name = $call->children['method'];
                    if (!$class_node instanceof Node || $class_node->kind !== ast\AST_NAME || !\is_string($method_name)) {
                        return false;
                    }
                    $method = self::getMethodOfClass($class_node, $method_name, $context, $code_base);
                    return $method !== null && self::areParametersByValue($method, $positions);
                case ast\AST_METHOD_CALL:
                    $receiver = $call->children['expr'];
                    $method_name = $call->children['method'];
                    if (!$receiver instanceof Node || $receiver->kind !== ast\AST_VAR || $receiver->children['name'] !== 'this' || !\is_string($method_name)) {
                        return false;
                    }
                    $method = self::getMethodOfClass(null, $method_name, $context, $code_base);
                    return $method !== null && self::areParametersByValue($method, $positions);
            }
        } catch (Exception) {
        }
        return false;
    }

    /**
     * @return ?FunctionInterface the function that a call with the name node $name_node calls, if it is known and declared once
     * (This does not emit issues: it only looks up the function in the code base)
     */
    private static function getCalledFunction(Node $name_node, Context $context, CodeBase $code_base): ?FunctionInterface
    {
        $name = $name_node->children['name'];
        if (!\is_string($name) || $name === '') {
            return null;
        }
        $namespace = \ltrim($context->getNamespace(), '\\');
        $flags = $name_node->flags;
        try {
            if ($flags === ast\flags\NAME_FQ) {
                $fqsen = FullyQualifiedFunctionName::fromFullyQualifiedString('\\' . \ltrim($name, '\\'));
            } elseif ($flags === ast\flags\NAME_RELATIVE) {
                $fqsen = FullyQualifiedFunctionName::fromFullyQualifiedString('\\' . ($namespace !== '' ? $namespace . '\\' : '') . $name);
            } elseif (\str_contains($name, '\\')) {
                // (A qualified name, relative to the namespace or to an imported namespace)
                return null;
            } elseif ($context->hasNamespaceMapFor(ast\flags\USE_FUNCTION, $name)) {
                $fqsen = $context->getNamespaceMapFor(ast\flags\USE_FUNCTION, $name);
                if (!$fqsen instanceof FullyQualifiedFunctionName) {
                    return null;
                }
            } else {
                $fqsen = FullyQualifiedFunctionName::make($namespace, $name);
                if ($namespace !== '' && !$code_base->hasFunctionWithFQSEN($fqsen)) {
                    // (PHP falls back to the global function)
                    $fqsen = FullyQualifiedFunctionName::make('', $name);
                }
            }
            if (!$code_base->hasFunctionWithFQSEN($fqsen) || $code_base->hasFunctionWithFQSEN($fqsen->withAlternateId(1))) {
                // (Unknown, or declared more than once, e.g. conditionally)
                return null;
            }
            return $code_base->getFunctionByFQSEN($fqsen);
        } catch (Exception) {
            return null;
        }
    }

    /**
     * @param ?Node $class_node the name of the class of a static call (`self`, `parent`, or the name of a class), or null for `$this->`
     * @return ?Method the method $method_name of that class, if a call of it can only call that method:
     * a method that is declared (not `__call()` or `@method`), and private or final, or of a final class.
     * Not for `static::`, nor in a trait, whose `self` and `$this` are the classes using it, which may declare a method with that name.
     * (This does not emit issues: it only looks up the class and method in the code base)
     */
    private static function getMethodOfClass(?Node $class_node, string $method_name, Context $context, CodeBase $code_base): ?Method
    {
        if (!$context->isInClassScope()) {
            return null;
        }
        $class = $context->getClassInScope($code_base);
        if ($class->isTrait()) {
            return null;
        }
        if ($class_node) {
            $class_name = $class_node->children['name'];
            if (!\is_string($class_name) || $class_name === '') {
                return null;
            }
            $flags = $class_node->flags;
            $lower = \strtolower($class_name);
            if ($flags === ast\flags\NAME_NOT_FQ && $lower === 'static') {
                // (Late static binding may call a method of a subclass)
                return null;
            } elseif ($flags === ast\flags\NAME_NOT_FQ && $lower === 'self') {
                // $class
            } elseif ($flags === ast\flags\NAME_NOT_FQ && $lower === 'parent') {
                if (!$class->hasParentType()) {
                    return null;
                }
                $fqsen = $class->getParentClassFQSEN();
                if (!$code_base->hasClassWithFQSEN($fqsen)) {
                    return null;
                }
                $class = $code_base->getClassByFQSEN($fqsen);
            } else {
                try {
                    if ($flags === ast\flags\NAME_FQ) {
                        $fqsen = FullyQualifiedClassName::fromFullyQualifiedString('\\' . \ltrim($class_name, '\\'));
                    } elseif ($flags === ast\flags\NAME_RELATIVE) {
                        $namespace = \ltrim($context->getNamespace(), '\\');
                        $fqsen = FullyQualifiedClassName::fromFullyQualifiedString('\\' . ($namespace !== '' ? $namespace . '\\' : '') . $class_name);
                    } else {
                        // (Uses the `use` imports of the file and the namespace)
                        $fqsen = FullyQualifiedClassName::fromStringInContext($class_name, $context);
                    }
                } catch (Exception) {
                    return null;
                }
                if (!$code_base->hasClassWithFQSEN($fqsen)) {
                    return null;
                }
                $class = $code_base->getClassByFQSEN($fqsen);
            }
        }
        if (!$class->hasMethodWithName($code_base, $method_name, false)) {
            return null;
        }
        $method = $class->getMethodByName($code_base, $method_name);
        if (\strcasecmp($method->getName(), $method_name) !== 0 || $method->isFromPHPDoc()) {
            return null;
        }
        if ($method->isPrivate() || $method->isFinal() || $class->isFinal()) {
            return $method;
        }
        return null;
    }

    /**
     * @return ?list<int|string> the positions (or names, for named arguments) of the arguments of $call that are the variable $name
     * or an element or property of it, or null if it is passed in another way (e.g. with `...`)
     */
    private static function argumentPositions(Node $call, string $name): ?array
    {
        $args = $call->children['args'] ?? null;
        if (!$args instanceof Node || $args->kind !== ast\AST_ARG_LIST) {
            return null;
        }
        $positions = [];
        foreach ($args->children as $i => $arg) {
            $key = $i;
            if ($arg instanceof Node && $arg->kind === ast\AST_NAMED_ARG) {
                $key = (string)$arg->children['name'];
                $arg = $arg->children['expr'];
            }
            $is_unpack = $arg instanceof Node && $arg->kind === ast\AST_UNPACK;
            if ($is_unpack) {
                $arg = $arg->children['expr'];
            }
            while ($arg instanceof Node && \in_array($arg->kind, [ast\AST_DIM, ast\AST_PROP, ast\AST_NULLSAFE_PROP], true)) {
                $arg = $arg->children['expr'];
            }
            if ($arg instanceof Node && $arg->kind === ast\AST_VAR && $arg->children['name'] === $name) {
                if ($is_unpack) {
                    return null;
                }
                $positions[] = $key;
            }
        }
        return $positions;
    }

    /**
     * @param list<int|string> $positions
     */
    private static function areParametersByValue(FunctionInterface $function, array $positions): bool
    {
        $parameters = $function->getParameterList();
        foreach ($positions as $position) {
            $parameter = null;
            if (\is_int($position)) {
                $parameter = $parameters[$position] ?? null;
                if (!$parameter) {
                    $last = \end($parameters);
                    $parameter = $last && $last->isVariadic() ? $last : null;
                }
            } else {
                foreach ($parameters as $candidate) {
                    if ($candidate->getName() === $position) {
                        $parameter = $candidate;
                        break;
                    }
                }
            }
            if (!$parameter || $parameter->isPassByReference()) {
                return false;
            }
        }
        return true;
    }

    /**
     * Called by ContextMergeVisitor for the variable $merged that it created for the variable $name of the scopes in $scope_list.
     *
     * @param list<Scope> $scope_list
     * @param ?list<?list<array{0:string,1:int,2:int|string|bool|null}>> $branch_tests
     * for each scope of $scope_list, the tests that are true on that branch (null if unknown)
     */
    public static function recordMerge(Variable $merged, string $name, array $scope_list, ?array $branch_tests): void
    {
        $type = $merged->getUnionType();
        if (!$type->isPossiblyUndefined() || $type->isDefinitelyUndefined()) {
            return;
        }
        if ($branch_tests === null && self::$records === null) {
            return;
        }
        $records = self::$records ??= new WeakMap();
        // If the variable is not assigned on any of the branches (e.g. a merge of the branches of another `if` statement),
        // the cases in which it is undefined do not change.
        $same_cases = null;
        foreach ($scope_list as $scope) {
            $variable = $scope->getVariableByNameOrNull($name);
            $variable_cases = $variable ? self::getCases($variable) : null;
            if ($variable_cases === null || ($same_cases !== null && $same_cases !== $variable_cases)) {
                $same_cases = null;
                break;
            }
            $same_cases = $variable_cases;
        }
        if ($same_cases !== null) {
            $records[$merged] = [$merged->getStateVersion(), $same_cases];
            return;
        }
        $cases = [];
        foreach ($scope_list as $i => $scope) {
            $variable = $scope->getVariableByNameOrNull($name);
            if ($variable) {
                $variable_type = $variable->getUnionType();
                if (!$variable_type->isPossiblyUndefined()) {
                    continue;
                }
                if (!$variable_type->isDefinitelyUndefined()) {
                    if (LoopCarriedVariables::isSeedType($variable_type)) {
                        return;
                    }
                    $previous_cases = self::getCases($variable);
                    if ($previous_cases === null) {
                        return;
                    }
                    $tests = $branch_tests[$i] ?? [];
                    foreach ($previous_cases as $case) {
                        if ($tests) {
                            $case = self::combineTests($case, $tests);
                            if ($case === null) {
                                // This branch is impossible when the variable is undefined
                                continue;
                            }
                            if (\count($case) > self::MAX_TESTS) {
                                return;
                            }
                        }
                        if (!\in_array($case, $cases, true)) {
                            $cases[] = $case;
                        }
                    }
                    continue;
                }
            }
            // Undefined on this branch
            $tests = $branch_tests[$i] ?? null;
            if (!$tests) {
                return;
            }
            $tests = self::combineTests([], $tests);
            if ($tests === null) {
                // This branch can't be taken
                continue;
            }
            if (\count($tests) > self::MAX_TESTS) {
                return;
            }
            if (!\in_array($tests, $cases, true)) {
                $cases[] = $tests;
            }
        }
        if (!$cases || \count($cases) > self::MAX_CASES) {
            return;
        }
        $records[$merged] = [$merged->getStateVersion(), $cases];
    }

    /**
     * @return ?list<list<array{0:string,1:int,2:int|string|bool|null}>> the cases in which the possibly undefined $variable is undefined,
     * if they were recorded for this object in its current state (records are only carried explicitly, by recordMerge())
     */
    private static function getCases(Variable $variable): ?array
    {
        $record = self::$records[$variable] ?? null;
        if ($record === null || $record[0] !== $variable->getStateVersion()) {
            return null;
        }
        return $record[1];
    }

    /**
     * @return bool true if the possibly undefined variable $variable is known to be defined in $context:
     * each of the cases in which it is undefined is impossible for the current types of the variables that were tested.
     */
    public static function isDefined(Variable $variable, Context $context, CodeBase $code_base): bool
    {
        $cases = self::getCases($variable);
        if ($cases === null) {
            return false;
        }
        $info = self::getFunctionInfo($context, $code_base);
        if (!$info || isset($info['unset'][$variable->getName()])) {
            // (A variable that the function may unset can be undefined again in another iteration of a loop)
            return false;
        }
        $scope = $context->getScope();
        foreach ($cases as $case) {
            if (!self::isImpossibleCase($case, $scope, $info['constant'])) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<array{0:string,1:int,2:int|string|bool|null}> $case
     * @param array<string,true> $constant the effectively constant variables of the function
     */
    private static function isImpossibleCase(array $case, Scope $scope, array $constant): bool
    {
        $by_name = [];
        foreach ($case as $test) {
            $by_name[$test[0]][] = $test;
        }
        foreach ($by_name as $name => $tests) {
            $name = (string)$name;
            if (!isset($constant[$name])) {
                continue;
            }
            $variable = $scope->getVariableByNameOrNull($name);
            if (!$variable || !self::isDefinedVariable($variable)) {
                continue;
            }
            if (self::areTestsImpossible($tests, $variable->getUnionType())) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<array{0:string,1:int,2:int|string|bool|null}> $tests
     */
    private static function collectTests(Node $node, bool $truthy, array &$tests): void
    {
        switch ($node->kind) {
            case ast\AST_VAR:
                $name = $node->children['name'];
                if (\is_string($name) && $name !== 'this') {
                    $tests[] = [$name, $truthy ? self::TRUTHY : self::FALSEY, null];
                }
                return;
            case ast\AST_UNARY_OP:
                if ($node->flags === ast\flags\UNARY_BOOL_NOT) {
                    $expr = $node->children['expr'];
                    if ($expr instanceof Node) {
                        self::collectTests($expr, !$truthy, $tests);
                    }
                }
                return;
            case ast\AST_BINARY_OP:
                self::collectTestsOfBinaryOp($node, $truthy, $tests);
                return;
            case ast\AST_CALL:
                // `in_array($x, ['a', 'b'])` is false: $x is neither 'a' nor 'b' (also for a loose comparison)
                if ($truthy) {
                    return;
                }
                $context = self::$scan_context;
                $code_base = self::$scan_code_base;
                if (!$context || !$code_base || ConditionVisitor::getGlobalFunctionName($node, $context, $code_base) !== 'in_array') {
                    // (Not for another function named in_array() of the namespace)
                    return;
                }
                $args = $node->children['args']->children ?? [];
                $var = $args[0] ?? null;
                $array = $args[1] ?? null;
                if (!$var instanceof Node || $var->kind !== ast\AST_VAR || !\is_string($var->children['name']) || !$array instanceof Node || $array->kind !== ast\AST_ARRAY) {
                    return;
                }
                $values = [];
                foreach ($array->children as $elem) {
                    if (!$elem instanceof Node || $elem->kind !== ast\AST_ARRAY_ELEM || $elem->children['key'] !== null || ($elem->flags & ast\flags\ARRAY_ELEM_REF)) {
                        return;
                    }
                    $value = self::literalValue($elem->children['value']);
                    if ($value === false) {
                        return;
                    }
                    $values[] = $value[0];
                }
                foreach ($values as $value) {
                    $tests[] = [$var->children['name'], self::NOT_IDENTICAL, $value];
                }
                return;
        }
    }

    /**
     * @param list<array{0:string,1:int,2:int|string|bool|null}> $tests
     */
    private static function collectTestsOfBinaryOp(Node $node, bool $truthy, array &$tests): void
    {
        $left = $node->children['left'];
        $right = $node->children['right'];
        switch ($node->flags) {
            case ast\flags\BINARY_BOOL_AND:
                // Only `A && B` being true says something about both
                if ($truthy) {
                    if ($left instanceof Node) {
                        self::collectTests($left, true, $tests);
                    }
                    if ($right instanceof Node) {
                        self::collectTests($right, true, $tests);
                    }
                }
                return;
            case ast\flags\BINARY_BOOL_OR:
                // Only `A || B` being false says something about both
                if (!$truthy) {
                    if ($left instanceof Node) {
                        self::collectTests($left, false, $tests);
                    }
                    if ($right instanceof Node) {
                        self::collectTests($right, false, $tests);
                    }
                }
                return;
            case ast\flags\BINARY_IS_IDENTICAL:
            case ast\flags\BINARY_IS_NOT_IDENTICAL:
            case ast\flags\BINARY_IS_EQUAL:
            case ast\flags\BINARY_IS_NOT_EQUAL:
                break;
            default:
                return;
        }
        $value = self::literalValue($right);
        $var = $left;
        if ($value === false) {
            $value = self::literalValue($left);
            $var = $right;
        }
        if ($value === false || !$var instanceof Node || $var->kind !== ast\AST_VAR) {
            return;
        }
        $name = $var->children['name'];
        if (!\is_string($name) || $name === 'this') {
            return;
        }
        $value = $value[0];
        switch ($node->flags) {
            case ast\flags\BINARY_IS_IDENTICAL:
                $tests[] = [$name, $truthy ? self::IDENTICAL : self::NOT_IDENTICAL, $value];
                return;
            case ast\flags\BINARY_IS_NOT_IDENTICAL:
                $tests[] = [$name, $truthy ? self::NOT_IDENTICAL : self::IDENTICAL, $value];
                return;
            case ast\flags\BINARY_IS_EQUAL:
                // `$x == 'a'` being false implies `$x !== 'a'`. (Being true does not imply `$x === 'a'`)
                if (!$truthy) {
                    $tests[] = [$name, self::NOT_IDENTICAL, $value];
                }
                return;
            case ast\flags\BINARY_IS_NOT_EQUAL:
                if ($truthy) {
                    $tests[] = [$name, self::NOT_IDENTICAL, $value];
                }
                return;
        }
    }

    /**
     * @return array{0:int|string|bool|null}|false the value of a literal int, string, `true`, `false` or `null`
     */
    private static function literalValue(Node|int|string|float|null $node): array|false
    {
        if (\is_int($node) || \is_string($node)) {
            return [$node];
        }
        if ($node instanceof Node && $node->kind === ast\AST_CONST) {
            $name_node = $node->children['name'];
            if (!$name_node instanceof Node || $name_node->flags === ast\flags\NAME_RELATIVE) {
                // (`namespace\false` is a constant of the namespace)
                return false;
            }
            $name = $name_node->children['name'];
            if (\is_string($name)) {
                switch (\strtolower(\ltrim($name, '\\'))) {
                    case 'null':
                        return [null];
                    case 'true':
                        return [true];
                    case 'false':
                        return [false];
                }
            }
        }
        return false;
    }

    /**
     * @param list<array{0:string,1:int,2:int|string|bool|null}> $case
     * @param list<array{0:string,1:int,2:int|string|bool|null}> $tests
     * @return ?list<array{0:string,1:int,2:int|string|bool|null}> the tests of both, or null if they contradict each other
     */
    private static function combineTests(array $case, array $tests): ?array
    {
        foreach ($tests as $test) {
            foreach ($case as $other) {
                if ($other[0] !== $test[0]) {
                    continue;
                }
                if ($other[1] === $test[1] && $other[2] === $test[2]) {
                    // A duplicate
                    continue 2;
                }
                if (self::areContradictory($test, $other) || self::areContradictory($other, $test)) {
                    return null;
                }
            }
            $case[] = $test;
        }
        return $case;
    }

    /**
     * @param array{0:string,1:int,2:int|string|bool|null} $test
     * @param array{0:string,1:int,2:int|string|bool|null} $other a test of the same value
     */
    private static function areContradictory(array $test, array $other): bool
    {
        switch ($test[1]) {
            case self::IDENTICAL:
                return !self::valuePassesTest($test[2], $other[1], $other[2]);
            case self::TRUTHY:
                return $other[1] === self::FALSEY;
        }
        return false;
    }

    /**
     * @param non-empty-list<array{0:string,1:int,2:int|string|bool|null}> $tests
     * @return bool true if no value of $type can pass all of $tests
     */
    private static function areTestsImpossible(array $tests, UnionType $type): bool
    {
        $values = self::finiteValues($type);
        if ($values !== null) {
            foreach ($values as $value) {
                $passes_all = true;
                foreach ($tests as $test) {
                    if (!self::valuePassesTest($value, $test[1], $test[2])) {
                        $passes_all = false;
                        break;
                    }
                }
                if ($passes_all) {
                    return false;
                }
            }
            return true;
        }
        foreach ($tests as $test) {
            switch ($test[1]) {
                case self::TRUTHY:
                    if (!$type->containsTruthy()) {
                        return true;
                    }
                    break;
                case self::FALSEY:
                    if (!$type->containsFalsey()) {
                        return true;
                    }
                    break;
                case self::IDENTICAL:
                    if (!self::canBeIdentical($type, $test[2])) {
                        return true;
                    }
                    break;
            }
        }
        return false;
    }

    private static function valuePassesTest(int|string|bool|null $value, int $kind, int|string|bool|null $test_value): bool
    {
        switch ($kind) {
            case self::TRUTHY:
                return (bool)$value;
            case self::FALSEY:
                return !$value;
            case self::IDENTICAL:
                return $value === $test_value;
            default:
                return $value !== $test_value;
        }
    }

    /**
     * @return ?list<int|string|bool|null> the values of $type if it is a union of literal types (and true, false and null)
     */
    private static function finiteValues(UnionType $type): ?array
    {
        $type_set = $type->getTypeSet();
        if (!$type_set) {
            return null;
        }
        $values = [];
        foreach ($type_set as $t) {
            if ($t instanceof LiteralIntType || $t instanceof LiteralStringType) {
                $values[] = $t->getValue();
            } elseif ($t instanceof TrueType) {
                $values[] = true;
            } elseif ($t instanceof FalseType) {
                $values[] = false;
            } elseif ($t instanceof NullType) {
                $values[] = null;
            } elseif ($t instanceof BoolType) {
                $values[] = true;
                $values[] = false;
            } else {
                return null;
            }
            if ($t->isNullable()) {
                $values[] = null;
            }
        }
        return $values;
    }

    private static function canBeIdentical(UnionType $type, int|string|bool|null $value): bool
    {
        foreach ($type->getTypeSet() as $t) {
            if (self::typeCanBeIdentical($t, $value)) {
                return true;
            }
        }
        return false;
    }

    private static function typeCanBeIdentical(Type $type, int|string|bool|null $value): bool
    {
        if ($value === null && $type->isNullable()) {
            return true;
        }
        if ($type instanceof LiteralIntType || $type instanceof LiteralStringType) {
            return $type->getValue() === $value;
        }
        if ($type instanceof NullType) {
            return $value === null;
        }
        if ($type instanceof TrueType) {
            return $value === true;
        }
        if ($type instanceof FalseType) {
            return $value === false;
        }
        if ($type instanceof BoolType) {
            return \is_bool($value);
        }
        if ($type instanceof IntType) {
            if (!\is_int($value)) {
                return false;
            }
            if ($type instanceof NonZeroIntType) {
                return $value !== 0;
            }
            if ($type instanceof PositiveIntType) {
                return $value > 0;
            }
            if ($type instanceof NegativeIntType) {
                return $value < 0;
            }
            if ($type instanceof IntRangeType) {
                return $type->containsValue($value);
            }
            return true;
        }
        if ($type instanceof StringType) {
            if (!\is_string($value)) {
                return false;
            }
            if ($type instanceof NonFalsyStringType) {
                return (bool)$value;
            }
            if ($type instanceof NonEmptyStringType) {
                return $value !== '';
            }
            return true;
        }
        if ($type instanceof FloatType) {
            // (The tested values are not floats)
            return false;
        }
        if ($type instanceof ArrayType || $type instanceof ObjectType || $type->isObjectWithKnownFQSEN()) {
            return false;
        }
        return true;
    }
}

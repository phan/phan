<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\Node;
use Phan\AST\ContextNode;
use Phan\AST\PhanAnnotationAdder;
use Phan\CodeBase;
use Phan\Config;
use Phan\Issue;
use Phan\IssueFixSuggester;
use Phan\Language\Context;
use Phan\Language\Element\Variable;
use Phan\Language\Scope\GlobalScope;
use Phan\Language\UnionType;
use WeakMap;

/**
 * Makes the variables that the body of a loop assigns visible at the start of that body,
 * for the iterations after the first one ("loop-carried variables").
 *
 * Phan analyzes the body of a loop once. Without this, a variable that is assigned in one branch of the body
 * (e.g. one `case` of a state machine's `switch`) and read in another branch in a later iteration would be
 * reported as undeclared, and its type would be inferred as `null`, causing false positives where it is used.
 *
 * Before the body is analyzed, a cheap scan of the body (and the loop's condition and update expressions) collects
 * the names of the variables that it assigns. Each one that is not yet defined is added to the scope of the body
 * with a dedicated "loop-carried" type (self::seedType()): possibly undefined, of an unknown type.
 *
 * - Reading a variable that still has that type (no assignment of the variable has been seen on the paths
 *   from the start of the body) in the same loop is not reported, and the type of the read is unknown.
 * - When branches are merged (ContextMergeVisitor), that type contributes only "possibly undefined",
 *   so `if ($c) { $x = 1; } echo $x;` in a loop still infers `int` and still reports PhanPossiblyUndeclaredVariable.
 * - After the loop, variables that still have that type are removed again (they were not assigned on any path
 *   leaving the loop), so reads after the loop are reported the same way as before.
 *
 * Compound assignments (`$x .= 'a'`, `$x++`) are not definitions: they read the variable first.
 * Variables only assigned in closures, arrow functions, functions and classes declared in the body are not collected.
 */
final class LoopCarriedVariables
{
    /** @var ?UnionType */
    private static $seed_type = null;

    // These are WeakMaps instead of dynamic properties of the nodes: PHP allocates a property table for the first dynamic property of an object.

    /** @var ?WeakMap<Node,array<string,true>> the names of the variables assigned by each loop */
    private static $assigned_variable_names = null;

    /** @var ?WeakMap<Node,array<string,array<int,array{0:Context,1:?\Phan\Suggestion}>>> the reads of loop-carried variables before they were assigned, by variable name and line */
    private static $reads_of_unassigned = null;

    /** @var ?WeakMap<Node,array<int,true>> the object ids of the variable nodes that are read unconditionally in the body of each loop */
    private static $unconditional_reads = null;

    /** @var ?WeakMap<Node,list<Context>> the contexts of statements that exit with a `continue` targeting the loop */
    private static $continue_contexts = null;

    /**
     * The type of a loop-carried variable that has not been assigned on the paths from the start of the loop body.
     * This instance is compared by identity.
     */
    public static function seedType(): UnionType
    {
        return self::$seed_type ??= UnionType::empty()->withIsPossiblyUndefined(true);
    }

    /**
     * Whether $type is the type of a loop-carried variable that has not been assigned on the paths from the start of the loop body.
     */
    public static function isSeedType(UnionType $type): bool
    {
        return $type === self::$seed_type;
    }

    /**
     * Adds the variables that are assigned within the loop $loop_node and not yet defined in $context
     * to the context, as loop-carried variables.
     *
     * @param list<Node|string|int|float|null> $nodes the parts of the loop that run on every iteration (the statements, the condition, etc.)
     */
    public static function addToContext(Context $context, Node $loop_node, array $nodes): Context
    {
        $names = self::getAssignedVariableNames($loop_node, $nodes);
        if (!$names) {
            return $context;
        }
        $scope = $context->getScope();
        $seeded = [];
        $inherited = [];
        foreach ($names as $name => $_) {
            // (A numeric name such as `${'123'}` is an integer key)
            $name = (string)$name;
            $variable = $scope->getVariableByNameOrNull($name);
            if ($variable) {
                if (self::isSeedType($variable->getUnionType()) && $context->isLoopCarriedVariableName($name)) {
                    // A loop-carried variable of an outer loop that this loop also assigns:
                    // this loop's iterations can also set it for a read in this loop.
                    $inherited[] = $name;
                }
                continue;
            }
            if (Variable::isHardcodedVariableInScopeWithName($name, $context->isInGlobalScope())) {
                continue;
            }
            $seeded[] = $name;
        }
        if ($inherited) {
            $context = $context->withLoopCarriedVariableNames($inherited);
        }
        if (!$seeded) {
            return $context;
        }
        $context = $context->withLoopCarriedVariableNames($seeded);
        $seed_type = self::seedType();
        foreach ($seeded as $name) {
            $variable = new Variable($context, $name, $seed_type, 0);
            if ($scope instanceof GlobalScope) {
                // (Don't add these to the variables shared by all of the global scope)
                $context = $context->withScopeVariable($variable);
            } else {
                // Added the same way as the assignments in the body add variables to the scope of the body,
                // which may be shared with the context that the loop merges with the body after the loop.
                $context->addScopeVariable($variable);
            }
        }
        return $context;
    }

    /**
     * Records a read of the loop-carried variable $name before it was assigned on the current path through the loop body.
     *
     * The read is reported as an undeclared variable when the loop is done if no path through the body that may
     * reach the next iteration assigns the variable (e.g. `$x = 1; return;` in a branch of the body).
     * It is only recorded if the same read of a variable that does not exist would be reported
     * (see UnionTypeVisitor::visitVar()): not in the global scope with `ignore_undeclared_variables_in_global_scope`,
     * not for `$x ?? default` (or `isset()`, etc.) in the global scope, and not for `$x ??= value`.
     *
     * A read that is reached unconditionally from the start of the loop body (see isUnconditionalRead()) is reported now instead:
     * it reads an undefined variable on the first iteration.
     *
     * @param int $flags the flags of the node of the variable (PhanAnnotationAdder::FLAG_IGNORE_UNDEF, etc.)
     * @param ?Node $var_node the node of the variable that is read, if it is a node of kind ast\AST_VAR in the loop body
     */
    public static function recordReadOfUnassigned(CodeBase $code_base, Context $context, string $name, int $lineno, int $flags = 0, ?Node $var_node = null): void
    {
        if (Issue::$is_discarding_issues || Issue::$is_hiding_issues || ConditionVisitor::isInRecursiveConditionalAnalysis()) {
            return;
        }
        if ($context->isInGlobalScope()) {
            if (Config::getValue('ignore_undeclared_variables_in_global_scope') || ($flags & PhanAnnotationAdder::FLAG_IGNORE_UNDEF)) {
                return;
            }
        } elseif (($flags & PhanAnnotationAdder::FLAG_IGNORE_UNDEF) && ($flags & PhanAnnotationAdder::FLAG_INITIALIZES)) {
            // `$x ??= value` is not reported in a loop
            return;
        }
        $loop_node = $context->getLoopNodeOfLoopCarriedVariable($name);
        if (!$loop_node) {
            return;
        }
        if ($var_node && !($flags & PhanAnnotationAdder::FLAG_IGNORE_UNDEF) &&
            !$context->getOuterLoopNodeOfLoopCarriedVariable($name, $loop_node) &&
            self::isUnconditionalRead($code_base, $context, $loop_node, $var_node)
            && !$context->isVariablePossiblyDefinedByUnknownVariables($name)) {
            // On the first iteration, nothing can have assigned the variable before this read.
            // (Not for `$x ?? $default`, `isset($x)`, etc., which expect that the variable may be undefined)
            Issue::maybeEmitWithParameters(
                $code_base,
                $context,
                Variable::chooseIssueForUndeclaredVariable($context, $name),
                $lineno,
                [$name],
                IssueFixSuggester::suggestVariableTypoFix($code_base, $context, $name)
            );
            return;
        }
        $reads = self::$reads_of_unassigned ??= new WeakMap();
        $reads_for_loop = $reads[$loop_node] ?? [];
        // (The suggestion is computed now: the scope of $context may be modified by the statements after the read)
        $reads_for_loop[$name][$lineno] ??= [$context->withLineNumberStart($lineno), IssueFixSuggester::suggestVariableTypoFix($code_base, $context, $name)];
        $reads[$loop_node] = $reads_for_loop;
    }

    /**
     * Reports the reads of loop-carried variables recorded by recordReadOfUnassigned() for variables that are not assigned
     * on any path through the body of the loop that reaches the next iteration of the loop.
     *
     * The contexts that reach the next iteration of the loop $loop_node ("back edge") are exactly:
     * 1. the context at the end of the body, if the body can complete normally (BlockExitStatusChecker::STATUS_PROCEED)
     *    or ends with a `continue` of this loop (STATUS_CONTINUE at the top level of the body, which also covers
     *    `continue 2` in a `switch` in the body);
     * 2. the contexts of the statements that exit with a `continue` targeting this loop (recordContinueContext():
     *    `continue` in the body, `continue 2` in a loop or switch in the body, etc.);
     * and none at all if the condition of the loop is a constant that is always false (`do { } while (false);`, `while (0)`).
     *
     * Nothing else reaches it: `break N` for any N (also a `break` of an inner loop or switch, whose context reaches
     * the end of the body through the statements after it, which item 1 covers), `return`, `throw`, `exit`,
     * a call that never returns, and a `continue` targeting an inner loop or an outer loop.
     * `goto` is treated like completing normally (Phan does not follow it), which reports less.
     *
     * A read of a variable that an outer loop also tracks is passed on to that loop when this loop does not set it.
     *
     * @param Context $body_end_context the context at the end of the body (and the update expression of a `for` loop,
     *        or the condition of a `do`-`while` loop)
     */
    public static function reportReadsOfUnassigned(CodeBase $code_base, Node $loop_node, Context $body_end_context): void
    {
        $continue_contexts = [];
        if (self::$continue_contexts !== null && isset(self::$continue_contexts[$loop_node])) {
            $continue_contexts = self::$continue_contexts[$loop_node];
            unset(self::$continue_contexts[$loop_node]);
        }
        if (self::$reads_of_unassigned === null || !isset(self::$reads_of_unassigned[$loop_node])) {
            return;
        }
        $reads = self::$reads_of_unassigned[$loop_node];
        unset(self::$reads_of_unassigned[$loop_node]);
        if (self::hasConstantFalseCondition($code_base, $loop_node, $body_end_context)) {
            $end_contexts = [];
        } else {
            $end_contexts = $continue_contexts;
            $stmts_node = $loop_node->children['stmts'] ?? null;
            if (!$stmts_node instanceof Node ||
                ((new BlockExitStatusChecker($code_base, $body_end_context))->__invoke($stmts_node) &
                    (BlockExitStatusChecker::STATUS_PROCEED | BlockExitStatusChecker::STATUS_CONTINUE | BlockExitStatusChecker::STATUS_GOTO))) {
                $end_contexts[] = $body_end_context;
            }
        }
        foreach ($reads as $name => $read_contexts) {
            $name = (string)$name;
            foreach ($end_contexts as $end_context) {
                $variable = $end_context->getScope()->getVariableByNameOrNull($name);
                if ($variable && !self::isSeedType($variable->getUnionType())) {
                    // Assigned on a path that may reach the next iteration
                    continue 2;
                }
            }
            // If an outer loop also tracks this variable, its iterations may set it: that loop decides.
            $outer_loop_node = $body_end_context->getOuterLoopNodeOfLoopCarriedVariable($name, $loop_node);
            if ($outer_loop_node) {
                $all_reads = self::$reads_of_unassigned ??= new WeakMap();
                $outer_reads = $all_reads[$outer_loop_node] ?? [];
                foreach ($read_contexts as $lineno => $read) {
                    $outer_reads[$name][$lineno] ??= $read;
                }
                $all_reads[$outer_loop_node] = $outer_reads;
                continue;
            }
            foreach ($read_contexts as $lineno => [$read_context, $suggestion]) {
                if ($read_context->isVariablePossiblyDefinedByUnknownVariables($name)) {
                    // e.g. extract($array) with keys Phan doesn't know may have defined it
                    continue;
                }
                Issue::maybeEmitWithParameters(
                    $code_base,
                    $read_context,
                    Variable::chooseIssueForUndeclaredVariable($read_context, $name),
                    $lineno,
                    [$name],
                    $suggestion
                );
            }
        }
    }

    /**
     * Whether the variable node $var_node is evaluated on every iteration of the loop $loop_node that reaches it at all,
     * before anything else in the body could have been skipped: it is in one of the statements at the start of the body
     * that come before the first statement that can leave the body (`continue`, `break`, `return`, `throw`, `goto`, ...),
     * and it is not in a branch of that statement (`if`, `switch`, `match`, `try`, a loop, the right side of `&&`, `||`, `??`,
     * the branches of `?:`, a closure, `isset()`, `empty()`).
     */
    private static function isUnconditionalRead(CodeBase $code_base, Context $context, Node $loop_node, Node $var_node): bool
    {
        $map = self::$unconditional_reads ??= new WeakMap();
        $ids = $map[$loop_node] ?? null;
        if ($ids === null) {
            $ids = [];
            $stmts_node = $loop_node->children['stmts'] ?? null;
            if ($stmts_node instanceof Node) {
                $checker = new BlockExitStatusChecker($code_base, $context);
                foreach ($stmts_node->children as $stmt) {
                    if (!$stmt instanceof Node) {
                        continue;
                    }
                    self::collectUnconditionalVariableNodes($stmt, $ids, $context);
                    if ($checker->__invoke($stmt) !== BlockExitStatusChecker::STATUS_PROCEED ||
                        ($stmt->kind === ast\AST_DECLARE && isset($stmt->children['stmts']))) {
                        // (The exit status of a `declare` block is not computed from its statements)
                        // The statements after this one may be skipped
                        break;
                    }
                }
            }
            $map[$loop_node] = $ids;
        }
        return isset($ids[\spl_object_id($var_node)]);
    }

    /**
     * Collects the variable nodes in $node that are certainly evaluated whenever $node is evaluated.
     *
     * Certainly evaluated (when the statement is reached): the operands of most expressions, including the arguments of
     * calls and `new`, `clone`, `throw`, `yield`, `yield from`, `include`/`require`, `exit()`, string interpolation, `@`,
     * the left side of `&&`, `||`, `??` and `?:`, the condition of `?:`, the receiver of `?->` (`$a` in `$a?->b()`),
     * the subject of `match` and `switch`, the first condition of an `if`, the expression of `foreach`,
     * the initialization of `for` and the condition of `while`.
     *
     * Not certainly evaluated (left to the deferred check): the right side of `&&`, `||`, `??` and `??=`, the branches of `?:`,
     * everything after a `?->` in a chain (the arguments, a dynamic member name, and the rest of the chain:
     * `$x` and `$y` in `$a?->b($x)->c($y)`), the arms of `match`, the cases of `switch`, the branches of `if` and its
     * `elseif` conditions, loop bodies and the conditions after the first iteration, `try`, closures and arrow functions
     * (not evaluated when they are defined), the arguments of `assert()` (which may be disabled).
     *
     * Not reads at all: `isset()`, `empty()`, `unset()` (these are not collected), assignment targets and arguments passed by
     * reference (these are collected, but no read of a loop-carried variable is recorded for them).
     *
     * @param array<int,true> $ids the object ids of the nodes of kind ast\AST_VAR that are evaluated whenever $node is
     * @param Context $context used to resolve the names of called functions (`use function assert as check;`)
     */
    private static function collectUnconditionalVariableNodes(Node $node, array &$ids, Context $context): void
    {
        switch ($node->kind) {
            case ast\AST_VAR:
                $ids[\spl_object_id($node)] = true;
                return;
            case ast\AST_TRY:
            case ast\AST_DO_WHILE:
            case ast\AST_CLOSURE:
            case ast\AST_ARROW_FUNC:
            case ast\AST_FUNC_DECL:
            case ast\AST_CLASS:
            case ast\AST_ISSET:
            case ast\AST_EMPTY:
            case ast\AST_UNSET:
                return;
            case ast\AST_DECLARE:
                if (isset($node->children['stmts'])) {
                    // `declare(ticks=1) { ... }`: the statements of the block may leave the loop body
                    return;
                }
                break;
            case ast\AST_IF:
                // Only the first condition
                $first = $node->children[0] ?? null;
                if ($first instanceof Node) {
                    self::collectUnconditionalChild($first->children['cond'] ?? null, $ids, $context);
                }
                return;
            case ast\AST_SWITCH:
            case ast\AST_MATCH:
                // Only the subject
                self::collectUnconditionalChild($node->children['cond'], $ids, $context);
                return;
            case ast\AST_FOREACH:
                self::collectUnconditionalChild($node->children['expr'], $ids, $context);
                return;
            case ast\AST_FOR:
                self::collectUnconditionalChild($node->children['init'], $ids, $context);
                return;
            case ast\AST_WHILE:
                self::collectUnconditionalChild($node->children['cond'], $ids, $context);
                return;
            case ast\AST_CONDITIONAL:
                self::collectUnconditionalChild($node->children['cond'], $ids, $context);
                return;
            case ast\AST_BINARY_OP:
                if (\in_array($node->flags, [ast\flags\BINARY_BOOL_AND, ast\flags\BINARY_BOOL_OR, ast\flags\BINARY_COALESCE], true)) {
                    self::collectUnconditionalChild($node->children['left'], $ids, $context);
                    return;
                }
                break;
            case ast\AST_ASSIGN_OP:
                if ($node->flags === ast\flags\BINARY_COALESCE) {
                    return;
                }
                break;
            case ast\AST_NULLSAFE_METHOD_CALL:
            case ast\AST_NULLSAFE_PROP:
                // Only the receiver: the rest is not evaluated when it is null
                self::collectUnconditionalChild($node->children['expr'], $ids, $context);
                return;
            case ast\AST_METHOD_CALL:
            case ast\AST_PROP:
            case ast\AST_DIM:
            case ast\AST_STATIC_CALL:
            case ast\AST_STATIC_PROP:
            case ast\AST_CLASS_CONST:
                // (`$a?->b()::c($x)`: a static call, static property or class constant continues a nullsafe chain through its class)
                $receiver = self::getReceiverOfNullsafeInChain($node);
                if ($receiver !== false) {
                    // `$a?->b($x)->c($y)`: only `$a`
                    self::collectUnconditionalChild($receiver, $ids, $context);
                    return;
                }
                break;
            case ast\AST_CALL:
                $name_node = $node->children['expr'];
                if ($name_node instanceof Node && $name_node->kind === ast\AST_NAME && self::isNameOfAssert($name_node, $context)) {
                    // The arguments of assert() are not evaluated when assertions are disabled
                    return;
                }
                break;
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node) {
                self::collectUnconditionalVariableNodes($child, $ids, $context);
            }
        }
    }

    /**
     * Whether the name $name_node of a called function refers to assert(), directly or through an import
     * (`use function assert as check;`).
     */
    private static function isNameOfAssert(Node $name_node, Context $context): bool
    {
        $name = (string)$name_node->children['name'];
        if (\strcasecmp(\ltrim($name, '\\'), 'assert') === 0) {
            return true;
        }
        if ($name_node->flags !== ast\flags\NAME_NOT_FQ || !$context->hasNamespaceMapFor(ast\flags\USE_FUNCTION, $name)) {
            return false;
        }
        return \strcasecmp($context->getNamespaceMapFor(ast\flags\USE_FUNCTION, $name)->__toString(), '\\assert') === 0;
    }

    /**
     * @param Node|string|int|float|null $node
     * @param array<int,true> $ids
     */
    private static function collectUnconditionalChild(Node|float|int|null|string $node, array &$ids, Context $context): void
    {
        if ($node instanceof Node) {
            self::collectUnconditionalVariableNodes($node, $ids, $context);
        }
    }

    /**
     * For `$a?->b()->c()` (a chain of method calls, property accesses and offsets with a nullsafe operator in it),
     * returns the receiver of the innermost nullsafe operator (`$a`). Returns false if the chain has no nullsafe operator.
     *
     * @return Node|string|int|float|null|false
     */
    private static function getReceiverOfNullsafeInChain(Node $node): Node|float|int|null|string|false
    {
        $result = false;
        $current = $node;
        while ($current instanceof Node) {
            switch ($current->kind) {
                case ast\AST_NULLSAFE_METHOD_CALL:
                case ast\AST_NULLSAFE_PROP:
                    $result = $current->children['expr'];
                    $current = $current->children['expr'];
                    break;
                case ast\AST_METHOD_CALL:
                case ast\AST_PROP:
                case ast\AST_DIM:
                    $current = $current->children['expr'];
                    break;
                case ast\AST_STATIC_CALL:
                case ast\AST_STATIC_PROP:
                case ast\AST_CLASS_CONST:
                    $current = $current->children['class'];
                    break;
                default:
                    return $result;
            }
        }
        return $result;
    }

    /**
     * Records that $context is the context of statements that exit with a `continue` targeting the loop $loop_node,
     * which reaches the next iteration of that loop.
     */
    public static function recordContinueContext(Node $loop_node, Context $context): void
    {
        $map = self::$continue_contexts ??= new WeakMap();
        $contexts = $map[$loop_node] ?? [];
        $contexts[] = $context;
        $map[$loop_node] = $contexts;
    }

    /**
     * Whether the condition of the `while`, `do`-`while` or `for` loop $loop_node is a constant (without variables)
     * that is always false, so that there is no next iteration.
     */
    private static function hasConstantFalseCondition(CodeBase $code_base, Node $loop_node, Context $context): bool
    {
        switch ($loop_node->kind) {
            case ast\AST_WHILE:
            case ast\AST_DO_WHILE:
                $cond = $loop_node->children['cond'];
                break;
            case ast\AST_FOR:
                $cond_list = $loop_node->children['cond'];
                if (!$cond_list instanceof Node || !$cond_list->children) {
                    // `for (;;)`
                    return false;
                }
                $cond = \end($cond_list->children);
                break;
            default:
                return false;
        }
        if ($cond instanceof Node) {
            if (RedundantCondition::getVariableSet($cond)) {
                // Only constant conditions: a variable may have another value after the body.
                return false;
            }
            $cond = (new ContextNode($code_base, $context, $cond))->getEquivalentPHPValueForControlFlowAnalysis();
            if ($cond instanceof Node) {
                return false;
            }
        }
        return !$cond;
    }

    /**
     * Removes the loop-carried variables that were never assigned on the paths leaving the loop.
     * This is called with the context after the loop (after Context::withExitLoop()).
     */
    public static function removeUnassignedFromContext(Context $context): Context
    {
        if (self::$seed_type === null) {
            return $context;
        }
        $scope = $context->getScope();
        // The loop-carried variables are added to the scope of the loop body, which is the scope after the loop
        // or the scope that the loop merges its body with.
        foreach ($scope->getVariableMapOfThisScope() as $name => $variable) {
            // (The loop-carried variables of outer loops are still in scope)
            if ($variable->getUnionType() === self::$seed_type && !$context->isLoopCarriedVariableName((string)$name)) {
                $scope->unsetVariable((string)$name);
            }
        }
        return $context;
    }

    /**
     * @param list<Node|string|int|float|null> $nodes
     * @return array<string,true> the names of the variables assigned in $nodes (cached on $loop_node)
     */
    private static function getAssignedVariableNames(Node $loop_node, array $nodes): array
    {
        $map = self::$assigned_variable_names ??= new WeakMap();
        $names = $map[$loop_node] ?? null;
        if ($names !== null) {
            return $names;
        }
        $names = [];
        foreach ($nodes as $node) {
            if ($node instanceof Node) {
                self::collect($node, $names);
            }
        }
        $map[$loop_node] = $names;
        return $names;
    }

    /**
     * @param array<string,true> $names
     */
    private static function collect(Node $node, array &$names): void
    {
        switch ($node->kind) {
            case ast\AST_ASSIGN:
            case ast\AST_ASSIGN_REF:
                self::collectTarget($node->children['var'], $names);
                break;
            case ast\AST_ASSIGN_OP:
                if ($node->flags === ast\flags\BINARY_COALESCE) {
                    // `$x ??= expr` defines $x
                    self::collectTarget($node->children['var'], $names);
                }
                break;
            case ast\AST_FOREACH:
                self::collectTarget($node->children['key'], $names);
                self::collectTarget($node->children['value'], $names);
                break;
            case ast\AST_CATCH:
            case ast\AST_STATIC:
            case ast\AST_GLOBAL:
                self::collectTarget($node->children['var'], $names);
                break;
            case ast\AST_CLOSURE:
                // The body of a closure has its own scope. Only `use (&$x)` defines $x in this scope.
                $uses = $node->children['uses'];
                if ($uses instanceof Node) {
                    foreach ($uses->children as $use) {
                        if ($use instanceof Node && ($use->flags & ast\flags\CLOSURE_USE_REF)) {
                            $name = $use->children['name'];
                            if (\is_string($name)) {
                                $names[$name] = true;
                            }
                        }
                    }
                }
                return;
            case ast\AST_ARROW_FUNC:
            case ast\AST_FUNC_DECL:
            case ast\AST_CLASS:
                return;
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node) {
                self::collect($child, $names);
            }
        }
    }

    /**
     * @param Node|string|int|float|null $node the target of an assignment
     * @param array<string,true> $names
     */
    private static function collectTarget(Node|float|int|null|string $node, array &$names): void
    {
        if (!$node instanceof Node) {
            return;
        }
        switch ($node->kind) {
            case ast\AST_VAR:
                $name = $node->children['name'];
                if (\is_string($name) && $name !== 'this') {
                    $names[$name] = true;
                }
                return;
            case ast\AST_REF:
                self::collectTarget($node->children['var'], $names);
                return;
            case ast\AST_ARRAY:
                // list($a, $b) and [$a, 'k' => $b]
                foreach ($node->children as $elem) {
                    if ($elem instanceof Node) {
                        self::collectTarget($elem->children['value'] ?? null, $names);
                    }
                }
                return;
        }
        // Not collected: `$a[] = x` and `$a->p = x` (these do not define $a without reporting it), `$$name = x`.
    }
}

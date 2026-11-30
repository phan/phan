<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\Node;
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

    /** @var ?WeakMap<Node,list<Context>> the contexts of statements that exit the loop with `break` */
    private static $break_only_contexts = null;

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
     * @param int $flags the flags of the node of the variable (PhanAnnotationAdder::FLAG_IGNORE_UNDEF, etc.)
     */
    public static function recordReadOfUnassigned(CodeBase $code_base, Context $context, string $name, int $lineno, int $flags = 0): void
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
        $reads = self::$reads_of_unassigned ??= new WeakMap();
        $reads_for_loop = $reads[$loop_node] ?? [];
        // (The suggestion is computed now: the scope of $context may be modified by the statements after the read)
        $reads_for_loop[$name][$lineno] ??= [$context->withLineNumberStart($lineno), IssueFixSuggester::suggestVariableTypoFix($code_base, $context, $name)];
        $reads[$loop_node] = $reads_for_loop;
    }

    /**
     * Reports the reads of loop-carried variables recorded by recordReadOfUnassigned() for variables that are not assigned
     * on any path through the body of the loop that may reach the next iteration (the end of the body, `continue`, etc.)
     *
     * @param Context $body_end_context the context at the end of the body (and the update expression of a `for` loop,
     *        or the condition of a `do`-`while` loop)
     * @param list<Context> $loop_contexts the contexts at break/continue statements in the body
     */
    public static function reportReadsOfUnassigned(CodeBase $code_base, Node $loop_node, Context $body_end_context, array $loop_contexts): void
    {
        $break_only_contexts = null;
        if (self::$break_only_contexts !== null && isset(self::$break_only_contexts[$loop_node])) {
            $break_only_contexts = self::$break_only_contexts[$loop_node];
            unset(self::$break_only_contexts[$loop_node]);
        }
        if (self::$reads_of_unassigned === null || !isset(self::$reads_of_unassigned[$loop_node])) {
            return;
        }
        $reads = self::$reads_of_unassigned[$loop_node];
        unset(self::$reads_of_unassigned[$loop_node]);
        // The contexts of `break;` statements exiting this loop don't reach the next iteration.
        $end_contexts = $break_only_contexts
            ? \array_filter($loop_contexts, static fn(Context $c): bool => !\in_array($c, $break_only_contexts, true))
            : $loop_contexts;
        // Neither does the end of a body that always ends with `break`, `return`, `throw`, `exit`, `continue 2`, a call that never returns, etc.
        // (A `continue` of this loop does)
        $stmts_node = $loop_node->children['stmts'] ?? null;
        if (!$stmts_node instanceof Node ||
            ((new BlockExitStatusChecker($code_base, $body_end_context))->__invoke($stmts_node) & (BlockExitStatusChecker::STATUS_PROCEED | BlockExitStatusChecker::STATUS_CONTINUE))) {
            $end_contexts[] = $body_end_context;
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
     * Records that $context is the context of statements in the body of $loop_node that exit the loop with `break`,
     * which does not reach the next iteration of the loop.
     */
    public static function recordBreakOnlyContext(Node $loop_node, Context $context): void
    {
        $map = self::$break_only_contexts ??= new WeakMap();
        $contexts = $map[$loop_node] ?? [];
        $contexts[] = $context;
        $map[$loop_node] = $contexts;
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

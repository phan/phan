<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\Node;
use Closure;
use Exception;
use Phan\AST\ContextNode;
use Phan\AST\PhanAnnotationAdder;
use Phan\AST\UnionTypeVisitor;
use Phan\CodeBase;
use Phan\Issue;
use Phan\Language\Context;
use Phan\Language\Element\Flags;
use Phan\Language\Type\StringType;
use Phan\Language\UnionType;
use Phan\Parse\ParseVisitor;

/**
 * Contains miscellaneous utilities for warning about redundant and impossible conditions
 */
class RedundantCondition
{
    private const LOOP_ISSUE_NAMES = [
        Issue::RedundantCondition           => Issue::RedundantConditionInLoop,
        Issue::ImpossibleCondition          => Issue::ImpossibleConditionInLoop,
        Issue::ImpossibleTypeComparison     => Issue::ImpossibleTypeComparisonInLoop,
        Issue::SuspiciousValueComparison    => Issue::SuspiciousValueComparisonInLoop,
        Issue::RedundantValueComparison     => Issue::RedundantValueComparisonInLoop,
        Issue::ImpossibleValueComparison    => Issue::ImpossibleValueComparisonInLoop,
        Issue::SuspiciousWeakTypeComparison => Issue::SuspiciousWeakTypeComparisonInLoop,
        Issue::CoalescingNeverNull          => Issue::CoalescingNeverNullInLoop,
        Issue::CoalescingAlwaysNull         => Issue::CoalescingAlwaysNullInLoop,
    ];

    private const GLOBAL_ISSUE_NAMES = [
        Issue::RedundantCondition           => Issue::RedundantConditionInGlobalScope,
        Issue::ImpossibleCondition          => Issue::ImpossibleConditionInGlobalScope,
        Issue::ImpossibleTypeComparison     => Issue::ImpossibleTypeComparisonInGlobalScope,
        Issue::SuspiciousValueComparison    => Issue::SuspiciousValueComparisonInGlobalScope,
        Issue::RedundantValueComparison     => Issue::RedundantValueComparisonInGlobalScope,
        Issue::ImpossibleValueComparison    => Issue::ImpossibleValueComparisonInGlobalScope,
        Issue::SuspiciousWeakTypeComparison => Issue::SuspiciousWeakTypeComparisonInGlobalScope,
        Issue::CoalescingNeverNull          => Issue::CoalescingNeverNullInGlobalScope,
        Issue::CoalescingAlwaysNull         => Issue::CoalescingAlwaysNullInGlobalScope,
    ];

    /**
     * Choose a more specific issue name based on where the issue was emitted from.
     * In loops, Phan's checks have higher false positives.
     */
    public static function chooseSpecificImpossibleOrRedundantIssueKind(Node|float|int|string $node, Context $context, string $issue_name): string
    {
        if (ParseVisitor::isNonVariableExpr($node)) {
            return $issue_name;
        }
        if ($context->isInGlobalScope()) {
            return self::GLOBAL_ISSUE_NAMES[$issue_name] ?? $issue_name;
        }
        if ($context->isInLoop()) {
            return self::LOOP_ISSUE_NAMES[$issue_name] ?? $issue_name;
        }

        return $issue_name;
    }

    /**
     * Emit an issue. If this is in a loop, defer the check until more is known about possible types of the variable in the loop.
     *
     * @param Node|int|string|float $node
     * @param list<mixed> $issue_args
     * @param Closure(UnionType):bool $is_still_issue
     */
    public static function emitInstance(
        Node|float|int|string $node,
        CodeBase $code_base,
        Context $context,
        string $issue_name,
        array $issue_args,
        Closure $is_still_issue,
        bool $specialize_issue = true
    ): void {
        if ($specialize_issue) {
            if ($context->isInLoop() && $node instanceof Node) {
                $type_fetcher = self::getLoopNodeTypeFetcher($code_base, $node);
                if ($type_fetcher) {
                    $context->deferCheckToOutermostLoop(static function (Context $context_after_loop) use ($code_base, $node, $type_fetcher, $is_still_issue, $issue_name, $issue_args, $context): void {
                        $var_type = $type_fetcher($context_after_loop);
                        if ($var_type !== null && ($var_type->isEmpty() || !$is_still_issue($var_type))) {
                            return;
                        }
                        Issue::maybeEmit(
                            $code_base,
                            $context,
                            RedundantCondition::chooseSpecificImpossibleOrRedundantIssueKind($node, $context, $issue_name),
                            $node->lineno,
                            ...$issue_args
                        );
                    });
                    return;
                }
            }
            $issue_name = RedundantCondition::chooseSpecificImpossibleOrRedundantIssueKind($node, $context, $issue_name);
        }
        Issue::maybeEmit(
            $code_base,
            $context,
            $issue_name,
            $node->lineno ?? $context->getLineNumberStart(),
            ...$issue_args
        );
    }

    /**
     * Returns a closure to fetch the type of an expression that depends on the variables in this loop scope.
     * Currently only supports regular variables
     *
     * @param Node|string|int|float|null $node
     * @return ?Closure(Context):(?UnionType) A closure to fetch the type, or null if the inferred type isn't expected to vary.
     * @internal
     */
    public static function getLoopNodeTypeFetcher(CodeBase $code_base, Node|float|int|null|string $node): ?Closure
    {
        if (!($node instanceof Node)) {
            // This scalar won't change.
            return null;
        }
        if ($node->kind === ast\AST_VAR) {
            $var_name = $node->children['name'];
            if (\is_string($var_name)) {
                return static function (Context $context_after_loop) use ($var_name): ?UnionType {
                    $scope = $context_after_loop->getScope();
                    if ($scope->hasVariableWithName($var_name)) {
                        return $scope->getVariableByName($var_name)->getUnionType()->getRealUnionType();
                    }
                    return null;
                };
            }
        }
        $variable_set = self::getVariableSet($node);
        if (!$variable_set) {
            // We don't know any variables this uses
            return null;
        }
        return static function (Context $context_after_loop) use ($code_base, $variable_set, $node): ?UnionType {
            $scope = $context_after_loop->getScope();
            foreach ($variable_set as $var_name) {
                if (!$scope->hasVariableWithName($var_name)) {
                    return null;
                }
            }
            try {
                return UnionTypeVisitor::unionTypeFromNode($code_base, $context_after_loop, $node, false)->getRealUnionType();
            } catch (Exception) {
                return null;
            }
        };
    }

    /**
     * @return associative-array<int|string, string> the set of variable names.
     * @internal
     */
    public static function getVariableSet(Node|float|int|string $node): array
    {
        if (!$node instanceof Node) {
            return [];
        }
        if ($node->kind === ast\AST_VAR) {
            $var_name = $node->children['name'];
            if (\is_string($var_name)) {
                return [$var_name => $var_name];
            }
        }
        if (\in_array($node->kind, PhanAnnotationAdder::SCOPE_START_LIST, true)) {
            return [];
        }
        $result = [];
        foreach ($node->children as $c) {
            if ($c instanceof Node) {
                $result += self::getVariableSet($c);
            }
        }
        return $result;
    }

    /**
     * Returns true for if $node is an expression that wouldn't be null, but for which isset($var_node) can return false.
     *
     * e.g. `isset($str[5])`, or `isset($this->prop)` for a typed property without a default (it is uninitialized until assigned)
     */
    public static function shouldNotWarnAboutIssetCheckForNonNullExpression(CodeBase $code_base, Context $context, Node|float|int|string $node): bool
    {
        if (!$node instanceof Node) {
            return false;
        }
        if ($node->kind === ast\AST_PROP || $node->kind === ast\AST_NULLSAFE_PROP || $node->kind === ast\AST_STATIC_PROP) {
            return self::isPossiblyUninitializedTypedProperty($code_base, $context, $node);
        }
        if ($node->kind === ast\AST_DIM) {
            $expr_type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $node->children['expr'], false);
            // Surprisingly, $str[$invalidOffset] is the empty string instead of null, and isset($str[$invalid]) is false.
            if ($expr_type->canCastToUnionType(StringType::instance(true)->asPHPDocUnionType(), $code_base)) {
                return true;
            }
            // isset() on ArrayAccess calls offsetExists() which can return false,
            // regardless of offsetGet()'s return type. (fixes #5441)
            if ($expr_type->withStaticResolvedInContext($context)->hasArrayAccess($code_base)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Is $node (`$obj->prop`, `$obj?->prop` or `X::$prop`) a typed property declared without a default (not promoted, no get hook)
     * which is not known to be assigned in this context? isset() on it is false until it is assigned.
     */
    private static function isPossiblyUninitializedTypedProperty(CodeBase $code_base, Context $context, Node $node): bool
    {
        $name = $node->children['prop'];
        if (!\is_string($name)) {
            return false;
        }
        // An override means that the property is known to have been assigned or checked in this scope,
        // e.g. `$this->prop = new X(); if (isset($this->prop))`
        if ($node->kind === ast\AST_STATIC_PROP) {
            $resolved = PropertyWrites::resolveStaticProperty($code_base, $context, $node);
            if (!$resolved) {
                return false;
            }
            [$key, $property] = $resolved;
            $is_possibly_undefined = false;
            if ($context->getStaticPropertyIfOverridden($key, $is_possibly_undefined) && !$is_possibly_undefined) {
                return false;
            }
        } else {
            $expr = $node->children['expr'];
            if ($expr instanceof Node && $expr->kind === ast\AST_VAR && \is_string($var_name = $expr->children['name'])
                && ($var_name === 'this' ? $context->getThisPropertyIfOverridden($name) : $context->getVariablePropertyIfOverridden($var_name, $name))) {
                return false;
            }
            try {
                $property = (new ContextNode($code_base, $context, $node))->getProperty(false);
            } catch (Exception) {
                return false;
            }
        }
        return !$property->getRealUnionType()->isEmpty()
            && !$property->hasDefaultValue()
            // The `name` and `value` of an enum case and the properties of internal classes are always initialized
            && !($property->getPhanFlags() & (Flags::IS_PROMOTED_PROPERTY | Flags::IS_ENUM_PROPERTY))
            && !$property->isPHPInternal()
            && !$property->getGetHook()
            && !$property->isVirtual();
    }
}

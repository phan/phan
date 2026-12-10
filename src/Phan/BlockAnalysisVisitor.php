<?php

declare(strict_types=1);

namespace Phan;

use AssertionError;
use ast;
use ast\Node;
use Closure;
use Phan\Analysis\ArgumentType;
use Phan\Analysis\AssignedPropertyIntersectionTypes;
use Phan\Analysis\AssignmentVisitor;
use Phan\Analysis\BlockExitStatusChecker;
use Phan\Analysis\ConditionVisitor;
use Phan\Analysis\ContextMergeVisitor;
use Phan\Analysis\CorrelatedDefinedness;
use Phan\Analysis\FallbackMethodTypesVisitor;
use Phan\Analysis\LoopCarriedVariables;
use Phan\Analysis\LoopConditionVisitor;
use Phan\Analysis\NegatedConditionVisitor;
use Phan\Analysis\PHPVersionGuard;
use Phan\Analysis\PostOrderAnalysisVisitor;
use Phan\Analysis\PropertyWrites;
use Phan\Analysis\PreOrderAnalysisVisitor;
use Phan\Analysis\RedundantCondition;
use Phan\Analysis\VariableWriteScanner;
use Phan\AST\AnalysisVisitor;
use Phan\AST\ASTReverter;
use Phan\AST\ContextNode;
use Phan\AST\InferPureSnippetVisitor;
use Phan\AST\InlineVarComments;
use Phan\AST\ParentPropertyHookCall;
use Phan\AST\ScopeImpactCheckingVisitor;
use Phan\AST\UnionTypeVisitor;
use Phan\AST\Visitor\Element;
use Phan\Exception\FQSENException;
use Phan\Exception\IssueException;
use Phan\Exception\NodeException;
use Phan\Exception\RecursionDepthException;
use Phan\Language\Context;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\Comment\Builder;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Element\GlobalVariable;
use Phan\Language\Element\Parameter;
use Phan\Language\Element\Variable;
use Phan\Language\FQSEN\FullyQualifiedClassConstantName;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedFunctionName;
use Phan\Language\FQSEN\FullyQualifiedMethodName;
use Phan\Language\FQSEN\FullyQualifiedPropertyName;
use Phan\Language\Scope;
use Phan\Language\Scope\BranchScope;
use Phan\Language\Scope\ClassConstantScope;
use Phan\Language\Scope\ClosureScope;
use Phan\Language\Scope\GlobalScope;
use Phan\Language\Scope\PropertyHookScope;
use Phan\Language\Scope\PropertyScope;
use Phan\Language\Scope\TopLevelBranchScope;
use Phan\Language\Type;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\IterableType;
use Phan\Language\UnionType;
use Phan\Library\StringUtil;
use Phan\Parse\ParseVisitor;
use Phan\Plugin\ConfigPluginSet;
use Phan\Plugin\Internal\RedundantConditionVisitor;
use Phan\Plugin\Internal\VariableTracker\VariableTrackerVisitor;
use WeakMap;

use function array_map;
use function count;
use function end;
use function explode;
use function is_object;
use function is_string;
use function preg_match;
use function rtrim;

/**
 * Analyze blocks of code
 *
 * - Uses `\Phan\Analysis\PreOrderAnalysisVisitor` for pre-order analysis of a node (E.g. entering a function to analyze)
 * - Recursively analyzes child nodes
 * - Uses `\Phan\Analysis\PostOrderAnalysisVisitor` for post-order analysis of a node (E.g. analyzing a statement with the updated Context and emitting issues)
 * - If there is more than one possible child context, merges state from them (variable types)
 *
 * @see self::visit()
 *
 * @phan-file-suppress PhanPartialTypeMismatchArgument
 * @method Context __invoke(Node $node)
 */
class BlockAnalysisVisitor extends AnalysisVisitor
{

    /**
     * @var Node[]
     * The parent of the current node
     */
    private $parent_node_list = [];

    /**
     * One frame for each try statement with catch clauses or a finally block whose `try` block is being analyzed (innermost last),
     * and one for each try statement with catch clauses and a finally block whose catch blocks are being analyzed.
     * Each frame holds:
     *
     * - scope: the scope in which the try statement was analyzed (the parent of the try block's scope)
     * - throws: snapshots of the variables at the `throw` statements and expressions analyzed so far
     *   within that try block that may reach its catch blocks (excluding closures, functions, and classes declared in it),
     *   with the type of the thrown expression.
     *   Each snapshot is merged into the context used to analyze the catch blocks that may catch the thrown exception.
     * - node: the try statement
     * - caught_types: the classes of each of its catch clauses (computed when first needed)
     * - has_catches: false for a try block without catch clauses, and for the catch blocks of a try statement with a finally block.
     *   Such a frame only stops `throw`s from being recorded for enclosing try statements (see has_finally).
     * - has_finally: whether the try statement has a finally block.
     *   `throw`s are not recorded for enclosing try statements past a finally block:
     *   the exception reaches them after the finally block runs, which may modify the variables.
     *   Their catch blocks see those paths only through the state at the end of the try statement, as before.
     *
     * @var list<array{scope:Scope,throws:list<array{0:Scope,1:UnionType}>,node:Node,caught_types:?list<list<Type>>,has_catches:bool,has_finally:bool}>
     */
    private $try_throw_frames = [];

    /** @var WeakMap<Node,bool>|null */
    private static $skip_method_nodes = null;

    /**
     * AST node kinds that create closed scopes whose internal state should not leak out.
     * Used for O(1) lookup instead of in_array().
     * @var array<int,true>
     */
    private const CLOSED_SCOPE_KINDS = [
        \ast\AST_CLOSURE => true,
        \ast\AST_ARROW_FUNC => true,
        \ast\AST_FUNC_DECL => true,
        \ast\AST_METHOD => true,
        \ast\AST_CLASS => true,
        \ast\AST_PROPERTY_HOOK => true,
    ];

    /**
     * @param CodeBase $code_base
     * The code base within which we're operating
     *
     * @param Context $context
     * The context of the parser at the node for which we'd
     * like to determine a type
     *
     * @param ?Node $parent_node
     * The parent of the node being analyzed
     */
    public function __construct(
        CodeBase $code_base,
        Context $context,
        ?Node $parent_node = null
    ) {
        parent::__construct($code_base, $context);
        if ($parent_node) {
            $this->parent_node_list[] = $parent_node;
        }
    }

    /**
     * Marks that the given method node has already been analyzed elsewhere in this pass.
     */
    public static function markMethodNodeAsAlreadyAnalyzed(Node $node): void
    {
        if (self::$skip_method_nodes === null) {
            self::$skip_method_nodes = new WeakMap();
        }
        self::$skip_method_nodes[$node] = true;
    }

    /**
     * Returns true (and removes the mark) if the given method node was marked with markMethodNodeAsAlreadyAnalyzed()
     * @internal
     */
    public static function shouldSkipMethodNode(Node $node): bool
    {
        if (self::$skip_method_nodes === null) {
            return false;
        }
        if (!self::$skip_method_nodes->offsetExists($node)) {
            return false;
        }
        unset(self::$skip_method_nodes[$node]);
        return true;
    }

    // No-ops for frequent node types
    public function visitVar(Node $node): Context
    {
        $context = $this->context->withLineNumberStart(
            $node->lineno
        );

        // Let any configured plugins do a pre-order
        // analysis of the node.
        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );

        // With a context that is inside of the node passed
        // to this method, we analyze all children of the
        // node.
        $name_node = $node->children['name'];
        // E.g. ${expr()} is valid PHP. Recurse if that's a node.
        if ($name_node instanceof Node) {
            // Step into each child node and get an
            // updated context for the node
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $name_node);
        }

        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * @param Node $node @phan-unused-param this was analyzed in visitUse
     */
    public function visitUseElem(Node $node): Context
    {
        // Could invoke plugins, but not right now
        return $this->context;
    }

    /**
     * Analyzes a namespace block or statement (e.g. `namespace NS\SubNS;` or `namespace OtherNS { ... }`)
     * @param Node $node a node of type AST_NAMESPACE
     */
    public function visitNamespace(Node $node): Context
    {
        $context = $this->context->withLineNumberStart(
            $node->lineno
        );

        // If there are multiple namespaces in the file, have to warn about unused entries in the current namespace first.
        // If this is the first namespace, then there wouldn't be any use statements yet.
        // TODO: This may not be the case if the language server is used
        $context->warnAboutUnusedUseElements($this->code_base);

        // Visit the given node populating the code base
        // with anything we learn and get a new context
        // indicating the state of the world within the
        // given node
        $context = (new PreOrderAnalysisVisitor(
            $this->code_base,
            $context
        ))->visitNamespace($node);

        // We already imported namespace constants earlier; use those.
        $context->importNamespaceMapFromParsePhase($this->code_base);

        // Let any configured plugins do a pre-order
        // analysis of the node.
        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );

        // The namespace may either have a list of statements (`namespace Foo {}`)
        // or be null (`namespace Foo;`)
        $stmts_node = $node->children['stmts'];
        if ($stmts_node instanceof Node) {
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $stmts_node);
        }

        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * Analyzes a node with type AST_NAME (Relative or fully qualified name)
     */
    public function visitName(Node $node): Context
    {
        $context = $this->context;
        // Only invoke post-order plugins, needed for NodeSelectionPlugin.
        // PostOrderAnalysisVisitor and PreOrderAnalysisVisitor don't do anything.
        // Optimized because this is frequently called
        ConfigPluginSet::instance()->postAnalyzeNode(
            $this->code_base,
            $context,
            $node,
            $this->parent_node_list
        );
        return $context;
    }

    /**
     * For non-special nodes such as statement lists (AST_STMT_LIST),
     * we propagate the context and scope from the parent,
     * through the individual statements, and return a Context with the modified scope.
     *
     *          │
     *          ▼
     *       ┌──●
     *       │
     *       ●──●──●
     *             │
     *          ●──┘
     *          │
     *          ▼
     */
    public function visitStmtList(Node $node): Context
    {
        $context = $this->context;
        $plugin_set = ConfigPluginSet::instance();
        $plugin_set->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );
        // Statement-level doc comments with (at)var tags in this file (see InlineVarComments::$comments_for_file)
        $inline_var_comments = InlineVarComments::getCommentsForFile($context->getFile());
        // The comments that a statement of this list already used: each comment is used once.
        $inline_var_used = [];
        $inline_vars_pending = [];
        $inline_vars_pending_kind = 0;
        $inline_vars_pending_remaining = 0;
        foreach ($node->children as $child_node) {
            // Skip any non Node children.
            if (!($child_node instanceof Node)) {
                $this->handleScalarStmt($node, $context, $child_node);
                continue;
            }
            $context->clearCachedUnionTypes();

            $inline_vars_after = [];
            if ($inline_var_comments !== null) {
                if ($inline_vars_pending) {
                    // `static $a = null, $b = null;` and `global $a, $b;` are several statements after the same comment.
                    // The tags for the later variables of the list apply after the statement that declares them.
                    if ($inline_vars_pending_remaining > 0 && $child_node->kind === $inline_vars_pending_kind) {
                        $inline_vars_pending_remaining--;
                        $assigned = self::getVariablesAssignedByStatement($child_node);
                        foreach ($inline_vars_pending as $i => $pair) {
                            if (isset($assigned[$pair[0]])) {
                                $inline_vars_after[] = $pair;
                                unset($inline_vars_pending[$i]);
                            }
                        }
                    } else {
                        $inline_vars_pending = [];
                    }
                }
                $comment_ids = $inline_var_comments[0][$child_node->lineno] ?? null;
                if ($comment_ids !== null) {
                    $comments = [];
                    $declaration_list = [];
                    foreach ($comment_ids as $comment_id) {
                        if (isset($inline_var_used[$comment_id])) {
                            continue;
                        }
                        [$comment, $first_line, $last_line, $list] = $inline_var_comments[1][$comment_id];
                        if (!$this->isOwnerOfInlineVarComment($first_line, $last_line)) {
                            continue;
                        }
                        $inline_var_used[$comment_id] = true;
                        $comments[] = $comment;
                        if ($list) {
                            $declaration_list = $list;
                        }
                    }
                    if ($comments) {
                        if ($child_node->kind !== ast\AST_STATIC && $child_node->kind !== ast\AST_GLOBAL) {
                            $declaration_list = [];
                        }
                        [$context, $after, $inline_vars_pending] = self::applyInlineVarCommentsBeforeStatement($context, $child_node, $comments, $declaration_list, $this->code_base);
                        $inline_vars_after = \array_merge($inline_vars_after, $after);
                        $inline_vars_pending_kind = $child_node->kind;
                        $inline_vars_pending_remaining = \count($declaration_list) - 1;
                    }
                }
            }

            // Step into each child node and get an
            // updated context for the node
            try {
                $updated_context = $this->analyzeAndGetUpdatedContext($context, $node, $child_node);
                foreach ($inline_vars_after as [$var_name, $type_string]) {
                    $updated_context = self::applyInlineVar($updated_context, $var_name, $type_string, $this->code_base);
                }

                // Don't propagate the internal scope of closures, arrow functions, functions, methods,
                // or classes to subsequent sibling statements. These are "closed contexts" whose internal
                // state should not leak out. For other statements, propagate the context so that subsequent
                // statements can see variables defined earlier.
                if (!isset(self::CLOSED_SCOPE_KINDS[$child_node->kind])) {
                    $context = self::flattenBranchScopeIntoGlobalScope($context, $updated_context);
                }
            } catch (IssueException $e) {
                // This is a fallback - Exceptions should be caught at a deeper level if possible
                Issue::maybeEmitInstance($this->code_base, $context, $e->getIssueInstance());
            }
        }
        $plugin_set->postAnalyzeNode(
            $this->code_base,
            $context,
            $node,
            $this->parent_node_list
        );
        return $context;
    }

    /**
     * If a statement in the global scope (e.g. a loop, if, switch, or try) returned a context
     * whose scope is a BranchScope on top of the GlobalScope, fold the merged variables back into
     * the GlobalScope and return a context that uses the GlobalScope directly.
     *
     * Without this, every later statement in the file would write to and read from the BranchScope's
     * shadow copies of the variables, while `global $x` in functions analyzed later would
     * read from and write to the original GlobalScope variables (e.g. issue #5575).
     *
     * GlobalScope::addVariable() deliberately ignores superglobals and configured hardcoded globals,
     * so branch-local refinements of those are kept in a TopLevelBranchScope layered on the GlobalScope.
     * So are the variables that a statement-level (at)var tag set in this file (applyInlineVar()).
     */
    private static function flattenBranchScopeIntoGlobalScope(Context $old_context, Context $updated_context): Context
    {
        $old_scope = $old_context->getScope();
        if ($old_scope instanceof GlobalScope) {
            $global_scope = $old_scope;
        } elseif ($old_scope instanceof TopLevelBranchScope) {
            $global_scope = $old_scope->getParentScope();
        } else {
            return $updated_context;
        }
        $new_scope = $updated_context->getScope();
        if ($new_scope instanceof GlobalScope) {
            return $updated_context;
        }
        $retained_scope = null;
        $file_local_variables = self::$file_local_global_variables[$updated_context->getFile()] ?? [];
        foreach ($new_scope->getVariableMapExcludingScope($global_scope) as $name => $variable) {
            if (Variable::isHardcodedGlobalVariableWithName((string)$name) || isset($file_local_variables[$name])) {
                $retained_scope ??= new TopLevelBranchScope($global_scope);
                $retained_scope->addVariable($variable);
                continue;
            }
            $global_scope->addVariable($variable);
        }
        return $updated_context->withScope($retained_scope ?? $global_scope);
    }

    /**
     * Optimized visitor for arrays, skipping unnecessary steps.
     * Equivalent to visit()
     */
    public function visitArray(Node $node): Context
    {
        $context = $this->context;
        $context->setLineNumberStart($node->lineno);

        // Let any configured plugins do a pre-order
        // analysis of the node.
        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );

        // With a context that is inside of the node passed
        // to this method, we analyze all children of the
        // node.
        $this->parent_node_list[] = $node;
        try {
            foreach ($node->children as $child_node) {
                // Skip any non Node children.
                if (!($child_node instanceof Node)) {
                    continue;
                }

                // Step into each child node and get an
                // updated context for the node
                if ($child_node->kind === ast\AST_ARRAY_ELEM) {
                    $context = $this->visitArrayElem($child_node);
                } elseif ($child_node->kind === ast\AST_UNPACK) {
                    // @phan-suppress-next-line PhanUndeclaredProperty set to distinguish this from unpack in calls, which does require array keys to be consecutive
                    $child_node->is_in_array = true;
                    $context = $this->visitUnpack($child_node);
                } else {
                    throw new AssertionError("Unexpected node in ast\AST_ARRAY: " . \Phan\Debug::nodeToString($child_node));
                }
            }
        } finally {
            \array_pop($this->parent_node_list);
        }

        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * Optimized visitor for array elements, skipping unnecessary steps.
     * Equivalent to visitArrayElem
     */
    public function visitArrayElem(Node $node): Context
    {
        $context = $this->context;
        $context->setLineNumberStart($node->lineno);

        // Let any configured plugins do a pre-order
        // analysis of the node.
        $plugin_set = ConfigPluginSet::instance();
        $plugin_set->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );

        $key = $node->children['key'];
        if ($key !== null) {
            // The key is analyzed below, which reports the undeclared functions it calls (unless they are guarded by function_exists())
            $old_is_inferring = ContextNode::$is_inferring_type_before_analysis;
            ContextNode::$is_inferring_type_before_analysis = true;
            try {
                $this->analyzeArrayKeyType($key, $node->lineno);
            } finally {
                ContextNode::$is_inferring_type_before_analysis = $old_is_inferring;
            }
        }

        // With a context that is inside of the node passed
        // to this method, we analyze all children of the
        // node.
        foreach ($node->children as $child_node) {
            // Skip any non Node children.
            if (!($child_node instanceof Node)) {
                continue;
            }

            // Step into each child node and get an
            // updated context for the node
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $child_node);
        }

        $plugin_set->postAnalyzeNode(
            $this->code_base,
            $context,
            $node,
            $this->parent_node_list
        );
        return $context;
    }

    private function analyzeArrayKeyType(Node|float|int|string $key_node, int $start_line): void
    {
        if (is_object($key_node)) {
            $union_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $key_node);
            $key = $union_type->asSingleScalarValueOrNullOrSelf();
            if (is_object($key)) {
                if (!$union_type->canCastToUnionType(UnionType::fromFullyQualifiedPHPDocString('?int|?string'), $this->code_base)) {
                    $this->emitIssue(
                        Issue::TypeInvalidArrayKey,
                        $start_line,
                        ASTReverter::toShortString($key_node),
                        $union_type
                    );
                }
                return;
            }
        } else {
            $key = $key_node;
        }
        if (\is_int($key) || is_string($key)) {
            return;
        }
        if (\is_float($key) && (float)(int)$key === $key) {
            // php 8.1 deprecates casting floats to integers.
            return;
        }
        // php 8.1 deprecates casting resources to integers implicitly as well

        $this->emitIssue(
            Issue::TypeInvalidArrayKeyLiteral,
            $start_line,
            ASTReverter::toShortString($key_node),
            \var_representation($key)
        );
    }

    private function handleScalarStmt(Node $node, Context $context, float|int|null|string $child_node): void
    {
        if (\is_string($child_node)) {
            $consumed = false;
            if (str_contains($child_node, '@phan-')) {
                // Add @phan-var and @phan-suppress annotations in string literals to the local scope
                $this->analyzeSubstituteVarAssert($this->code_base, $context, $child_node);
                $consumed = true;
            }
            $consumed = ConfigPluginSet::instance()->analyzeStringLiteralStatement($this->code_base, $context, $child_node) || $consumed;
            if (!$consumed) {
                Issue::maybeEmit(
                    $this->code_base,
                    $context,
                    Issue::NoopStringLiteral,
                    $context->getLineNumberStart() ?: $this->getLineNumberOfParent() ?: $node->lineno,
                    StringUtil::jsonEncode($child_node)
                );
            }
        } elseif (\is_scalar($child_node)) {
            Issue::maybeEmit(
                $this->code_base,
                $context,
                Issue::NoopNumericLiteral,
                $context->getLineNumberStart() ?: $this->getLineNumberOfParent() ?: $node->lineno,
                \var_representation($child_node)
            );
        }
    }

    private function getLineNumberOfParent(): int
    {
        $parent = end($this->parent_node_list);
        if (!($parent instanceof Node)) {
            return 0;
        }
        return $parent->lineno;
    }

    private const PHAN_FILE_SUPPRESS_REGEX =
        '/@phan-file-suppress\s+' . Builder::SUPPRESS_ISSUE_LIST . '/';


    private const PHAN_VAR_REGEX =
        '/@(phan-var(?:-force)?)\b\s*(' . UnionType::union_type_regex . ')\s*&?\\$' . Builder::WORD_REGEX . '/';

    private const PHAN_DEBUG_VAR_REGEX =
        '/@phan-debug-var\s+\$(' . Builder::WORD_REGEX . '(,\s*\$' . Builder::WORD_REGEX . ')*)/';

    /**
     * Parses annotations such as "(at)phan-var int $myVar" and "(at)phan-var-force ?MyClass $varName" annotations from inline string literals.
     * (php-ast isn't able to parse inline doc comments, so string literals are used for rare edge cases where assert/if statements don't work)
     *
     * Modifies the type of the variable (in the scope of $context) to be identical to the annotated union type.
     */
    private function analyzeSubstituteVarAssert(CodeBase $code_base, Context $context, string $text): void
    {
        $has_known_annotations = false;
        if (\preg_match_all(self::PHAN_VAR_REGEX, $text, $matches, \PREG_SET_ORDER) > 0) {
            $has_known_annotations = true;
            foreach ($matches as $group) {
                $annotation_name = $group[1];
                $type_string = $group[2];
                $var_name = $group[16];
                $type = UnionType::fromStringInContext($type_string, $context, Type::FROM_PHPDOC, $code_base);
                self::createVarForInlineComment($code_base, $context, $var_name, $type, $annotation_name === 'phan-var-force');
            }
        }

        if (\preg_match_all(self::PHAN_FILE_SUPPRESS_REGEX, $text, $matches, \PREG_SET_ORDER) > 0) {
            $has_known_annotations = true;
            if (!Config::getValue('disable_file_based_suppression')) {
                foreach ($matches as $group) {
                    $issue_name_list = $group[1];
                    foreach (array_map('trim', explode(',', $issue_name_list)) as $issue_name) {
                        $code_base->addFileLevelSuppression($context->getFile(), $issue_name);
                    }
                }
            }
        }
        if (\preg_match_all(self::PHAN_DEBUG_VAR_REGEX, $text, $matches, \PREG_SET_ORDER) > 0) {
            $has_known_annotations = true;
            foreach ($matches as $group) {
                foreach (explode(',', $group[1]) as $var_name) {
                    $var_name = \ltrim(\trim($var_name), '$');
                    if ($context->getScope()->hasVariableWithName($var_name)) {
                        $union_type_string = $context->getScope()->getVariableByName($var_name)->getUnionType()->getDebugRepresentation();
                    } else {
                        $union_type_string = '(undefined)';
                    }
                    Issue::maybeEmit(
                        $this->code_base,
                        $context,
                        Issue::DebugAnnotation,
                        $context->getLineNumberStart(),
                        $var_name,
                        $union_type_string
                    );
                }
            }
        }
        if (\preg_match_all(Builder::PHAN_TYPE_ALIAS_REGEX, $text, $matches, \PREG_SET_ORDER) > 0) {
            $has_known_annotations = true;
            foreach ($matches as $group) {
                $alias_name = $group[1];
                $union_type_string = $group[2];
                Builder::addTypeAliasMapping($this->code_base, $this->context, $alias_name, $union_type_string);
            }
        }

        if (!$has_known_annotations && preg_match('/@phan-.*/', $text, $match) > 0) {
            Issue::maybeEmit(
                $code_base,
                $context,
                Issue::UnextractableAnnotation,
                $context->getLineNumberStart(),
                rtrim($match[0])
            );
        }
        return;
    }

    /**
     * @see ConditionVarUtil::getVariableFromScope()
     */
    private static function createVarForInlineComment(CodeBase $code_base, Context $context, string $variable_name, UnionType $type, bool $create_variable): void
    {
        if (!$context->getScope()->hasVariableWithName($variable_name)) {
            if (Variable::isHardcodedVariableInScopeWithName($variable_name, $context->isInGlobalScope())) {
                return;
            }
            if (!$create_variable && !($context->isInGlobalScope() && Config::getValue('ignore_undeclared_variables_in_global_scope'))
                && !$context->isVariablePossiblyDefinedByUnknownVariables($variable_name)) {
                Issue::maybeEmitWithParameters(
                    $code_base,
                    $context,
                    Variable::chooseIssueForUndeclaredVariable($context, $variable_name),
                    $context->getLineNumberStart(),
                    [$variable_name],
                    IssueFixSuggester::suggestVariableTypoFix($code_base, $context, $variable_name)
                );
                return;
            }
            $variable = new Variable(
                $context,
                $variable_name,
                $type,
                0
            );
            $context->addScopeVariable($variable);
            return;
        }
        $variable = clone($context->getScope()->getVariableByName(
            $variable_name
        ));
        $variable->setUnionType($type);
        $context->addScopeVariable($variable);
    }

    /**
     * Returns false if a node that encloses the current statement list is in the range of lines of the statement after a doc comment.
     * Then the doc comment belongs to the statement of that node (e.g. `if ($c) { $x = f(); }` on one line,
     * or `foreach (\n    $items as $x) { $x = 42; }` with the polyfill parser), not to a statement in this list.
     */
    private function isOwnerOfInlineVarComment(int $first_line, int $last_line): bool
    {
        foreach ($this->parent_node_list as $parent) {
            $lineno = $parent->lineno;
            if ($lineno >= $first_line && $lineno <= $last_line && $parent->kind !== ast\AST_STMT_LIST) {
                return false;
            }
        }
        return true;
    }

    /**
     * Applies the (at)var tags of statement-level doc comments before $stmt (e.g. `/** (at)var Foo $x *\/` before `$x->method();`)
     * to $context, except for the variables that $stmt assigns.
     *
     * For foreach loops, the tags for the key and value variables are applied at the start of the loop body.
     *
     * @param non-empty-list<string> $comments the doc comments before $stmt
     * @param list<string> $declaration_list the variables of `static $a, $b;` or `global $a, $b;` if $stmt is the first of those statements
     * @return array{0:Context,1:list<array{0:string,1:string}>,2:list<array{0:string,1:string}>}
     * the context with the tags that apply before $stmt, the [variable name, type] pairs to apply after $stmt is analyzed (for the variables it assigns),
     * and the pairs for variables that the following `static` or `global` statements of the same list declare
     */
    private static function applyInlineVarCommentsBeforeStatement(Context $context, Node $stmt, array $comments, array $declaration_list, ?CodeBase $code_base = null): array
    {
        $after = [];
        $pending = [];
        $loop_vars = [];
        $assigned = self::getVariablesAssignedByStatement($stmt);
        // The variable that a nameless `@var T` applies to: the one assigned by `$x = expr;` (not `[$a, $b] = expr;`),
        // or the one returned by `return $x;`
        $nameless_target = null;
        if ($stmt->kind === ast\AST_ASSIGN || $stmt->kind === ast\AST_ASSIGN_REF) {
            $target = $stmt->children['var'];
        } elseif ($stmt->kind === ast\AST_RETURN) {
            $target = $stmt->children['expr'];
        } else {
            $target = null;
        }
        if ($target instanceof Node && $target->kind === ast\AST_VAR && is_string($target->children['name'])) {
            $nameless_target = $target->children['name'];
        }
        // Pick one tag per variable: `(at)phan-var` takes precedence over `(at)phpstan-var` and `(at)psalm-var`, which take precedence over `(at)var`.
        // For the same precedence, a tag with the variable name takes precedence over a nameless tag, and otherwise the last tag is used.
        $tags = [];
        foreach ($comments as $comment) {
            foreach (InlineVarComments::parseTagsWithPriority($comment) as [$var_name, $type_string, $priority]) {
                $rank = $priority * 2 + ($var_name !== '' ? 1 : 0);
                if ($var_name === '') {
                    if ($nameless_target === null) {
                        continue;
                    }
                    $var_name = $nameless_target;
                }
                if (isset($tags[$var_name]) && $tags[$var_name][1] > $rank) {
                    continue;
                }
                $tags[$var_name] = [$type_string, $rank];
            }
        }
        foreach ($tags as $var_name => [$type_string, $_]) {
            $var_name = (string)$var_name;
            if (isset($assigned[$var_name])) {
                if ($stmt->kind === ast\AST_FOREACH) {
                    $loop_vars[] = [$var_name, $type_string];
                } else {
                    $after[] = [$var_name, $type_string];
                }
            } elseif (\in_array($var_name, $declaration_list, true)) {
                // `static $a = null, $b = null;` and `global $a, $b;` are several statements: the tag is for a later one.
                $pending[] = [$var_name, $type_string];
            } else {
                $context = self::applyInlineVar($context, $var_name, $type_string, $code_base);
            }
        }
        if ($stmt->kind === ast\AST_FOREACH) {
            // @phan-suppress-next-line PhanUndeclaredProperty read in visitForeach
            $stmt->phan_inline_vars = $loop_vars;
        }
        return [$context, $after, $pending];
    }

    /**
     * @return array<string,true> the names of the variables assigned by the statement $stmt
     * (`$x = ...`, `[$a, $b] = ...`, `$x .= ...`, `foreach (... as $k => $v)`, `static $x`, `global $x`)
     */
    private static function getVariablesAssignedByStatement(Node $stmt): array
    {
        $result = [];
        switch ($stmt->kind) {
            case ast\AST_ASSIGN:
            case ast\AST_ASSIGN_REF:
                // Also handle chained assignments: `$a = $b = expr;`
                do {
                    self::addAssignedVariables($stmt->children['var'], $result);
                    $stmt = $stmt->children['expr'];
                } while ($stmt instanceof Node && ($stmt->kind === ast\AST_ASSIGN || $stmt->kind === ast\AST_ASSIGN_REF));
                break;
            case ast\AST_ASSIGN_OP:
            case ast\AST_STATIC:
            case ast\AST_GLOBAL:
                self::addAssignedVariables($stmt->children['var'], $result);
                break;
            case ast\AST_FOREACH:
                self::addAssignedVariables($stmt->children['value'], $result);
                self::addAssignedVariables($stmt->children['key'], $result);
                break;
        }
        return $result;
    }

    /**
     * @param array<string,true> $result
     */
    private static function addAssignedVariables(Node|float|int|null|string $node, array &$result): void
    {
        if (!$node instanceof Node) {
            return;
        }
        switch ($node->kind) {
            case ast\AST_VAR:
                $name = $node->children['name'];
                if (is_string($name)) {
                    $result[$name] = true;
                }
                return;
            case ast\AST_REF:
                self::addAssignedVariables($node->children['var'], $result);
                return;
            case ast\AST_ARRAY:
                foreach ($node->children as $elem) {
                    if ($elem instanceof Node) {
                        self::addAssignedVariables($elem->children['value'], $result);
                    }
                }
                return;
        }
    }

    /**
     * Sets the type of the variable $var_name in $context to the type in a statement-level (at)var tag.
     *
     * Unlike the `'(at)phan-var T $x'` string literal statement, this does not warn about undefined variables
     * (and only creates them in the global scope, e.g. for templates).
     */
    private static function applyInlineVar(Context $context, string $var_name, string $type_string, ?CodeBase $code_base = null): Context
    {
        try {
            // (The code base is used to report a misspelled pseudo-type such as `non-emtpy-string`)
            $type = UnionType::fromStringInContext($type_string, $context, Type::FROM_PHPDOC, $code_base);
        } catch (\Exception) {
            return $context;
        }
        if ($type->isEmpty()) {
            return $context;
        }
        $scope = $context->getScope();
        $exists = $scope->hasVariableWithName($var_name);
        if ($context->isInGlobalScope()) {
            if (!$exists && Variable::isHardcodedVariableInScopeWithName($var_name, true)) {
                return $context;
            }
            // In the global scope, the annotated variable (e.g. `$this` or `$user` in a template) is local to this file:
            // it is not added to the GlobalScope that is shared with the files that are analyzed after this one.
            self::$file_local_global_variables[$context->getFile()][$var_name] = true;
            if ($scope instanceof GlobalScope) {
                $scope = new TopLevelBranchScope($scope);
                $context = $context->withScope($scope);
            }
        } elseif (!$exists) {
            return $context;
        }
        if ($exists) {
            $variable = clone($scope->getVariableByName($var_name));
            if ($variable instanceof GlobalVariable) {
                // `global $x;`: the annotation is for this alias of the global (for the rest of this function or file).
                // Don't change the type of the global that other functions and files see.
                $variable->setLocalUnionType($type);
            } else {
                $variable->setUnionType($type);
            }
        } else {
            $variable = new Variable($context, $var_name, $type, 0);
        }
        $context->addScopeVariable($variable);
        return $context;
    }

    /**
     * Forget which variables of the global scope of $file_path were set by statement-level (at)var tags.
     * Called before each analysis of the file (the daemon and the language server analyze a file again after edits).
     */
    public static function forgetFileLocalGlobalVariables(string $file_path): void
    {
        unset(self::$file_local_global_variables[$file_path]);
    }

    /**
     * @var array<string,array<string,true>> the variables of the global scope of a file that a statement-level (at)var tag set,
     * which are kept local to that file (see flattenBranchScopeIntoGlobalScope())
     */
    private static $file_local_global_variables = [];

    /**
     * For non-special nodes, we propagate the context and scope
     * from the parent, through the children and return the
     * modified scope,
     *
     *          │
     *          ▼
     *       ┌──●
     *       │
     *       ●──●──●
     *             │
     *          ●──┘
     *          │
     *          ▼
     *
     * @param Node $node
     * An AST node we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after visiting the node
     */
    public function visit(Node $node): Context
    {
        $context = $this->context;
        $context->setLineNumberStart($node->lineno);

        // Visit the given node populating the code base
        // with anything we learn and get a new context
        // indicating the state of the world within the
        // given node
        $context = (new PreOrderAnalysisVisitor(
            $this->code_base,
            $context
        ))->{Element::VISIT_LOOKUP_TABLE[$node->kind] ?? 'handleMissingNodeKind'}($node);

        // Let any configured plugins do a pre-order
        // analysis of the node.
        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );

        // With a context that is inside of the node passed
        // to this method, we analyze all children of the
        // node.
        foreach ($node->children as $child_node) {
            // Skip any non Node children.
            if (!($child_node instanceof Node)) {
                continue;
            }

            // Step into each child node and get an
            // updated context for the node
            $updated_context = $this->analyzeAndGetUpdatedContext($context, $node, $child_node);

            // Don't propagate the internal scope of closures, arrow functions, functions, methods,
            // or classes to subsequent sibling children. These are "closed contexts" whose internal
            // state should not leak out. For other children, propagate the context so that subsequent
            // children can see variables defined earlier.
            if (!isset(self::CLOSED_SCOPE_KINDS[$child_node->kind])) {
                $context = $updated_context;
            }
        }

        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * Visit a node with kind `\ast\AST_STATIC_CALL`.
     *
     * In `parent::$prop::get()` and `parent::$prop::set($value)` in a property hook,
     * `parent::$prop` is not an access to a static property, so only the arguments are analyzed.
     */
    public function visitStaticCall(Node $node): Context
    {
        if (!ParentPropertyHookCall::isParentHookCall($this->context, $node)) {
            return $this->visit($node);
        }
        $context = $this->context;
        $context->setLineNumberStart($node->lineno);
        $context = $this->preOrderAnalyze($context, $node);
        $args_node = $node->children['args'];
        if ($args_node instanceof Node) {
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $args_node);
        }
        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * Visit a node with kind `\ast\AST_STATIC` (`static $var = initializer;`).
     *
     * The initializer only runs on the first call. In PHP 8.3+ it can be any expression,
     * so the changes it makes to other variables (e.g. `static $a = ($b = 1);`) are merged with the context where it was skipped.
     */
    public function visitStatic(Node $node): Context
    {
        $default = $node->children['default'];
        if (!($default instanceof Node) || ParseVisitor::isConstExpr($default, ParseVisitor::CONSTANT_EXPRESSION_IN_STATIC_VARIABLE)) {
            return $this->visit($node);
        }
        $context = $this->context;
        $context->setLineNumberStart($node->lineno);
        $context = (new PreOrderAnalysisVisitor($this->code_base, $context))->visitStatic($node);
        ConfigPluginSet::instance()->preAnalyzeNode($this->code_base, $context, $node);

        $var_node = $node->children['var'];
        if ($var_node instanceof Node) {
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $var_node);
        }
        // Infer the type of the static variable where the initializer ran (e.g. `static $a = [$b = 1, $b];`),
        // then merge the other variables with the context where it was skipped.
        $context_after_initializer = $this->analyzeAndGetUpdatedContext($context->withClonedScope(), $node, $default);
        $context_after_initializer = $this->postOrderAnalyze($context_after_initializer, $node);
        $context = (new ContextMergeVisitor($context, [$context, $context_after_initializer], $this->code_base))->combineChildContextList();
        $var_name = $var_node instanceof Node ? $var_node->children['name'] : null;
        if (\is_string($var_name) && $context_after_initializer->getScope()->hasVariableWithName($var_name)) {
            // The static variable is defined in both cases.
            $context->addScopeVariable($context_after_initializer->getScope()->getVariableByName($var_name));
        }
        return $context;
    }

    /**
     * This is an abstraction for getting a new, updated context for a child node.
     *
     * Effectively the same as (new BlockAnalysisVisitor(..., $context, $node, ...)child_node))
     * but is much less repetitive and verbose, and slightly more efficient.
     *
     * @param Context $context - The original context for $node, before analyzing $child_node
     *
     * @param Node $node - The parent node of $child_node
     *
     * @param Node $child_node - The node which will be analyzed to create the updated context.
     *
     * @return Context (The unmodified $context, or a different Context instance with modifications)
     *
     * @suppress PhanPluginCanUseReturnType
     * NOTE: This is called extremely frequently, so the real signature types were omitted for performance.
     */
    private function analyzeAndGetUpdatedContext(Context $context, Node $node, Node $child_node)
    {
        // Modify the original object instead of creating a new BlockAnalysisVisitor.
        // this is slightly more efficient, especially if a large number of unchanged parameters would exist.
        $old_context = $this->context;
        $this->context = $context;
        $this->parent_node_list[] = $node;
        try {
            return $this->{Element::VISIT_LOOKUP_TABLE[$child_node->kind] ?? 'handleMissingNodeKind'}($child_node);
        } finally {
            $this->context = $old_context;
            \array_pop($this->parent_node_list);
        }
    }

    /**
     * Analyzes code that cannot run on any targeted PHP version (see PHPVersionGuard) without reporting issues.
     * The code is still analyzed so that the elements it uses are counted as referenced.
     */
    private function analyzeAndGetUpdatedContextHidingIssues(Context $context, Node $node, Node $child_node): Context
    {
        $was_hiding_issues = Issue::$is_hiding_issues;
        Issue::$is_hiding_issues = true;
        try {
            return $this->analyzeAndGetUpdatedContext($context, $node, $child_node);
        } finally {
            Issue::$is_hiding_issues = $was_hiding_issues;
        }
    }

    /**
     * For "for loop" nodes, we analyze the components in the following order as a heuristic:
     *
     * 1. propagate the context and scope from the parent,
     * 2. Update the scope with the initializer of the loop,
     * 3. Update the scope with the side effects (e.g. assignments) of the condition of the loop
     * 4. Update the scope with the child statements both inside and outside the loop (ignoring branches which will continue/break),
     * 5. Update the scope with the statement evaluated after the loop
     *
     * Then, Phan returns the context with the modified scope.
     *
     * TODO: merge the contexts together, for better analysis of possibly undefined variables
     *
     *               │
     *        cond   ▼
     *   ●──────●────● init
     *   │
     *   │         (TODO: merge contexts instead)
     *   ●──●──▶●
     *   stmts  │
     *          │
     *          ● 'loop' child node (after inner statements)
     *          │
     *          ▼
     *
     * Note: Loop analysis uses heuristics for performance and simplicity.
     * If we analyzed the stmts of the inner loop body another time,
     * we might discover even more possible types of input/resulting variables.
     *
     * Current limitations:
     *
     * - contexts from individual break/continue stmts aren't merged
     * - contexts from individual break/continue stmts aren't merged
     *
     * @param Node $node
     * An AST node (for a for loop) we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after visiting the node
     *
     * @suppress PhanUndeclaredProperty
     * TODO: Add similar handling (e.g. of possibility of 0 iterations) for foreach
     */
    public function visitFor(Node $node): Context
    {
        $context = $this->context->withLineNumberStart(
            $node->lineno
        );

        // Let any configured plugins do a pre-order
        // analysis of the node.
        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );

        $init_node = $node->children['init'];
        if ($init_node instanceof Node) {
            $context = $this->analyzeAndGetUpdatedContext(
                $context->withLineNumberStart($init_node->lineno),
                $node,
                $init_node
            );
        }
        $context = $context->withEnterLoop($node);

        $condition_node = $node->children['cond'];
        if ($condition_node instanceof Node) {
            $this->parent_node_list[] = $node;
            $condition_subnode = false;
            try {
                // The typical case is `for (init; $x; loop) {}`
                // But `for (init; $x, $y; loop) {}` is rare but possible, which requires evaluating those in order.
                // Evaluate the list of cond expressions in order.
                foreach ($condition_node->children as $condition_subnode) {
                    if ($condition_subnode instanceof Node) {
                        $context = $this->analyzeAndGetUpdatedContext(
                            $context->withLineNumberStart($condition_subnode->lineno),
                            $condition_node,
                            $condition_subnode
                        );
                    }
                }
            } finally {
                \array_pop($this->parent_node_list);
            }
            if ($condition_subnode instanceof Node) {
                // Analyze the cond expression for its side effects and the code it contains,
                // not the effect of the condition.
                // e.g. `while ($x = foo())`
                $context = $this->analyzeAndGetUpdatedContext(
                    $context->withLineNumberStart($condition_subnode->lineno),
                    $node,
                    $condition_subnode
                );
                if (!$this->context->isInGlobalScope() && !$this->context->isInLoop()) {
                    $condition_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $condition_subnode);
                    $always_iterates_at_least_once = !$condition_type->containsFalsey() && !$condition_type->isEmpty();
                } else {
                    $always_iterates_at_least_once = UnionTypeVisitor::checkCondUnconditionalTruthiness($condition_subnode);
                }
            } else {
                $always_iterates_at_least_once = (bool)$condition_subnode;
            }
        } else {
            $always_iterates_at_least_once = true;
        }
        if (!$always_iterates_at_least_once) {
            $always_iterates_at_least_once = self::isForConditionInitiallyTrue($init_node, $condition_node);
        }
        $this->removeLiteralTypesOfLoopCounters($context, $node);
        $original_context = $context;

        $stmts_node = $node->children['stmts'];
        if (!($stmts_node instanceof Node)) {
            throw new AssertionError('Expected php-ast to always return a statement list for ast\AST_FOR');
        }
        // Look to see if any proofs we do within the condition of the for
        // can say anything about types within the statement
        // list.
        // TODO: Distinguish between inner and outer context.
        //   E.g. `for (; $x = cond(); ) {}` will have truthy $x within the loop
        //   but falsey outside the loop, if there are no breaks.
        if ($condition_node instanceof Node) {
            $context = (new LoopConditionVisitor(
                $this->code_base,
                $context,
                $condition_node,
                false,
                BlockExitStatusChecker::willUnconditionallyProceed($stmts_node)
            ))->__invoke($condition_node);
        } elseif (Config::getValue('redundant_condition_detection')) {
            $condition_node ??= new Node(
                ast\AST_CONST,
                0,
                ['name' => new Node(ast\AST_NAME, ast\flags\NAME_NOT_FQ, ['name' => 'true'], $node->lineno)],
                $node->lineno
            );
            (new LoopConditionVisitor(
                $this->code_base,
                $context,
                $condition_node,
                false,
                BlockExitStatusChecker::willUnconditionallyProceed($stmts_node)
            ))->checkRedundantOrImpossibleTruthyCondition($condition_node, $context, null, false);
        }

        // Give plugins a chance to analyze the loop condition now
        ConfigPluginSet::instance()->analyzeLoopBeforeBody(
            $this->code_base,
            $context,
            $node
        );

        $context = $this->analyzeAndGetUpdatedContext(
            LoopCarriedVariables::addToContext(
                $context->withScope(
                    new BranchScope($context->getScope())
                )->withLineNumberStart($stmts_node->lineno),
                $node,
                [$stmts_node, $node->children['loop'], $condition_node]
            ),
            $node,
            $stmts_node
        );
        // Analyze the loop after analyzing the statements, in case it uses variables defined within the statements.
        $loop_node = $node->children['loop'];
        if ($loop_node instanceof Node) {
            $context = $this->analyzeAndGetUpdatedContext(
                $context->withLineNumberStart($loop_node->lineno),
                $node,
                $loop_node
            );
        }

        LoopCarriedVariables::reportReadsOfUnassigned($this->code_base, $node, $context);
        if (isset($node->phan_loop_contexts)) {
            // Combine contexts from continue/break statements within this for loop
            $context = (new ContextMergeVisitor($context, \array_merge([$context], $node->phan_loop_contexts), $this->code_base))->combineChildContextList();
            unset($node->phan_loop_contexts);
        }

        $context = $context->withExitLoop($node);
        if (!$always_iterates_at_least_once) {
            $context = (new ContextMergeVisitor($context, [$context, $original_context], $this->code_base))->combineChildContextList();
        }
        $context = LoopCarriedVariables::removeUnassignedFromContext($context);

        // Check if this is side effect free with the variable types inferred by analyzing the loop body (heuristic).
        if (Config::getValue('unused_variable_detection') &&
            InferPureSnippetVisitor::isSideEffectFreeSnippet($this->code_base, $context, $loop_node) &&
            InferPureSnippetVisitor::isSideEffectFreeSnippet($this->code_base, $context, $condition_node) &&
            InferPureSnippetVisitor::isSideEffectFreeSnippet($this->code_base, $context, $stmts_node)) {
            VariableTrackerVisitor::recordHasLoopBodyWithoutSideEffects($node);
        }

        // Now that we know all about our context (like what
        // 'self' means), we can analyze statements like
        // assignments and method calls.

        // When coming out of a scoped element, we pop the
        // context to be the incoming context. Otherwise,
        // we pass our new context up to our parent
        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * For "while loop" nodes, we analyze the components in the following order as a heuristic:
     * (This is pretty much the same as analyzing a for loop with the 'init' and 'loop' nodes left blank)
     *
     * 1. propagate the context and scope from the parent,
     * 2. Update the scope with the side effects (e.g. assignments) of the condition of the loop
     * 3. Update the scope with the child statements both inside and outside the loop (ignoring branches which will continue/break),
     *
     * Then, Phan returns the context with the modified scope.
     *
     * TODO: merge the contexts together, for better analysis of possibly undefined variables
     *
     * NOTE: "Do while" loops are just handled by visit(), Phan sees and analyzes 'stmts' before 'cond'.
     *
     *
     *          │
     *          ▼
     *   ●──────● cond
     *   │
     *   │         (TODO: merge contexts instead)
     *   ●──●──▶●
     *   stmts  │
     *          │
     *          │
     *          │
     *          ▼
     *
     * @param Node $node
     * An AST node (for a while loop) we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after visiting the node
     *
     * @suppress PhanUndeclaredProperty
     */
    public function visitWhile(Node $node): Context
    {
        $context = $this->context->withLineNumberStart(
            $node->lineno
        )->withEnterLoop($node);

        // Let any configured plugins do a pre-order
        // analysis of the node.
        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );

        $condition_node = $node->children['cond'];
        if ($condition_node instanceof Node) {
            // Analyze the cond expression for its side effects and the code it contains,
            // not the effect of the condition.
            // e.g. `while ($x = foo())`
            $context = $this->analyzeAndGetUpdatedContext(
                $context->withLineNumberStart($condition_node->lineno),
                $node,
                $condition_node
            );
            if (!$this->context->isInGlobalScope() && !$this->context->isInLoop()) {
                $condition_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $condition_node);
                $always_iterates_at_least_once = !$condition_type->containsFalsey() && !$condition_type->isEmpty();
            } else {
                $always_iterates_at_least_once = UnionTypeVisitor::checkCondUnconditionalTruthiness($condition_node);
            }
        } else {
            $always_iterates_at_least_once = (bool)$condition_node;
        }
        $original_context = $context;

        $stmts_node = $node->children['stmts'];
        if (!$stmts_node instanceof Node) {
            throw new AssertionError('Expected php-ast to always return an ast\AST_STMT_LIST for a while loop\'s statement list');
        }

        // Look to see if any proofs we do within the condition of the while
        // can say anything about types within the statement
        // list.
        // TODO: Distinguish between inner and outer context.
        //   E.g. `while ($x = cond()) {}` will have truthy $x within the loop
        //   but falsey outside the loop, if there are no breaks.
        if ($condition_node instanceof Node) {
            $context = (new LoopConditionVisitor(
                $this->code_base,
                $context,
                $condition_node,
                false,
                BlockExitStatusChecker::willUnconditionallyProceed($stmts_node)
            ))->__invoke($condition_node);
        } elseif (Config::getValue('redundant_condition_detection')) {
            (new LoopConditionVisitor(
                $this->code_base,
                $context,
                $condition_node,
                false,
                BlockExitStatusChecker::willUnconditionallyProceed($stmts_node)
            ))->checkRedundantOrImpossibleTruthyCondition($condition_node, $context, null, false);
        }

        // Give plugins a chance to analyze the loop condition now
        ConfigPluginSet::instance()->analyzeLoopBeforeBody(
            $this->code_base,
            $context,
            $node
        );

        $context = $this->analyzeAndGetUpdatedContext(
            LoopCarriedVariables::addToContext(
                $context->withScope(
                    new BranchScope($context->getScope())
                )->withLineNumberStart($stmts_node->lineno),
                $node,
                [$stmts_node, $condition_node]
            ),
            $node,
            $stmts_node
        );

        LoopCarriedVariables::reportReadsOfUnassigned($this->code_base, $node, $context);
        if (isset($node->phan_loop_contexts)) {
            // Combine contexts from continue/break statements within this while loop
            $context = (new ContextMergeVisitor($context, \array_merge([$context], $node->phan_loop_contexts), $this->code_base))->combineChildContextList();
            unset($node->phan_loop_contexts);
        }

        $context = $context->withExitLoop($node);
        if (!$always_iterates_at_least_once) {
            $context = (new ContextMergeVisitor($context, [$context, $original_context], $this->code_base))->combineChildContextList();
        }
        $context = LoopCarriedVariables::removeUnassignedFromContext($context);

        // Check if this is side effect free with the variable types inferred by analyzing the loop body (heuristic).
        if (Config::getValue('unused_variable_detection') &&
            InferPureSnippetVisitor::isSideEffectFreeSnippet($this->code_base, $context, $node)) {
            VariableTrackerVisitor::recordHasLoopBodyWithoutSideEffects($node);
        }

        // Now that we know all about our context (like what
        // 'self' means), we can analyze statements like
        // assignments and method calls.

        // When coming out of a scoped element, we pop the
        // context to be the incoming context. Otherwise,
        // we pass our new context up to our parent
        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * Returns true for `for ($i = 0; $i < 4; ...)`: the only init expression assigns a number literal to a variable,
     * and the only condition compares that variable with a number literal, which is true for the initial value.
     * The body of such a loop runs at least once.
     *
     * @param Node|string|int|float|null $init_node
     * @param Node|string|int|float|null $condition_node
     */
    private static function isForConditionInitiallyTrue(Node|float|int|null|string $init_node, Node|float|int|null|string $condition_node): bool
    {
        if (!$init_node instanceof Node || !$condition_node instanceof Node ||
            \count($init_node->children) !== 1 || \count($condition_node->children) !== 1) {
            return false;
        }
        $assign = $init_node->children[0];
        $cond = $condition_node->children[0];
        if (!$assign instanceof Node || $assign->kind !== ast\AST_ASSIGN || !$cond instanceof Node || $cond->kind !== ast\AST_BINARY_OP) {
            return false;
        }
        $var = $assign->children['var'];
        $value = $assign->children['expr'];
        if (!$var instanceof Node || $var->kind !== ast\AST_VAR || !\is_string($var_name = $var->children['name']) || !(\is_int($value) || \is_float($value))) {
            return false;
        }
        // If the variable is a reference to a typed property, the assignment converts the value to the type of the property.
        // Only a whole number that a float represents exactly has the same value as an int, a float and a string:
        // 1.5 would be stored as 1 in an int property, and 2**53 + 1 as 2**53 in a float property.
        if ($value < -9007199254740992 || $value > 9007199254740992 || (\is_float($value) && $value != (int)$value)) {
            return false;
        }
        $left = $cond->children['left'];
        $right = $cond->children['right'];
        if ($left instanceof Node && $left->kind === ast\AST_VAR && $left->children['name'] === $var_name) {
            $left = $value;
        } elseif ($right instanceof Node && $right->kind === ast\AST_VAR && $right->children['name'] === $var_name) {
            $right = $value;
        } else {
            return false;
        }
        if (!(\is_int($left) || \is_float($left)) || !(\is_int($right) || \is_float($right))) {
            return false;
        }
        return match ($cond->flags) {
            ast\flags\BINARY_IS_SMALLER => $left < $right,
            ast\flags\BINARY_IS_SMALLER_OR_EQUAL => $left <= $right,
            ast\flags\BINARY_IS_GREATER => $left > $right,
            ast\flags\BINARY_IS_GREATER_OR_EQUAL => $left >= $right,
            ast\flags\BINARY_IS_EQUAL => $left == $right,
            ast\flags\BINARY_IS_NOT_EQUAL => $left != $right,
            // (Not `===`, and `!==` only when the values differ: if the variable is a reference to a typed property,
            // the assignment may convert the value, e.g. 0 to 0.0, which changes the result of an identity comparison.)
            ast\flags\BINARY_IS_NOT_IDENTICAL => $left != $right,
            default => false,
        };
    }

    /**
     * Heuristic: Loops such as for ($i = 0; ...; ++$i) may execute multiple times, so
     * loop counters should not keep literal real types across iterations.
     *
     * @param Node $node a node of kind ast\AST_FOR
     */
    private function removeLiteralTypesOfLoopCounters(Context $context, Node $node): void
    {
        $loop_expr = $node->children['loop'] ?? null;
        if (!($loop_expr instanceof Node)) {
            return;
        }
        $var_names = $this->collectLoopCounterVariableNames($loop_expr);
        if (!$var_names) {
            return;
        }
        $scope = $context->getScope();
        foreach ($var_names as $var_name => $_) {
            if (!$scope->hasVariableWithName($var_name)) {
                continue;
            }
            $variable = clone $scope->getVariableByName($var_name);
            $new_type = $variable->getUnionType()->asNonLiteralType();
            if ($new_type->isEqualTo($variable->getUnionType())) {
                continue;
            }
            $variable->setUnionType($new_type);
            $context->addScopeVariable($variable);
        }
    }

    /**
     * @param Node|string|int|float|null $loop_expr
     * @return array<string,bool>
     */
    private function collectLoopCounterVariableNames(Node|float|int|null|string $loop_expr): array
    {
        if (!($loop_expr instanceof Node)) {
            return [];
        }
        switch ($loop_expr->kind) {
            case ast\AST_EXPR_LIST:
                $result = [];
                foreach ($loop_expr->children as $child_node) {
                    $result += $this->collectLoopCounterVariableNames($child_node);
                }
                return $result;
            case ast\AST_ASSIGN:
            case ast\AST_ASSIGN_OP:
                $var_names = $this->extractLoopVarName($loop_expr->children['var']);
                $result = [];
                foreach ($var_names as $var_name) {
                    $result[$var_name] = true;
                }
                $expr = $loop_expr->children['expr'] ?? null;
                if ($expr instanceof Node) {
                    $result += $this->collectLoopCounterVariableNames($expr);
                }
                return $result;
            case ast\AST_PRE_INC:
            case ast\AST_POST_INC:
            case ast\AST_PRE_DEC:
            case ast\AST_POST_DEC:
                $result = [];
                foreach ($this->extractLoopVarName($loop_expr->children['var']) as $var_name) {
                    $result[$var_name] = true;
                }
                return $result;
        }

        return [];
    }

    /**
     * @param Node|string|int|float|null $node
     * @return list<string>
     */
    private function extractLoopVarName(Node|float|int|null|string $node): array
    {
        if (!($node instanceof Node)) {
            return [];
        }
        if ($node->kind === ast\AST_VAR) {
            $name = $node->children['name'];
            if (\is_string($name) && $name !== 'this' && $name !== '_') {
                return [$name];
            }
            return [];
        }
        if ($node->kind === ast\AST_ARRAY) {
            $result = [];
            foreach ($node->children as $child) {
                if ($child instanceof Node) {
                    $result = \array_merge($result, $this->extractLoopVarName($child));
                }
            }
            return $result;
        }
        return [];
    }

    /**
     * For "foreach loop" nodes, we analyze the loop variables,
     * then analyze the statements in a different scope (e.g. BranchScope when there may be 0 iterations)
     *
     * @param Node $node a node of type ast\AST_FOREACH
     * @throws NodeException
     * @suppress PhanUndeclaredProperty
     */
    public function visitForeach(Node $node): Context
    {
        $code_base = $this->code_base;
        $context = $this->context;
        $context->setLineNumberStart($node->lineno);

        $expr_node = $node->children['expr'];

        $has_at_least_one_iteration = false;
        // The iterable is analyzed below, which reports the undeclared functions it calls (unless they are guarded by function_exists())
        $old_is_inferring = ContextNode::$is_inferring_type_before_analysis;
        ContextNode::$is_inferring_type_before_analysis = true;
        try {
            $expression_union_type = UnionTypeVisitor::unionTypeFromNode(
                $code_base,
                $context,
                $expr_node
            )->withStaticResolvedInContext($context);

            if ($expr_node instanceof Node) {
                if ($expr_node->kind === ast\AST_ARRAY) {
                    // e.g. foreach ([1, 2] as $value) has at least one
                    $has_at_least_one_iteration = \count($expr_node->children) > 0;
                } else {
                    // e.g. look up global constants and class constants.
                    // TODO: Handle non-empty-array, etc.
                    $union_type = UnionTypeVisitor::unionTypeFromNode($code_base, $this->context, $expr_node);
                    $has_at_least_one_iteration = !$union_type->containsFalsey() && !$union_type->isEmpty() &&
                        !$union_type->hasTypeMatchingCallback(static function (Type $type): bool {
                            return !$type instanceof ArrayType;
                        });
                }
            }
        } finally {
            ContextNode::$is_inferring_type_before_analysis = $old_is_inferring;
        }

        // Check the expression type to make sure it's
        // something we can iterate over
        $this->checkCanIterate($expression_union_type, $node);

        $expr_node = $node->children['expr'];
        if ($expr_node instanceof Node) {
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $expr_node);
        }

        // Let any configured plugins do a pre-order
        // analysis of the node.
        ConfigPluginSet::instance()->preAnalyzeNode(
            $code_base,
            $context,
            $node
        );

        // PreOrderAnalysisVisitor is not used, to avoid issues analyzing edge cases such as `foreach ($x->method() as $x)`

        // Analyze the context inside the loop. The keys/values would not get created in the outer scope if the iterable expression was empty.
        if ($has_at_least_one_iteration) {
            $context_inside_loop_start = $context;
        } else {
            $context_inside_loop_start = $context->withScope(new BranchScope($context->getScope()));
        }

        // withEnterLoop and withExitLoop must get called on the same Scope,
        // so that the deferred callbacks get called.
        $context_inside_loop_start = $context_inside_loop_start->withEnterLoop($node);

        // Add types of the key and value expressions,
        // and check for errors in the foreach expression
        $inner_context = $this->analyzeForeachIteration($context_inside_loop_start, $expression_union_type, $node);

        $value_node = $node->children['value'];
        if ($value_node instanceof Node) {
            // (`foreach ($values as $x->prop)`: analyzeForeachIteration() assigned the type of the elements to the property)
            if ($value_node->kind === ast\AST_REF) {
                // `foreach ($x->prop as &$value)`, or `foreach ($values as &$x->prop)`: the property is written through the reference
                $inner_context = PropertyWrites::withWrite($code_base, $inner_context, $value_node, PropertyWrites::WRITE_REFERENCE);
                $inner_context = PropertyWrites::withWrite($code_base, $inner_context, $expr_node, PropertyWrites::WRITE_CONTENTS);
            }
            $inner_context = $this->analyzeAndGetUpdatedContext($inner_context, $node, $value_node);
        }
        $key_node = $node->children['key'];
        if ($key_node instanceof Node) {
            $inner_context = $this->analyzeAndGetUpdatedContext($inner_context, $node, $key_node);
        }
        // Apply `/** (at)var T $value *\/` doc comments before the foreach statement to the key and value variables.
        // (set by applyInlineVarCommentsBeforeStatement)
        $inline_vars = $node->phan_inline_vars ?? null;
        if ($inline_vars) {
            foreach ($inline_vars as [$var_name, $type_string]) {
                $inner_context = self::applyInlineVar($inner_context, $var_name, $type_string, $this->code_base);
            }
        }

        // Give plugins a chance to analyze the loop condition now
        ConfigPluginSet::instance()->analyzeLoopBeforeBody(
            $code_base,
            $inner_context,
            $node
        );

        $stmts_node = $node->children['stmts'];
        if ($stmts_node instanceof Node) {
            $inner_context = $this->analyzeAndGetUpdatedContext(LoopCarriedVariables::addToContext($inner_context, $node, [$stmts_node]), $node, $stmts_node);
        }

        // TODO: Also warn about object types when iterating over that class should not have side effects
        if (Config::getValue('unused_variable_detection') &&
            !$expression_union_type->isEmpty() && !$expression_union_type->hasPossiblyObjectTypes() &&
            InferPureSnippetVisitor::isSideEffectFreeSnippet($this->code_base, $inner_context, $stmts_node) &&
            self::isLoopVariableWithoutSideEffects($key_node) &&
            self::isLoopVariableWithoutSideEffects($value_node)
        ) {
            VariableTrackerVisitor::recordHasLoopBodyWithoutSideEffects($node);
        }

        LoopCarriedVariables::reportReadsOfUnassigned($this->code_base, $node, $inner_context);
        if ($has_at_least_one_iteration) {
            $context = $inner_context;
            $context_list = [$inner_context];
            if (isset($node->phan_loop_contexts)) {
                $context_list = \array_merge($context_list, $node->phan_loop_contexts);
                // Combine contexts from continue/break statements within this foreach loop
                unset($node->phan_loop_contexts);
            }

            if (\count($context_list) >= 2) {
                $context = (new ContextMergeVisitor($context, $context_list, $this->code_base))->combineChildContextList();
            }
            // Perform deferred checks about the inside of the loop.
            $context = $context->withExitLoop($node);

            // This is the context after performing at least one iteration of the foreach loop.
        } else {
            // The states at the end of an iteration: at the end of the body, and at continue and break statements
            $iteration_end_context_list = [$inner_context];
            if (isset($node->phan_loop_contexts)) {
                $iteration_end_context_list = \array_merge($iteration_end_context_list, $node->phan_loop_contexts);
                // Combine contexts from continue/break statements within this foreach loop
                unset($node->phan_loop_contexts);
            }
            // Perform deferred checks about the inside of the loop.
            // Here, this combines the states of the inner loop (but not the outer loop) to avoid some types of false positives
            // such as undeclared variable warnings. (imperfect heuristic but works well for most uses)
            (new ContextMergeVisitor($context_inside_loop_start, \array_merge([$context_inside_loop_start], $iteration_end_context_list), $this->code_base))
                ->combineChildContextList()
                ->withExitLoop($node);

            // After the loop, the state is the one before the loop (no iterations) or one at the end of an iteration.
            // (Not the state at the start of the body, $context_inside_loop_start: the statements of the body change its scope in place, e.g. with an assignment)
            $context_list = \array_merge([$context], $iteration_end_context_list);
            $context = (new ContextMergeVisitor($context, $context_list, $this->code_base))->combineChildContextList();
            // `foreach ($values as $x->prop)` when the loop may not run: the property has the value it had or one of the elements.
            $context = self::withNormalizedTypeOfLoopTargetProperty($code_base, $context, $value_node);
            $context = self::withNormalizedTypeOfLoopTargetProperty($code_base, $context, $key_node);
        }
        $context = LoopCarriedVariables::removeUnassignedFromContext($context);

        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * After a loop that may not run, with `$x->prop`, `$this->prop` or a static property as its key or value: the type of the property merged from the branches
     * (`'x'|?string`) is normalized (`?'x'|?string`), so that a non-null member does not hide that the property may be null.
     * (Also for the elements of `[$x->a, $x->b]` and for `$x->prop[]`.) A target through a receiver that is not tracked (`$list[0]->prop`,
     * `${$name}->prop`) is left to the assignment in the loop, which widened the receivers that may be the same object.
     * For other targets that are properties (`$x->$name` with a name that is not known, a static property that is not known),
     * what was inferred for them is forgotten.
     */
    private static function withNormalizedTypeOfLoopTargetProperty(CodeBase $code_base, Context $context, Node|string|int|float|null $node): Context
    {
        if (!$node instanceof Node || $node->kind === ast\AST_VAR) {
            return $context;
        }
        if ($node->kind === ast\AST_ARRAY) {
            foreach ($node->children as $elem) {
                if ($elem instanceof Node) {
                    $context = self::withNormalizedTypeOfLoopTargetProperty($code_base, $context, $elem->children['value'] ?? null);
                }
            }
            return $context;
        }
        // `foreach ($values as $x->prop[])`: the assignment of each element to the offset was recorded as a write inside `$x->prop`
        while ($node->kind === ast\AST_DIM) {
            $container = $node->children['expr'];
            if (!$container instanceof Node) {
                break;
            }
            $node = $container;
        }
        $expr = $node->children['expr'] ?? null;
        $property_name = $node->children['prop'] ?? null;
        if ($node->kind === ast\AST_PROP && $property_name instanceof Node) {
            // `$x->$name` with a name that is a known string
            $property_name = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $property_name)->asSingleScalarValueOrNull();
        }
        if ($node->kind === ast\AST_PROP && $expr instanceof Node && \is_string($property_name)) {
            // (A variable, or a property that is a receiver, `$this->a->prop`: see PropertyWrites::getReceiverKey())
            $variable_name = PropertyWrites::getReceiverKey($code_base, $context, $expr);
            if ($variable_name === 'this') {
                $type = $context->getThisPropertyIfOverridden($property_name);
                return $type !== null ? $context->withThisPropertySetToTypeByName($property_name, $type->asNormalizedTypes()) : $context;
            }
            if ($variable_name !== null) {
                $type = $context->getVariablePropertyIfOverridden($variable_name, $property_name);
                return $type !== null ? $context->withVariablePropertySetToTypeByName($variable_name, $property_name, $type->asNormalizedTypes()) : $context;
            }
            // A receiver that is not tracked: nothing is inferred for the target itself, and the assignment in the loop already widened
            // the receivers that may be the same object. A read normalizes their merged types (Context::getVariablePropertyIfOverridden(),
            // getThisPropertyIfOverridden())
            return $context;
        }
        if ($node->kind === ast\AST_STATIC_PROP) {
            $key = PropertyWrites::getStaticPropertyKey($code_base, $context, $node);
            if ($key !== null) {
                $is_possibly_undefined = false;
                $type = $context->getStaticPropertyIfOverridden($key, $is_possibly_undefined);
                // (When the property has no inferred type on the branch where the loop does not run, a read combines it with the declared type.)
                return $type !== null && !$is_possibly_undefined ? $context->withStaticPropertySetToTypeByName($key, $type->asNormalizedTypes()) : $context;
            }
        }
        return PropertyWrites::withWrite($code_base, $context, $node, PropertyWrites::WRITE_FORGET);
    }

    /**
     * @param Node|string|int|float|null $node
     *
     * Returns true if this is probably a loop variable without side effects
     * (e.g. not a reference, not modifying properties, etc)
     */
    private static function isLoopVariableWithoutSideEffects(Node|float|int|null|string $node): bool
    {
        if (!$node instanceof Node) {
            return true;
        }
        switch ($node->kind) {
            case ast\AST_VAR:
                return is_string($node->children['name']);
            case ast\AST_ARRAY:
            case ast\AST_ARRAY_ELEM:
                foreach ($node->children as $child_node) {
                    if (!self::isLoopVariableWithoutSideEffects($child_node)) {
                        return false;
                    }
                }
                return true;
            default:
                return ParseVisitor::isConstExpr($node, ParseVisitor::CONSTANT_EXPRESSION_FORBID_NEW_EXPRESSION);
        }
    }

    /**
     * @param UnionType $union_type the type of $node->children['expr']
     * @param Node $node a node of kind AST_FOREACH
     */
    private function checkCanIterate(UnionType $union_type, Node $node): void
    {
        if ($union_type->isEmpty()) {
            return;
        }
        if (!$union_type->hasPossiblyObjectTypes() && !$union_type->hasIterable($this->code_base)) {
            $this->emitIssue(
                Issue::TypeMismatchForeach,
                $node->children['expr']->lineno ?? $node->lineno,
                (string)$union_type
            );
            return;
        }
        $has_object = false;
        foreach ($union_type->getTypeSet() as $type) {
            if (!$type->hasObjectWithKnownFQSEN()) {
                continue;
            }
            try {
                // e.g. don't warn about ArrayObject&CustomInterface because the expanded type set includes Traversable
                if ($type->isTraversable($this->code_base)) {
                    continue;
                }
            } catch (RecursionDepthException) {
            }
            $this->warnAboutNonTraversableType($node, $type);
            $has_object = true;
        }
        if ($has_object) {
            return;
        }
        if (self::isEmptyIterable($union_type)) {
            RedundantCondition::emitInstance(
                $node->children['expr'],
                $this->code_base,
                (clone $this->context)->withLineNumberStart($node->children['expr']->lineno ?? $node->lineno),
                Issue::EmptyForeach,
                [(string)$union_type],
                Closure::fromCallable([self::class, 'isEmptyIterable'])
            );
        }
        if (self::isDefinitelyNotObject($union_type)) {
            if (!($node->children['stmts']->children ?? null)) {
                // Check if the 'as' clause has side effects (assignments to properties/array elements)
                // If so, don't warn about empty body - the foreach has a purpose
                if (!self::foreachHasSideEffectsInAsClause($node)) {
                    RedundantCondition::emitInstance(
                        $node->children['expr'],
                        $this->code_base,
                        (clone $this->context)->withLineNumberStart($node->children['expr']->lineno ?? $node->lineno),
                        Issue::EmptyForeachBody,
                        [(string)$union_type],
                        Closure::fromCallable([self::class, 'isDefinitelyNotObject'])
                    );
                }
            }
        }
    }

    private static function isDefinitelyNotObject(UnionType $type): bool
    {
        $type_set = $type->getRealTypeSet();
        if (!$type_set) {
            return false;
        }
        foreach ($type_set as $type) {
            if ($type->isPossiblyObject()) {
                return false;
            }
        }
        return true;
    }

    /**
     * Check if a foreach loop has side effects in its 'as' clause.
     * Returns true if the value or key are assigned to properties, array elements, etc.
     * Array destructuring like [$a, $b] is NOT considered a side effect (assigns to local vars).
     */
    private static function foreachHasSideEffectsInAsClause(Node $node): bool
    {
        // Check the value assignment
        $value = $node->children['value'];
        if (self::assignmentTargetHasSideEffects($value)) {
            return true;
        }

        // Check the key assignment (if present)
        $key = $node->children['key'];
        if (self::assignmentTargetHasSideEffects($key)) {
            return true;
        }

        return false;
    }

    /**
     * Check if an assignment target in a foreach has side effects.
     * Returns true for property/array element assignments, false for simple variables.
     * For array destructuring, recursively checks if any element has side effects.
     */
    private static function assignmentTargetHasSideEffects(Node|string|int|float|null $target): bool
    {
        if (!$target instanceof Node) {
            return false;
        }

        switch ($target->kind) {
            case ast\AST_VAR:
                // Simple variable - no external side effects
                return false;
            case ast\AST_REF:
                // Iterating by reference turns each element of the iterated array into a reference,
                // which is observable later (e.g. when the array is spread into a call with by-reference parameters).
                return true;

            case ast\AST_ARRAY:
            case ast\AST_LIST:
                // Array destructuring - check if any element has side effects
                foreach ($target->children as $elem) {
                    if (!$elem instanceof Node) {
                        continue;
                    }
                    // AST_ARRAY_ELEM has 'value' child with the actual assignment target
                    $elem_value = $elem->children['value'] ?? null;
                    if (self::assignmentTargetHasSideEffects($elem_value)) {
                        return true;
                    }
                }
                return false;

            case ast\AST_PROP:
            case ast\AST_STATIC_PROP:
            case ast\AST_DIM:
                // Property or array element assignment - has side effects
                return true;

            default:
                // Other node types - conservatively assume side effects
                return true;
        }
    }

    /**
     * Returns true if there is at least one iterable type,
     * no object types, and that iterable type is the empty array shape.
     */
    public static function isEmptyIterable(UnionType $union_type): bool
    {
        $has_iterable_types = false;
        foreach ($union_type->getRealTypeSet() as $type) {
            if ($type->isPossiblyObject()) {
                return false;
            }
            if (!$type instanceof IterableType) {
                continue;
            }
            if ($type->isPossiblyTruthy()) {
                // This has possibly non-empty iterable types.
                // We only track emptiness of array shapes.
                return false;
            }
            $has_iterable_types = true;
        }
        return $has_iterable_types;
    }

    private function warnAboutNonTraversableType(Node $node, Type $type): void
    {
        // @phan-suppress-next-line PhanPluginUseReturnValueKnown
        $type->anyTypePartsMatchCallback(function (Type $part) use ($node, $type): bool {
            if (!$part->isObjectWithKnownFQSEN()) {
                return false;
            }
            $fqsen = FullyQualifiedClassName::fromType($part);
            if (!$this->code_base->hasClassWithFQSEN($fqsen)) {
                return true;
            }
            if (\in_array($fqsen->__toString(), ['\stdClass', '\Countable'], true)) {
                // stdClass is the only non-Traversable that I'm aware of that's commonly traversed over.
                // Countable as the only known interface is a common false positive. (`if (count(x)) {foreach...}`)
                return true;
            }
            $class = $this->code_base->getClassByFQSEN($fqsen);
            $status = $class->checkCanIterateFromContext(
                $this->code_base,
                $this->context
            );
            switch ($status) {
                case Clazz::CAN_ITERATE_STATUS_NO_ACCESSIBLE_PROPERTIES:
                    $issue = Issue::TypeNoAccessiblePropertiesForeach;
                    break;
                case Clazz::CAN_ITERATE_STATUS_NO_PROPERTIES:
                    $issue = Issue::TypeNoPropertiesForeach;
                    break;
                default:
                    $issue = Issue::TypeSuspiciousNonTraversableForeach;
                    break;
            }

            $this->emitIssue(
                $issue,
                $node->children['expr']->lineno ?? $node->lineno,
                $type
            );
            return true;
        });
    }

    private function analyzeForeachIteration(Context $context, UnionType $expression_union_type, Node $node): Context
    {
        $code_base = $this->code_base;
        $value_node = $node->children['value'];
        if ($value_node instanceof Node && !AssignmentVisitor::checkWriteToNullsafeChain($code_base, $context, $value_node)) {
            // should be a parse error when not a Node
            // Note: The array assign backwards compatibility check was removed as we now require PHP 8.1+
            // Note: array assignments are supported since we require PHP 8.1+

            $context = (new AssignmentVisitor(
                $code_base,
                $context,
                $value_node,
                $expression_union_type->iterableValueUnionType($code_base)
            ))->__invoke($value_node);
        }

        // If there's a key, make a variable out of that too
        $key_node = $node->children['key'];
        if ($key_node instanceof Node) {
            if ($key_node->kind === ast\AST_ARRAY) {
                $this->emitIssue(
                    Issue::InvalidNode,
                    $key_node->lineno,
                    "Can't use list() as a key element - aborting"
                );
            } elseif (!AssignmentVisitor::checkWriteToNullsafeChain($code_base, $context, $key_node)) {
                // If we see array<int,T> or array<string,T> and no other array types, we're reasonably sure the foreach key is an integer or a string, so set it.
                // For Traversable<Key, T> or iterable<Key, T>, return Key.
                $context = (new AssignmentVisitor(
                    $code_base,
                    $context,
                    $key_node,
                    $expression_union_type->iterableKeyUnionType($code_base)
                ))->__invoke($key_node);
            }
        }

        // Note that we're not creating a new scope, just
        // adding variables to the existing scope
        return $context;
    }



    /**
     * For "do-while loop" nodes of kind ast\AST_DO_WHILE, we analyze the 'stmts', 'cond' in order.
     * (right now, the statements are just analyzed without creating a BranchScope)
     *
     * @suppress PhanUndeclaredProperty
     */
    public function visitDoWhile(Node $node): Context
    {
        $context = $this->context;
        $context->setLineNumberStart($node->lineno);
        $context = $context->withEnterLoop($node);


        // Visit the given node populating the code base
        // with anything we learn and get a new context
        // indicating the state of the world within the
        // given node
        $context = (new PreOrderAnalysisVisitor(
            $this->code_base,
            $context
        ))->visitDoWhile($node);

        // Let any configured plugins do a pre-order
        // analysis of the node.
        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );

        // With a context that is inside of the node passed
        // to this method, we analyze all children of the
        // node.
        // (copied from visit(), this ensures plugins and other code get called)
        $stmts_node = $node->children['stmts'];
        if ($stmts_node instanceof Node) {
            $context = $this->analyzeAndGetUpdatedContext(LoopCarriedVariables::addToContext($context, $node, [$stmts_node, $node->children['cond']]), $node, $stmts_node);
        }
        $cond_node = $node->children['cond'];
        if ($cond_node instanceof Node) {
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $cond_node);
        }
        if (Config::getValue('redundant_condition_detection')) {
            // Analyze - don't warn about `do...while(true)` or `do...while(false)` because they might be a way to `break;` out of a group of statements
            (new LoopConditionVisitor(
                $this->code_base,
                $context,
                $cond_node,
                true,
                !$stmts_node || BlockExitStatusChecker::willUnconditionallyProceed($stmts_node)
            ))->checkRedundantOrImpossibleTruthyCondition($cond_node, $context, null, false);
        }

        LoopCarriedVariables::reportReadsOfUnassigned($this->code_base, $node, $context);
        if (isset($node->phan_loop_contexts)) {
            // Combine contexts from continue/break statements within this do-while loop
            $context = (new ContextMergeVisitor($context, \array_merge([$context], $node->phan_loop_contexts), $this->code_base))->combineChildContextList();
            unset($node->phan_loop_contexts);
        }
        $context = $context->withExitLoop($node);
        $context = LoopCarriedVariables::removeUnassignedFromContext($context);

        // Check if this is side effect free with the variable types inferred by analyzing the loop body (heuristic).
        if (Config::getValue('unused_variable_detection') &&
            InferPureSnippetVisitor::isSideEffectFreeSnippet($this->code_base, $context, $node)) {
            VariableTrackerVisitor::recordHasLoopBodyWithoutSideEffects($node);
        }

        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * Visit a declare block and analyze its statements
     *
     * @param Node $node
     * An AST node of type AST_DECLARE
     *
     * @return Context
     * The updated context after visiting the node
     */
    public function visitDeclare(Node $node): Context
    {
        // Start with the current context
        $context = $this->context;
        $context->setLineNumberStart($node->lineno);

        // Handle strict_types directive
        $declares = $node->children['declares'];
        if ($declares instanceof Node) {
            foreach ($declares->children as $elem) {
                if ($elem instanceof Node) {
                    ['name' => $name, 'value' => $value] = $elem->children;
                    if ('strict_types' === $name && \is_int($value)) {
                        $context = $context->withStrictTypes($value);
                    }
                }
            }
        }

        // Analyze the statements inside the declare block
        // Note: declare blocks do not create a new variable scope in PHP
        $stmts_node = $node->children['stmts'];
        if ($stmts_node instanceof Node) {
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $stmts_node);
        }

        return $context;
    }

    /**
     * @param Node $node
     * An AST node we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after visiting the node
     *
     * NOTE: This should never get called.
     */
    public function visitIfElem(Node $node): Context
    {
        $context = $this->context->withLineNumberStart(
            $node->lineno
        );

        // NOTE: This is different from other analysis visitors because analyzing 'cond' with `||` has side effects
        // after supporting `BlockAnalysisVisitor->visitBinaryOp()`
        // TODO: Calling analyzeAndGetUpdatedContext before preOrderAnalyze is a hack.

        // TODO: This is redundant and has worse knowledge of the specific types of blocks than ConditionVisitor does.
        // TODO: Implement a hybrid BlockAnalysisVisitor+ConditionVisitor that will do a better job of inferences and reducing false positives? (and reduce the redundant work)

        // E.g. the below code would update the context of BlockAnalysisVisitor in BlockAnalysisVisitor->visitBinaryOp()
        //
        //     if (!(is_string($x) || $x === null)) {}
        //
        // But we want to let BlockAnalysisVisitor modify the context for cases such as the below:
        //
        // $result = !($x instanceof User) || $x->meetsCondition()
        $condition_node = $node->children['cond'];
        if ($condition_node instanceof Node) {
            $context = $this->analyzeAndGetUpdatedContext(
                $context->withLineNumberStart($condition_node->lineno),
                $node,
                $condition_node
            );
        } elseif (Config::getValue('redundant_condition_detection')) {
            (new ConditionVisitor($this->code_base, $context))->checkRedundantOrImpossibleTruthyCondition($condition_node, $context, null, false);
        }

        $context = $this->preOrderAnalyze($context, $node);

        if ($stmts_node = $node->children['stmts']) {
            if ($stmts_node instanceof Node) {
                $context = $this->analyzeAndGetUpdatedContext(
                    $context->withScope(
                        new BranchScope($context->getScope())
                    )->withLineNumberStart($stmts_node->lineno),
                    $node,
                    $stmts_node
                );
            }
        }

        // Now that we know all about our context (like what
        // 'self' means), we can analyze statements like
        // assignments and method calls.

        // When coming out of a scoped element, we pop the
        // context to be the incoming context. Otherwise,
        // we pass our new context up to our parent
        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * For 'closed context' items (classes, methods, functions,
     * closures), we analyze children in the parent context, but
     * then return the parent context itself unmodified by the
     * children.
     *
     *           │
     *           ▼
     *        ┌──●────┐
     *        │       │
     *        ●──●──● │
     *           ┌────┘
     *           ●
     *           │
     *           ▼
     *
     * @param Node $node
     * An AST node we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after visiting the node
     */
    public function visitClosedContext(Node $node): Context
    {
        // Make a copy of the internal context so that we don't
        // leak any changes within the closed context to the
        // outer scope
        $context = $this->context;
        $context->setLineNumberStart($node->lineno);
        $context = $this->preOrderAnalyze(clone($context), $node);
        $quick_mode_function = ($node->kind === ast\AST_CLOSURE || $node->kind === ast\AST_ARROW_FUNC) ? $this->recordQuickModeFunctionNode($context, $node) : null;
        // The node of a class declaration, for the values its methods assign to properties (also in quick mode, which does not keep the nodes of methods)
        $class_fqsen = $node->kind === ast\AST_CLASS && $context->isInClassScope() ? $context->getClassFQSEN() : null;
        if ($class_fqsen) {
            AssignedPropertyIntersectionTypes::setClassNodeBeingAnalyzed($class_fqsen, $node);
        }
        try {
            $inner_context = $this->visitClosedContextInner($node, $context);
            if ($node->kind === ast\AST_CLOSURE) {
                $this->addClosureWritesToVariablesUsedByReference($node, $inner_context);
            }
            return $this->context;
        } finally {
            if ($quick_mode_function) {
                FallbackMethodTypesVisitor::setNodeBeingAnalyzed($quick_mode_function, null);
            }
            if ($class_fqsen) {
                AssignedPropertyIntersectionTypes::setClassNodeBeingAnalyzed($class_fqsen, null);
            }
        }
    }

    /**
     * In quick mode, records the node of the function, method or closure that $context is the scope of while it is analyzed,
     * which quick mode does not otherwise store (for the fallback types of variables, see FallbackMethodTypesVisitor).
     * @return ?FunctionInterface the function to forget the node of after the analysis
     */
    private function recordQuickModeFunctionNode(Context $context, Node $node): ?FunctionInterface
    {
        if (!Config::get_quick_mode() || !$context->isInFunctionLikeScope()) {
            return null;
        }
        try {
            $function = $context->getFunctionLikeInScope($this->code_base);
        } catch (\Exception) {
            return null;
        }
        if ($function->hasNode()) {
            return null;
        }
        FallbackMethodTypesVisitor::setNodeBeingAnalyzed($function, $node);
        return $function;
    }

    private function visitClosedContextInner(Node $node, Context $context): Context
    {

        // We collect all child context so that the
        // PostOrderAnalysisVisitor can optionally operate on
        // them
        $child_context_list = [];

        $child_context = $context;

        // With a context that is inside of the node passed
        // to this method, we analyze all children of the
        // node.
        foreach ($node->children as $child_node) {
            // Skip any non Node children.
            if (!($child_node instanceof Node)) {
                continue;
            }

            // Step into each child node and get an
            // updated context for the node
            $updated_context = $this->analyzeAndGetUpdatedContext($child_context, $node, $child_node);

            // Don't propagate the internal scope of closures, arrow functions, functions, methods,
            // or classes to sibling statements. These are "closed contexts" whose internal state
            // should not leak out. For other statements, propagate the context so that subsequent
            // statements can see variables defined earlier.
            if (!isset(self::CLOSED_SCOPE_KINDS[$child_node->kind])) {
                $child_context = $updated_context;
            }

            $child_context_list[] = $updated_context;
        }

        // For if statements, we need to merge the contexts
        // of all child context into a single scope based
        // on any possible branching structure
        $context = (new ContextMergeVisitor(
            $context,
            $child_context_list,
            $this->code_base
        ))->__invoke($node);

        $this->postOrderAnalyze($context, $node);

        // Return the context at the end of the closed context (the caller returns the initial context)
        return $context;
    }

    /**
     * A closure with `use (&$var)` may be called at any later point (or never), and it may change `$var` in the outer scope.
     * After the closure expression, `$var` has the types it had before and the types it has at the end of the body of the closure,
     * without literal values, if the body may modify it.
     * (Assignments on paths of the body that return early are not seen.)
     */
    private function addClosureWritesToVariablesUsedByReference(Node $node, Context $closure_context): void
    {
        $uses = $node->children['uses'];
        $stmts = $node->children['stmts'];
        if (!($uses instanceof Node) || !($stmts instanceof Node)) {
            return;
        }
        $outer_scope = $this->context->getScope();
        $closure_scope = $closure_context->getScope();
        $scan = null;
        foreach ($uses->children as $use) {
            if (!($use instanceof Node) || !($use->flags & ast\flags\CLOSURE_USE_REF)) {
                continue;
            }
            $name = $use->children['name'];
            if (!is_string($name) || $name === 'this' || !$outer_scope->hasVariableWithName($name)) {
                continue;
            }
            $variable = $outer_scope->getVariableByName($name);
            $union_type = $variable->getUnionType();
            if ($union_type->isEmpty()) {
                // The type is unknown (or `$name` was undefined and is null if the closure is not called): leave it unknown.
                continue;
            }
            $scan ??= VariableWriteScanner::scan($stmts, $closure_context, $this->code_base);
            if (isset($scan['unset'][$name]) || isset($scan['references'][$name])) {
                // After unset($name) or `$name =& $other`, the variable of the closure is no longer the captured variable,
                // and writes to it are not writes to the outer variable. (Any other reference to or from $name is not followed either.)
                continue;
            }
            if (!$scan['all'] && !isset($scan['written'][$name])) {
                $may_modify = false;
                foreach ($scan['calls'][$name] ?? [] as $call) {
                    if (!CorrelatedDefinedness::isCallSafeForArgument($call, $name, $closure_context, $this->code_base)) {
                        $may_modify = true;
                        break;
                    }
                }
                if (!$may_modify) {
                    // The closure only reads $name (also when it passes it by value to an internal function, e.g. count($name)).
                    continue;
                }
            }
            $variable = clone($variable);
            if ($closure_scope->hasVariableWithName($name)) {
                $closure_type = $closure_scope->getVariableByName($name)->getUnionType();
                // An unknown type in the closure makes the type unknown.
                $union_type = $closure_type->isEmpty() ? UnionType::empty() : $union_type->withUnionType($closure_type->withIsPossiblyUndefined(false));
            }
            $variable->setUnionType($union_type->asNonLiteralType()->eraseRealTypeSetRecursively());
            $this->context->addScopeVariable($variable);
        }
    }

    /**
     * @param Node $node
     * An AST node we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after visiting the node
     */
    public function visitSwitchList(Node $node): Context
    {
        // Make a copy of the internal context so that we don't
        // leak any changes within the closed context to the
        // outer scope
        $context = $this->context;
        $context->setLineNumberStart($node->lineno);
        $context = $this->preOrderAnalyze(clone($context), $node);

        $child_context_list = [];

        // TODO: Improve inferences in switch statements?
        // TODO: Behave differently if switch lists don't cover every case (e.g. if there is no default)
        $has_default = false;
        // parent_node_list should always end in AST_SWITCH
        // @phan-suppress-next-next-line PhanPossiblyUndeclaredProperty
        [$switch_variable_node, $switch_variable_condition, $switch_variable_negated_condition] = $this->createSwitchConditionAnalyzer(
            end($this->parent_node_list)->children['cond']
        );
        if (($switch_variable_condition || $switch_variable_negated_condition) && $switch_variable_node instanceof Node) {
            $switch_variable_cond_variable_set = RedundantCondition::getVariableSet($switch_variable_node);
        } else {
            $switch_variable_cond_variable_set = [];
        }
        $children = $node->children;
        if (\count($children) <= 1 && !isset($children[0]->children['cond'])) {
            $this->emitIssue(
                Issue::NoopSwitchCases,
                end($this->parent_node_list)->lineno ?? $node->lineno
            );
        }
        $fallthrough_context = $context;

        $previous_child_context = null;
        foreach ($node->children as $i => $child_node) {
            if (!$child_node instanceof Node) {
                throw new AssertionError("Switch case statement must be a node");
            }
            ['cond' => $case_cond_node, 'stmts' => $case_stmts_node] = $child_node->children;
            // Step into each child node and get an
            // updated context for the node

            try {
                $this->parent_node_list[] = $node;
                $fallthrough_context->withLineNumberStart($child_node->lineno);
                ConfigPluginSet::instance()->preAnalyzeNode(
                    $this->code_base,
                    $fallthrough_context,
                    $child_node
                );
                // Statements such as `case $x = 2;` should affect both the body of that case statements and following case statements.
                // Modify the $fallthrough_context.
                if ($case_cond_node instanceof Node) {
                    $fallthrough_context = $this->analyzeAndGetUpdatedContext($fallthrough_context, $child_node, $case_cond_node);
                }
                if ($previous_child_context instanceof Context) {
                    // The previous case statement fell through some of the time or all of the time.
                    $child_context = (new ContextMergeVisitor(
                        $previous_child_context,
                        [$previous_child_context, $fallthrough_context],
                        $this->code_base
                    ))->combineScopeList([$previous_child_context->getScope(), $fallthrough_context->getScope()]);
                } else {
                    // The previous case statement did not fall through, or does not exist.
                    $child_context = $fallthrough_context->withScope(clone($fallthrough_context->getScope()));
                }
                if ($case_cond_node !== null) {
                    if ($switch_variable_condition) {
                        // e.g. make sure to handle $x from `switch (true) { case $x instanceof stdClass: }` or `switch ($x)`
                        // Note that this won't properly combine types from `case $x = expr: case $x = expr2:` (latter would override former),
                        // but I don't expect to see that in reasonable code.
                        $variables_to_check = $switch_variable_cond_variable_set + RedundantCondition::getVariableSet($case_cond_node);
                        // Add the variable type from the above case statements, if it was possible for it to fall through
                        // TODO: Also support switch(get_class($variable))
                        $child_context = $switch_variable_condition($child_context, $case_cond_node);
                        foreach ($variables_to_check as $var_name) {
                            if ($previous_child_context !== null) {
                                $variable = $child_context->getScope()->getVariableByNameOrNull($var_name);
                                if ($variable) {
                                    $old_variable = $previous_child_context->getScope()->getVariableByNameOrNull($var_name);

                                    if ($old_variable) {
                                        $variable = clone($variable);
                                        $variable->setUnionType($variable->getUnionType()->withUnionType($old_variable->getUnionType()));
                                        $child_context->addScopeVariable($variable);
                                    }
                                }
                            }
                        }
                    }
                    if ($switch_variable_negated_condition) {
                        // e.g. make sure to handle $x from `switch (true) { case $x instanceof stdClass: }` or `switch ($x)`
                        // Note that this won't properly combine types from `case $x = expr: case $x = expr2:` (latter would override former),
                        // but I don't expect to see that in reasonable code.
                        $variables_to_check = $switch_variable_cond_variable_set + RedundantCondition::getVariableSet($case_cond_node);
                        foreach ($variables_to_check as $var_name) {
                            // Add the variable type that were ruled out by the above case statements, if it was possible for it to fall through
                            // TODO: Also support switch(get_class($variable))
                            $fallthrough_context = $switch_variable_negated_condition($fallthrough_context, $case_cond_node);
                        }
                    }
                } else {
                    foreach ($switch_variable_cond_variable_set as $var_name) {
                        // Add the variable types from the default to the
                        // TODO: Handle the default not being the last case statement
                        // TODO: Improve handling of possibly undefined variables
                        $variable = $child_context->getScope()->getVariableByNameOrNull($var_name);
                        if (!$variable) {
                            continue;
                        }
                        if ($previous_child_context) {
                            $old_variable = $previous_child_context->getScope()->getVariableByNameOrNull($var_name);

                            if ($old_variable) {
                                $variable = clone($variable);
                                $variable->setUnionType($variable->getUnionType()->withUnionType($old_variable->getUnionType()));
                                $child_context->addScopeVariable($variable);
                            }
                        }
                    }
                }

                if ($case_stmts_node instanceof Node) {
                    $child_context = $this->analyzeAndGetUpdatedContext($child_context, $child_node, $case_stmts_node);
                }
                ConfigPluginSet::instance()->postAnalyzeNode(
                    $this->code_base,
                    $fallthrough_context,
                    $child_node
                );
            } finally {
                \array_pop($this->parent_node_list);
            }


            if ($case_cond_node === null) {
                $has_default = true;
            }
            // We can improve analysis of `case` blocks by using
            // a BlockExitStatusChecker to avoid propagating invalid inferences.
            $stmts_node = $child_node->children['stmts'];
            // @phan-suppress-next-line PhanTypeMismatchArgumentNullable this is never null
            $block_exit_status = (new BlockExitStatusChecker())->__invoke($stmts_node);
            $this->recordContinueContextOfSwitchCase($child_context, $block_exit_status);
            // equivalent to !willUnconditionallyThrowOrReturn()
            if (($block_exit_status & ~BlockExitStatusChecker::STATUS_THROW_OR_RETURN_BITMASK)) {
                if ($block_exit_status & BlockExitStatusChecker::STATUS_PROCEED) {
                    $previous_child_context = $child_context;
                    if ($i === count($node->children) - 1) {
                        // last case falls through to end of switch, include the accumulated context once
                        $child_context_list[] = $child_context;
                    }
                } elseif (count($stmts_node->children ?? []) !== 0 || $i === count($node->children) - 1) {
                    // Skip over case statements that only ever throw or return or are empty in the middle of a fallthrough chain
                    $child_context_list[] = $child_context;
                    $previous_child_context = null;
                }
            } else {
                $previous_child_context = null;
            }
        }

        if (count($child_context_list) > 0) {
            if (!$has_default) {
                $child_context_list[] = $fallthrough_context;
            }
            if (count($child_context_list) >= 2) {
                // For case statements, we need to merge the contexts
                // of all child context into a single scope based
                // on any possible branching structure
                $context = (new ContextMergeVisitor(
                    $context,
                    $child_context_list,
                    $this->code_base
                ))->combineChildContextList();
            } else {
                $context = $child_context_list[0];
            }
        }

        return $this->postOrderAnalyze($context, $node);
    }

    private const NOOP_SWITCH_COND_ANALYZER = [null, null, null];

    /**
     * @return array{0:?Node, 1:?Closure(Context, mixed): Context, 2:?Closure(Context, mixed): Context}
     */
    private function createSwitchConditionAnalyzer(Node|float|int|string $switch_case_node): array
    {
        $switch_kind = ($switch_case_node->kind ?? null);
        try {
            if ($switch_kind === ast\AST_VAR) {
                $switch_variable = (new ConditionVisitor($this->code_base, $this->context))->getVariableFromScope($switch_case_node, $this->context);
                if (!$switch_variable) {
                    return self::NOOP_SWITCH_COND_ANALYZER;
                }
                return [
                    $switch_case_node,
                    /**
                     * @param Node|string|int|float $cond_node
                     */
                    function (Context $child_context, Node|float|int|string $cond_node) use ($switch_case_node): Context {
                        $visitor = new ConditionVisitor($this->code_base, $child_context);
                        return $visitor->updateVariableToBeEqual($switch_case_node, $cond_node, $child_context);
                    },
                    /**
                     * @param Node|string|int|float $cond_node
                     */
                    function (Context $child_context, Node|float|int|string $cond_node) use ($switch_case_node): Context {
                        $visitor = new ConditionVisitor($this->code_base, $child_context);
                        return $visitor->updateVariableToBeNotEqual($switch_case_node, $cond_node, $child_context);
                    },
                ];
            } elseif ($switch_kind === ast\AST_CALL) {
                $name = $switch_case_node->children['expr']->children['name'] ?? null;
                if (\is_string($name)) {
                    $name = \strtolower($name);
                    if ($name === 'get_class') {
                        $switch_variable_node = $switch_case_node->children['args']->children[0] ?? null;
                        if (!$switch_variable_node instanceof Node) {
                            return self::NOOP_SWITCH_COND_ANALYZER;
                        }
                        if ($switch_variable_node->kind !== ast\AST_VAR) {
                            return self::NOOP_SWITCH_COND_ANALYZER;
                        }
                        $switch_variable = (new ConditionVisitor($this->code_base, $this->context))->getVariableFromScope($switch_variable_node, $this->context);
                        if (!$switch_variable) {
                            return self::NOOP_SWITCH_COND_ANALYZER;
                        }
                        return [
                            $switch_variable_node,
                            /**
                             * @param Node|string|int|float $cond_node
                             */
                            function (Context $child_context, Node|float|int|string $cond_node) use ($switch_variable_node): Context {
                                $visitor = new ConditionVisitor($this->code_base, $child_context);
                                return $visitor->analyzeClassAssertion(
                                    $switch_variable_node,
                                    $cond_node
                                ) ?? $child_context;
                            },
                            null,
                        ];
                    }
                }
            }

            if (!ScopeImpactCheckingVisitor::hasPossibleImpact($this->code_base, $this->context, $switch_case_node)) {
                // e.g. switch(true), switch(MY_CONST), switch(['x'])
                return [
                    $switch_case_node,
                    /**
                     * @param Node|string|int|float $cond_node
                     */
                    function (Context $child_context, Node|float|int|string $cond_node) use ($switch_case_node): Context {
                        // Handle match(cond) { $x = constexpr => ... }. The assignment was already analyzed.
                        while ($cond_node instanceof Node && \in_array($cond_node->kind, [ast\AST_ASSIGN, ast\AST_ASSIGN_REF, ast\AST_ASSIGN_OP], true)) {
                            $cond_node = $cond_node->children['var'];
                        }
                        $visitor = new ConditionVisitor($this->code_base, $child_context);
                        return $visitor->analyzeAndUpdateToBeEqual($switch_case_node, $cond_node);
                    },
                    /**
                     * @param Node|string|int|float $cond_node
                     */
                    function (Context $child_context, Node|float|int|string $cond_node) use ($switch_case_node): Context {
                        // Handle match(cond) { $x = constexpr => ... }. The assignment was already analyzed.
                        while ($cond_node instanceof Node && \in_array($cond_node->kind, [ast\AST_ASSIGN, ast\AST_ASSIGN_REF, ast\AST_ASSIGN_OP], true)) {
                            $cond_node = $cond_node->children['var'];
                        }
                        $visitor = new ConditionVisitor($this->code_base, $child_context);
                        return $visitor->analyzeAndUpdateToBeNotEqual($switch_case_node, $cond_node);
                    },
                ];
            }
        } catch (IssueException) {
            // do nothing, we warn elsewhere
        }
        return self::NOOP_SWITCH_COND_ANALYZER;
    }

    /**
     * @param Node $node
     * An AST node we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after visiting the node
     *
     * Based on visitSwitchList
     */
    public function visitMatchArmList(Node $node): Context
    {
        // Make a copy of the internal context so that we don't
        // leak any changes within the closed context to the
        // outer scope
        $context = $this->context;
        $context->setLineNumberStart($node->lineno);
        $context = $this->preOrderAnalyze(clone($context), $node);

        $child_context_list = [];

        // parent_node_list should always end in kind ast\AST_MATCH
        $match_expression_node = end($this->parent_node_list);
        if (!$match_expression_node instanceof Node) {
            throw new AssertionError('Expected AST_MATCH node as parent of AST_MATCH_ARM_LIST');
        }
        $children = $node->children;
        if (\count($children) <= 1 && !isset($children[0]->children['cond'])) {
            // Warn about match expressions with only the default condition.
            $this->emitIssue(
                Issue::NoopMatchArms,
                $match_expression_node->lineno,
                ASTReverter::toShortString($match_expression_node)
            );
        }
        // Create closures to infer the effects of checking the match expression against the match condition lists (assertions and their negations)
        $cond_node = $match_expression_node->children['cond'];
        [$unused_match_variable_node, $match_variable_condition, $match_variable_negated_condition] = $this->createMatchConditionAnalyzer(
            $cond_node
        );
        if (Config::getValue('redundant_condition_detection')) {
            $cond_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $match_expression_node->children['cond']);
            if ($cond_type->hasRealTypeSet()) {
                $cond_type = $cond_type->getRealUnionType()->withStaticResolvedInContext($context);
            } else {
                $cond_type = null;
            }
        } else {
            $cond_type = null;
        }
        /*
        if (($match_variable_condition || $match_variable_negated_condition) && $match_variable_node instanceof Node) {
            $match_variable_cond_variable_set = RedundantCondition::getVariableSet($match_variable_node);
        } else {
            $match_variable_cond_variable_set = [];
        }
         */
        $fallthrough_context = $context;

        $default_arm_node = null;

        foreach ($node->children as $arm_node) {
            if (!$arm_node instanceof Node) {
                throw new AssertionError("Match arm must be a node");
            }

            if ($arm_node->children['cond'] === null) {
                if ($default_arm_node !== null) {
                    $this->emitIssue(
                        Issue::InvalidNode,
                        $arm_node->lineno,
                        'Saw an invalid match arm with multiple default nodes'
                    );
                    // fall through
                } else {
                    // TODO: Warn about duplicate default nodes
                    $default_arm_node = $arm_node;
                    continue;
                }
            }
            // Step into each child node and get an
            // updated context for the node

            $child_context = $fallthrough_context->withScope(clone($fallthrough_context->getScope()));

            $child_context->withLineNumberStart($arm_node->lineno);
            try {
                $this->parent_node_list[] = $node;
                [$child_context, $fallthrough_context] = $this->analyzeMatchArm(
                    $child_context,
                    $fallthrough_context,
                    $match_variable_condition,
                    $match_variable_negated_condition,
                    $arm_node,
                    $cond_node,
                    $cond_type
                );
            } finally {
                \array_pop($this->parent_node_list);
            }

            // We can improve analysis of arms by using
            // a BlockExitStatusChecker to avoid propagating invalid inferences.
            if (self::willExecutionProceedAfterMatchArm($arm_node)) {
                $child_context_list[] = $child_context;
            }
        }

        if ($default_arm_node instanceof Node) {
            // Duplicates above code
            // TODO: Check if the default is unreachable

            // Step into each child node and get an
            // updated context for the node

            $child_context = $fallthrough_context->withScope(clone($fallthrough_context->getScope()));

            $child_context->withLineNumberStart($default_arm_node->lineno);
            try {
                $this->parent_node_list[] = $node;
                [$child_context, $unused_fallthrough_context] = $this->analyzeMatchArm(
                    $child_context,
                    $fallthrough_context,
                    $match_variable_condition,
                    $match_variable_negated_condition,
                    $default_arm_node,
                    $cond_node,
                    $cond_type
                );
            } finally {
                \array_pop($this->parent_node_list);
            }

            // We can improve analysis of arms by using
            // a BlockExitStatusChecker to avoid propagating invalid inferences.
            if (self::willExecutionProceedAfterMatchArm($default_arm_node)) {
                $child_context_list[] = $child_context;
            }
        }

        // Match will throw an UnhandledMatchError if none of the arms apply.
        if (count($child_context_list) > 0) {
            if (count($child_context_list) >= 2) {
                // For case statements, we need to merge the contexts
                // of all child context into a single scope based
                // on any possible branching structure
                $context = (new ContextMergeVisitor(
                    $context,
                    $child_context_list,
                    $this->code_base
                ))->combineChildContextList();
            } else {
                $context = $child_context_list[0];
            }
        }

        return $this->postOrderAnalyze($context, $node);
    }

    private static function willExecutionProceedAfterMatchArm(Node $arm_node): bool
    {
        $expr_node = $arm_node->children['expr'];
        if (!$expr_node instanceof Node) {
            return true;
        }
        $block_exit_status = (new BlockExitStatusChecker())->__invoke($expr_node);
        // Skip over arms that only ever throw/exit.
        // equivalent to !willUnconditionallyThrowOrReturn()
        return ($block_exit_status & ~BlockExitStatusChecker::STATUS_THROW_OR_RETURN_BITMASK) !== 0;
    }

    /**
     * @param ?Closure(Context, mixed): Context $match_variable_condition
     * @param ?Closure(Context, mixed): Context $match_variable_negated_condition
     * @param Node|int|string|float $match_cond_node
     * @param ?UnionType $cond_type for impossible condition detection
     * @return array{0: Context, 1: Context} new values of [$child_context, $fallthrough_context]
     */
    private function analyzeMatchArm(
        Context $child_context,
        Context $fallthrough_context,
        ?Closure $match_variable_condition,
        ?Closure $match_variable_negated_condition,
        Node $arm_node,
        Node|float|int|string $match_cond_node,
        ?UnionType $cond_type
    ): array {
        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $fallthrough_context,
            $arm_node
        );
        ['expr' => $arm_expr_node, 'cond' => $arm_cond_node] = $arm_node->children;
        if ($arm_cond_node !== null) {
            // Handle multiple conditions in a match arm (e.g., `is_null($i), is_a($i, Foo::class) => ...`)
            // which are represented as AST_EXPR_LIST containing multiple child conditions.
            // Each condition needs to be analyzed individually for proper analysis. (Issue #5398)
            $has_multiple_conditions = $arm_cond_node instanceof Node &&
                $arm_cond_node->kind === ast\AST_EXPR_LIST &&
                \count($arm_cond_node->children) > 1;

            if ($has_multiple_conditions) {
                // For multiple conditions in a match arm (e.g., `($x = foo()), $x > 0 => ...`),
                // we need to analyze them sequentially to propagate side effects (variable assignments),
                // but avoid type narrowing cross-contamination for the type inference in $match_variable_condition.
                // (Issue #5398)
                //
                // Analyze the AST_EXPR_LIST wrapper node which processes conditions sequentially,
                // preserving side effects like variable assignments between conditions.
                $child_context = $this->analyzeAndGetUpdatedContext($child_context, $arm_node, $arm_cond_node);
            } else {
                // Single condition - analyze the wrapper node (original behavior)
                if ($arm_cond_node instanceof Node) {
                    $child_context = $this->analyzeAndGetUpdatedContext($child_context, $arm_node, $arm_cond_node);
                }
            }

            if ($cond_type) {
                (new RedundantConditionVisitor($this->code_base, $child_context))->checkImpossibleMatchArm($match_cond_node, $cond_type, $arm_node);
            }
            if ($match_variable_condition) {
                // e.g. make sure to handle $x from `match (true) { $x instanceof stdClass => ... }` or `match ($x)`
                // Note that this won't properly combine types from `($x = expr) => ... , ($x = expr2) => ...` (latter would override former),
                // but I don't expect to see that in reasonable code.
                //$variables_to_check = $match_variable_cond_variable_set + RedundantCondition::getVariableSet($arm_cond_node);

                // Add the variable type from the **conditions of the** above arms,
                // if it was possible for it to fall through
                // TODO: Also support match(get_class($variable))
                if ($has_multiple_conditions) {
                    // For multiple conditions in a match arm (OR semantics), each condition should be
                    // analyzed with a CLONE of the original context. The results should be merged
                    // because any one of the conditions could match. (Issue #5398)
                    // Do NOT include the original $child_context in the merge - only include the
                    // narrowed contexts from each condition. Including the original would undo
                    // the type narrowing since combineChildContextList() unions all types together.
                    $condition_contexts = [];
                    foreach ($arm_cond_node->children as $single_cond) {
                        // Clone context for each condition to prevent type narrowing from one
                        // condition affecting the analysis of another condition
                        $cloned_child_context = $child_context->withClonedScope();
                        $cloned_child_context->clearCachedUnionTypes();
                        $condition_contexts[] = $match_variable_condition($cloned_child_context, $single_cond);
                    }
                    // Merge all condition contexts - since any one of them could be true,
                    // the resulting type should be the union of what each condition proves
                    // (e.g., is_null($i), is_string($i) => body sees null|string, not null|string|int)
                    if (\count($condition_contexts) >= 2) {
                        $child_context = (new ContextMergeVisitor($child_context, $condition_contexts, $this->code_base))->combineChildContextList();
                    } elseif (\count($condition_contexts) === 1) {
                        $child_context = $condition_contexts[0];
                    }
                } else {
                    // Single condition - pass the original node (original behavior)
                    $child_context = $match_variable_condition($child_context, $arm_cond_node);
                }
            }
            if ($match_variable_negated_condition) {
                // Add the variable types that were ruled out by the above case statements, if it was possible for it to fall through.
                // TODO: Also support match(get_class($variable))
                if ($has_multiple_conditions) {
                    // Apply negated type narrowing for each condition individually (Issue #5398)
                    foreach ($arm_cond_node->children as $single_cond) {
                        $fallthrough_context = $match_variable_negated_condition($fallthrough_context, $single_cond);
                    }
                } else {
                    // Single condition - pass the original node (original behavior)
                    $fallthrough_context = $match_variable_negated_condition($fallthrough_context, $arm_cond_node);
                }
            }
        }

        if ($arm_expr_node instanceof Node) {
            $child_context = $this->analyzeAndGetUpdatedContext($child_context, $arm_node, $arm_expr_node);
        }
        ConfigPluginSet::instance()->postAnalyzeNode(
            $this->code_base,
            $fallthrough_context,
            $arm_node
        );
        return [$child_context, $fallthrough_context];
    }

    /**
     * Check if a condition node represents a simple truthiness check (e.g. `if ($x)` or `if ($x == true)`).
     * These are the cases where we want to avoid introducing broad falsey types per issue #4553.
     *
     * @return bool True if this is a simple truthiness check that should skip negated type narrowing
     */
    private static function isSimpleTruthinessCheck(Node $condition_node): bool
    {
        $kind = $condition_node->kind;

        // Case 1: Simple variable check: if ($x)
        if ($kind === \ast\AST_VAR) {
            return true;
        }

        // Case 2: Comparison with boolean literal: if ($x == true), if ($x === false), etc.
        if ($kind === \ast\AST_BINARY_OP) {
            $flags = $condition_node->flags;
            if ($flags !== \ast\flags\BINARY_IS_EQUAL && $flags !== \ast\flags\BINARY_IS_IDENTICAL) {
                return false;
            }

            $left = $condition_node->children['left'];
            $right = $condition_node->children['right'];

            // Check if one side is a variable and the other is a boolean literal
            if ($left instanceof Node && $left->kind === \ast\AST_VAR && \is_bool($right)) {
                return true;
            }
            if ($right instanceof Node && $right->kind === \ast\AST_VAR && \is_bool($left)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Node $node
     * An AST node we'd like to analyze the statements
     *
     * @return Context
     * The updated context after visiting the node
     *
     * XXX this is complicated because we need to know for each `if`/`elseif` clause
     *
     * - What the side effects of executing the expression are on the chain (e.g. variable assignments, assignments by references)
     * - What the context would be if that expression were truthy (ConditionVisitor)
     * - What the context would be if that expression were falsey (NegatedConditionVisitor)
     *
     * The code in visitIfElem had to be inlined in order to properly modify the associated contexts.
     * @suppress PhanSuspiciousTruthyCondition, PhanSuspiciousTruthyString the value Phan infers for conditions can be array literals. This seems to be handled properly.
     */
    public function visitIf(Node $node): Context
    {
        $context = $this->preOrderAnalyze(
            $this->context->withLineNumberStart($node->lineno),
            $node
        );

        // We collect all child context so that the
        // PostOrderAnalysisVisitor can optionally operate on
        // them
        $child_context_list = [];

        $scope = $context->getScope();
        if ($scope instanceof GlobalScope) {
            $fallthrough_context = $context->withScope(new BranchScope($scope));
        } else {
            $fallthrough_context = $context;
        }

        $child_nodes = $node->children;
        $excluded_elem_count = 0;

        $first_unconditionally_true_index = null;

        // The tests of variables that are true on the branch of each element of $child_context_list,
        // and the ones that are true after each condition was false (see CorrelatedDefinedness)
        $track_correlations = !$context->isInGlobalScope();
        $child_branch_tests = [];
        $false_tests = [];

        // With a context that is inside of the node passed
        // to this method, we analyze all children of the
        // node.
        $child_node_count = \count($child_nodes);
        $child_index = 0;
        // Set after a condition that checks the PHP version and is true for every targeted PHP version.
        $after_always_true_version_guard = false;
        $was_hiding_issues = Issue::$is_hiding_issues;
        foreach ($child_nodes as $child_node) {
            $child_index++;
            // The conditions need to communicate to the outer
            // scope for things like assigning variables.
            // $child_context = $fallthrough_context->withClonedScope();

            '@phan-var Node $child_node';
            $fallthrough_context->setLineNumberStart($child_node->lineno);

            $old_context = $this->context;
            $this->context = $fallthrough_context;
            $this->parent_node_list[] = $node;

            // A branch that cannot run on any targeted PHP version (e.g. `if (PHP_VERSION_ID < 80000)`) is analyzed without reporting issues.
            // Its scope is merged as before, so the variables and types after the `if` do not change.
            // After a condition that is true for every targeted PHP version, the remaining conditions are not evaluated either.
            if ($after_always_true_version_guard) {
                $version_guard = false;
                Issue::$is_hiding_issues = true;
            } else {
                $version_guard = PHPVersionGuard::evaluate($this->code_base, $this->context, $child_node->children['cond']);
                $after_always_true_version_guard = $version_guard === true;
            }

            try {
                // NOTE: This is different from other analysis visitors because analyzing 'cond' with `||` has side effects
                // after supporting `BlockAnalysisVisitor->visitBinaryOp()`
                // TODO: Calling analyzeAndGetUpdatedContext before preOrderAnalyze is a hack.

                // TODO: This is redundant and has worse knowledge of the specific types of blocks than ConditionVisitor does.
                // TODO: Implement a hybrid BlockAnalysisVisitor+ConditionVisitor that will do a better job of inferences and reducing false positives? (and reduce the redundant work)

                // E.g. the below code would update the context of BlockAnalysisVisitor in BlockAnalysisVisitor->visitBinaryOp()
                //
                //     if (!(is_string($x) || $x === null)) {}
                //
                // But we want to let BlockAnalysisVisitor modify the context for cases such as the below:
                //
                // $result = !($x instanceof User) || $x->meetsCondition()
                $condition_node = $child_node->children['cond'];
                if ($track_correlations) {
                    $branch_tests = \array_merge($false_tests, CorrelatedDefinedness::testsForCondition($condition_node, true, $fallthrough_context, $this->code_base));
                    $false_tests = \array_merge($false_tests, CorrelatedDefinedness::testsForCondition($condition_node, false, $fallthrough_context, $this->code_base));
                } else {
                    $branch_tests = [];
                }
                [$child_context, $fallthrough_context] = $this->preAnalyzeIfElemCondition($child_node, $fallthrough_context);

                $stmts_node = $child_node->children['stmts'];
                if (!$stmts_node instanceof Node) {
                    throw new AssertionError('Did not expect null/empty statements list node');
                }

                $this->parent_node_list[] = $child_node;
                $old_context = $this->context;
                $this->context = $child_context->withScope(
                    new BranchScope($child_context->getScope())
                )->withLineNumberStart($stmts_node->lineno);
                if ($version_guard === false) {
                    Issue::$is_hiding_issues = true;
                }
                try {
                    $child_context = $this->visitStmtList($stmts_node);
                } finally {
                    \array_pop($this->parent_node_list);
                    $this->context = $old_context;
                }

                // Now that we know all about our context (like what
                // 'self' means), we can analyze statements like
                // assignments and method calls.
                $child_context = $this->postOrderAnalyze($child_context, $child_node);

                // Issue #406: We can improve analysis of `if` blocks by using
                // a BlockExitStatusChecker to avoid propagating invalid inferences.
                // TODO: we may wish to check for a try block between this line's scope
                // and the parent function's (or global) scope,
                // to reduce false positives.
                // (Variables will be available in `catch` and `finally`)
                // This is mitigated by finally and catch blocks being unaware of new variables from try{} blocks.

                // inferred_value is either:
                // 1. truthy non-Node if the value could be inferred
                // 2. falsy non-Node if the value could be inferred
                // 3. A Node if the value could not be inferred (most conditionals)
                if ($condition_node instanceof Node) {
                    $inferred_cond_value = (new ContextNode($this->code_base, $fallthrough_context, $condition_node))->getEquivalentPHPValueForControlFlowAnalysis();
                } else {
                    // Treat `else` as equivalent to `elseif (true)`
                    $inferred_cond_value = $condition_node ?? true;
                }
                $excluded_elem_count_before = $excluded_elem_count;
                if (!$inferred_cond_value) {
                    // Don't merge this scope into the outer scope
                    // e.g. "if (false) { anything }"
                    $excluded_elem_count++;
                } elseif (((new BlockExitStatusChecker($this->code_base, $this->context))->__invoke($stmts_node) & BlockExitStatusChecker::STATUS_MAYBE_PROCEED) === 0) {
                    // e.g. "if (!is_string($x)) { return; }" or break
                    $excluded_elem_count++;
                    if (!BlockExitStatusChecker::willUnconditionallyThrowOrReturn($stmts_node, $this->code_base, $child_context)) {
                        $this->recordLoopContextForBreakOrContinue($child_context, $stmts_node);
                    }
                } else {
                    $child_context_list[] = $child_context;
                    $child_branch_tests[] = $branch_tests;
                }

                if ($condition_node instanceof Node) {
                    // fwrite(STDERR, "Checking if unconditionally true: " . \Phan\Debug::nodeToString($condition_node) . "\n");
                    // TODO: Could add a check for conditions that are unconditionally falsey and warn
                    if (!$inferred_cond_value instanceof Node && $inferred_cond_value) {
                        // TODO: Could warn if this is not a condition on a static variable
                        $first_unconditionally_true_index ??= \count($child_context_list);
                    }
                    // Issue #4553: Only apply negated condition when there are more branches to follow (elseif/else)
                    // or when the current branch unconditionally exits, or when the condition is complex.
                    // This avoids introducing overly broad falsey types (e.g. ?''|?'0'|?0|?0.0|?array{}|?false)
                    // when a simple `if ($x) {}` is used without else/elseif and doesn't unconditionally exit.
                    $is_last_branch = ($child_index >= $child_node_count);
                    $current_branch_exits = ($excluded_elem_count > $excluded_elem_count_before);
                    $is_simple_conditional = self::isSimpleTruthinessCheck($condition_node);
                    if (!$is_last_branch || $current_branch_exits || !$is_simple_conditional) {
                        $fallthrough_context = (new NegatedConditionVisitor($this->code_base, $fallthrough_context))->__invoke($condition_node);
                    }
                } elseif ($condition_node) {
                    $first_unconditionally_true_index ??= \count($child_context_list);
                }
                // If cond_node was null, it would be an else statement.
            } finally {
                $this->context = $old_context;
                \array_pop($this->parent_node_list);
                Issue::$is_hiding_issues = $was_hiding_issues;
            }
        }
        // fprintf(STDERR, "First unconditionally true index is %s: %s\n", $first_unconditionally_true_index ?? 'null', \Phan\Debug::nodeToString($node));

        if ($excluded_elem_count === count($child_nodes)) {
            // If all of the AST_IF_ELEM bodies would unconditionally throw or return,
            // then analyze the remaining statements with the negation of all of the conditions.
            $context = $fallthrough_context;
        } elseif ($first_unconditionally_true_index > 0) {
            // If we have at least one child context that falls through, then use that one.
            $context = (new ContextMergeVisitor(
                $fallthrough_context,  // e.g. "if (!is_string($x)) { $x = ''; }" should result in inferring $x is a string.
                \array_slice($child_context_list, 0, $first_unconditionally_true_index),
                $this->code_base
            ))->mergePossiblySingularChildContextList();
        } elseif (count($child_context_list) === 0 && $excluded_elem_count > 0) {
            // If no child contexts fall through but some branches were excluded (e.g. they never return),
            // then use the fallthrough context which has the negated conditions applied.
            // This handles cases like "if (empty($x)) { never_return(); }" where $x should be non-empty after the if.
            $context = $fallthrough_context;
        } else {
            // For if statements, we need to merge the contexts
            // of all child context into a single scope based
            // on any possible branching structure

            // ContextMergeVisitor will include the incoming scope($context) if the if elements aren't comprehensive
            $merge_visitor = new ContextMergeVisitor(
                $fallthrough_context,  // e.g. "if (!is_string($x)) { $x = ''; }" should result in inferring $x is a string.
                $child_context_list,
                $this->code_base
            );
            if ($track_correlations) {
                $merge_visitor->withBranchTests($child_branch_tests, $false_tests);
            }
            $context = $merge_visitor->visitIf($node);
        }


        // When coming out of a scoped element, we pop the
        // context to be the incoming context. Otherwise,
        // we pass our new context up to our parent
        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * Returns contexts in which the condition was true and which the condition was false.
     *
     * This has special cases for handling `if (A && (B = C)) {}`
     *
     * @param Node $if_elem_node a node of kind ast\AST_IF_ELEM
     * @return array{0:Context,1:Context} [$child_context, new value of $fallthrough_context]
     */
    private function preAnalyzeIfElemCondition(Node $if_elem_node, Context $fallthrough_context): array
    {
        $condition_node = $if_elem_node->children['cond'];
        if ($condition_node instanceof Node) {
            if ($condition_node->kind === ast\AST_BINARY_OP) {
                // TODO: Support BINARY_BOOL_OR for fallthrough_context.
                // This will be inconvenient with needing to check for initially false/initially true condition nodes in loops.
                if ($condition_node->flags === ast\flags\BINARY_BOOL_AND) {
                    $child_context = $this->analyzeAndGetUpdatedContextAndAssertTruthy(
                        $fallthrough_context,
                        $if_elem_node,
                        $condition_node
                    );
                    $fallthrough_context = $this->analyzeAndGetUpdatedContext(
                        $fallthrough_context->withLineNumberStart($condition_node->lineno),
                        $if_elem_node,
                        $condition_node
                    );
                    return [$child_context, $fallthrough_context];
                }
            }
            $fallthrough_context = $this->analyzeAndGetUpdatedContext(
                $fallthrough_context->withLineNumberStart($condition_node->lineno),
                $if_elem_node,
                $condition_node
            );
        } elseif (Config::getValue('redundant_condition_detection')) {
            (new ConditionVisitor($this->code_base, $fallthrough_context))->checkRedundantOrImpossibleTruthyCondition($condition_node, $fallthrough_context, null, false);
        }

        $child_context = $fallthrough_context->withClonedScope();
        $child_context = $this->preOrderAnalyze($child_context, $if_elem_node);

        return [$child_context, $fallthrough_context];
    }

    private function analyzeAndGetUpdatedContextAndAssertTruthy(
        Context $context,
        Node $parent_node,
        Node|float|int|string $condition_node
    ): Context {
        if (!$condition_node instanceof Node) {
            return $context;
        }
        if ($condition_node->kind === ast\AST_BINARY_OP) {
            if ($condition_node->flags === ast\flags\BINARY_BOOL_AND) {
                $left_node = $condition_node->children['left'];
                $context = $this->analyzeAndGetUpdatedContextAndAssertTruthy(
                    $context,
                    $condition_node,
                    $left_node
                );
                // In `PHP_VERSION_ID < 80000 && expr`, expr cannot run on any targeted PHP version.
                $was_hiding_issues = Issue::$is_hiding_issues;
                if (PHPVersionGuard::evaluate($this->code_base, $context, $left_node) === false) {
                    Issue::$is_hiding_issues = true;
                }
                try {
                    return $this->analyzeAndGetUpdatedContextAndAssertTruthy(
                        $context,
                        $condition_node,
                        $condition_node->children['right']
                    );
                } finally {
                    Issue::$is_hiding_issues = $was_hiding_issues;
                }
            }
        }
        // Let any configured plugins do a pre-order
        // analysis of the node.
        // This may run multiple times on the same node due to need to analyze conditions and their negation.
        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $condition_node
        );
        // Infer the side effects of a generic node kind
        $context = $this->analyzeAndGetUpdatedContext(
            $context->withLineNumberStart($condition_node->lineno),
            $parent_node,
            $condition_node
        );
        // Assert the generic node kind is truthy
        return (new ConditionVisitor(
            $this->code_base,
            $context
        ))->__invoke($condition_node);
    }

    /**
     * Returns a closure to analyze the conditions for match expressions for a match arm
     *
     * @return array{0:?Node, 1:?Closure(Context, mixed): Context, 2:?Closure(Context, mixed): Context}
     * @see self::createSwitchConditionAnalyzer() - Based on that but uses strict equality instead
     */
    private function createMatchConditionAnalyzer(Node|float|int|string $match_case_node): array
    {
        $match_kind = ($match_case_node->kind ?? null);
        try {
            if ($match_kind === ast\AST_VAR) {
                $match_variable = (new ConditionVisitor($this->code_base, $this->context))->getVariableFromScope($match_case_node, $this->context);
                if (!$match_variable) {
                    return self::NOOP_SWITCH_COND_ANALYZER;
                }
                return [
                    $match_case_node,
                    /**
                     * @param Node|string|int|float $cond_node
                     */
                    function (Context $child_context, Node|float|int|string $cond_node) use ($match_case_node): Context {
                        $visitor = new ConditionVisitor($this->code_base, $child_context);
                        return $visitor->updateVariableToBeIdentical($match_case_node, $cond_node, $child_context);
                    },
                    /**
                     * @param Node|string|int|float $cond_node
                     */
                    function (Context $child_context, Node|float|int|string $cond_node) use ($match_case_node): Context {
                        $visitor = new ConditionVisitor($this->code_base, $child_context);
                        return $visitor->updateVariableToBeNotIdentical($match_case_node, $cond_node, $child_context);
                    },
                ];
            } elseif ($match_kind === ast\AST_CALL) {
                $name = $match_case_node->children['expr']->children['name'] ?? null;
                if (\is_string($name)) {
                    $name = \strtolower($name);
                    if ($name === 'get_class') {
                        $match_variable_node = $match_case_node->children['args']->children[0] ?? null;
                        if (!$match_variable_node instanceof Node) {
                            return self::NOOP_SWITCH_COND_ANALYZER;
                        }
                        if ($match_variable_node->kind !== ast\AST_VAR) {
                            return self::NOOP_SWITCH_COND_ANALYZER;
                        }
                        $match_variable = (new ConditionVisitor($this->code_base, $this->context))->getVariableFromScope($match_variable_node, $this->context);
                        if (!$match_variable) {
                            return self::NOOP_SWITCH_COND_ANALYZER;
                        }
                        return [
                            $match_variable_node,
                            /**
                             * @param Node|string|int|float $cond_node
                             */
                            function (Context $child_context, Node|float|int|string $cond_node) use ($match_variable_node): Context {
                                $visitor = new ConditionVisitor($this->code_base, $child_context);
                                return $visitor->analyzeClassAssertion(
                                    $match_variable_node,
                                    $cond_node
                                ) ?? $child_context;
                            },
                            null,
                        ];
                    }
                }
            }
            if (!ScopeImpactCheckingVisitor::hasPossibleImpact($this->code_base, $this->context, $match_case_node)) {
                // e.g. match(true), match(MY_CONST), match(['x'])
                return [
                    $match_case_node,
                    /**
                     * @param Node|string|int|float $cond_node
                     */
                    function (Context $child_context, Node|float|int|string $cond_node) use ($match_case_node): Context {
                        $visitor = new ConditionVisitor($this->code_base, $child_context);
                        return $visitor->analyzeAndUpdateToBeIdentical($match_case_node, $cond_node);
                    },
                    /**
                     * @param Node|string|int|float $cond_node
                     */
                    function (Context $child_context, Node|float|int|string $cond_node) use ($match_case_node): Context {
                        $visitor = new ConditionVisitor($this->code_base, $child_context);
                        return $visitor->analyzeAndUpdateToBeNotIdentical($match_case_node, $cond_node);
                    },
                ];
            }
        } catch (IssueException) {
            // do nothing, we warn elsewhere
        }
        return self::NOOP_SWITCH_COND_ANALYZER;
    }

    /**
     * Handle break/continue statements in conditionals within a loop.
     * Record scope with the inferred variable types so it can be merged later outside of the loop.
     *
     * TODO: This is a heuristic that could be improved (differentiate break/continue, check if all branches are already handled, etc.)
     * @suppress PhanUndeclaredProperty
     */
    private function recordLoopContextForBreakOrContinue(Context $child_context, Node|float|int|string|null $stmts_node = null): void
    {
        // The `continue` statements in $stmts_node, by the number of loops/switches that they leave (`continue 2` is 2),
        // for LoopCarriedVariables (a `continue` targeting a loop reaches the next iteration of that loop)
        $continue_levels = null;
        $level = 0;
        for ($i = \count($this->parent_node_list) - 1; $i >= 0; $i--) {
            $node = $this->parent_node_list[$i];
            switch ($node->kind) {
                case ast\AST_FOR:
                case ast\AST_WHILE:
                case ast\AST_DO_WHILE:
                case ast\AST_FOREACH:
                    $level++;
                    $continue_levels ??= $stmts_node instanceof Node ? self::getContinueLevels($this->code_base, $this->context, $stmts_node) : [];
                    if (isset($continue_levels[$level])) {
                        LoopCarriedVariables::recordContinueContext($node, $child_context);
                    }
                    if (isset($node->phan_loop_contexts)) {
                        $node->phan_loop_contexts[] = $child_context;
                    } else {
                        $node->phan_loop_contexts = [$child_context];
                    }
                    break;
                // switch handles continue/break the same way as regular loops. (in PostOrderAnalysisVisitor::visitSwitch)
                case ast\AST_SWITCH:
                    // (PHP counts a switch for `break N` and `continue N`. `continue` targeting a switch acts like `break`.)
                    $level++;
                    if (isset($node->phan_loop_contexts)) {
                        $node->phan_loop_contexts[] = $child_context;
                    } else {
                        $node->phan_loop_contexts = [$child_context];
                    }
                    break;
                case ast\AST_FUNC_DECL:
                case ast\AST_CLOSURE:
                case ast\AST_ARROW_FUNC:
                case ast\AST_METHOD:
                case ast\AST_CLASS:
                    // We didn't find it.
                    return;
            }
        }
    }

    /**
     * Records the context at the end of a `case` of a switch whose statements always end with `continue N` (N >= 2)
     * targeting a loop around the switch (`case 1: $prev = $x; continue 2;`), unless they return or throw instead,
     * as a context that reaches the next iteration of that loop (see LoopCarriedVariables::reportReadsOfUnassigned()).
     * (A `continue` targeting the switch itself acts like `break`, and a `continue` in an `if` in the case is recorded
     * by recordLoopContextForBreakOrContinue())
     */
    private function recordContinueContextOfSwitchCase(Context $case_context, int $status): void
    {
        $exit_status = $status & ~BlockExitStatusChecker::STATUS_THROW_OR_RETURN_BITMASK;
        $target_level = match ($exit_status) {
            BlockExitStatusChecker::STATUS_CONTINUE_2 => 2,
            BlockExitStatusChecker::STATUS_CONTINUE_3 => 3,
            default => null,
        };
        if ($target_level === null) {
            return;
        }
        $level = 0;
        for ($i = \count($this->parent_node_list) - 1; $i >= 0; $i--) {
            $node = $this->parent_node_list[$i];
            switch ($node->kind) {
                case ast\AST_SWITCH:
                    $level++;
                    break;
                case ast\AST_FOR:
                case ast\AST_WHILE:
                case ast\AST_DO_WHILE:
                case ast\AST_FOREACH:
                    $level++;
                    if ($level === $target_level) {
                        LoopCarriedVariables::recordContinueContext($node, $case_context);
                        return;
                    }
                    break;
                case ast\AST_FUNC_DECL:
                case ast\AST_CLOSURE:
                case ast\AST_ARROW_FUNC:
                case ast\AST_METHOD:
                case ast\AST_CLASS:
                    return;
            }
        }
    }

    /**
     * Returns the levels of the `continue` statements that the statements $stmts_node may exit with
     * (1 for `continue`, 2 for `continue 2`, 3 for `continue 3`), relative to the innermost loop or switch around them.
     * @return array<int,true>
     */
    private static function getContinueLevels(CodeBase $code_base, Context $context, Node $stmts_node): array
    {
        $status = (new BlockExitStatusChecker($code_base, $context))->__invoke($stmts_node);
        $levels = [];
        if ($status & BlockExitStatusChecker::STATUS_CONTINUE) {
            $levels[1] = true;
        }
        if ($status & BlockExitStatusChecker::STATUS_CONTINUE_2) {
            $levels[2] = true;
        }
        if ($status & BlockExitStatusChecker::STATUS_CONTINUE_3) {
            $levels[3] = true;
        }
        return $levels;
    }

    /**
     * Analyzes a `throw` statement or a `throw` expression (e.g. `$x ?? throw new Exception()`).
     *
     * The variables after analyzing the thrown expression are recorded for the catch blocks
     * of the try statements with catch clauses whose try blocks contain this `throw`
     * (see visitTry() and recordThrowScopeForCatchBlocks()).
     *
     * @param Node $node a node of kind ast\AST_THROW
     */
    public function visitThrow(Node $node): Context
    {
        $context = $this->visit($node);
        if ($this->try_throw_frames) {
            $this->recordThrowScopeForCatchBlocks($context, $node);
        }
        return $context;
    }

    /**
     * Records a snapshot of the variables at a `throw` for the catch blocks of the try blocks being analyzed,
     * from the innermost to the outermost, stopping after the first try statement whose catch clauses definitely catch
     * the thrown exception. (If they might not, the exception may reach the catch blocks of an enclosing try statement.)
     * It also stops at the first try statement with a finally block (see self::$try_throw_frames).
     *
     * The snapshot is needed because the scope may still be modified in place after a `throw` expression
     * (e.g. `$x = $y ?? throw new Exception(); $z = $x;`).
     *
     * @param Context $context the context after analyzing the thrown expression
     * @param Node $node a node of kind ast\AST_THROW
     */
    private function recordThrowScopeForCatchBlocks(Context $context, Node $node): void
    {
        $throw_scope = $context->getScope();
        $scope = $throw_scope;
        $thrown_union_type = null;
        for ($frame_index = \count($this->try_throw_frames) - 1; $frame_index >= 0; $frame_index--) {
            if (!$this->try_throw_frames[$frame_index]['has_catches']) {
                // This `throw` is in a try block without catch clauses or in a catch block, and the try statement has a finally block.
                // The exception reaches the enclosing try statements only after the finally block runs.
                return;
            }
            $try_parent_scope = $this->try_throw_frames[$frame_index]['scope'];
            // The scopes within the try block are branch scopes on top of the scope of the try statement.
            // Reaching a closure, function, or class scope first means that this `throw` is in a closure, arrow function,
            // function, method, or class declared within the try block, and can't be caught by this or any enclosing try statement.
            while ($scope !== $try_parent_scope) {
                if (!$scope instanceof BranchScope) {
                    return;
                }
                $scope = $scope->getParentScope();
            }
            $snapshot_scope = new BranchScope($try_parent_scope);
            foreach ($throw_scope->getVariableMapExcludingScope($try_parent_scope) as $variable) {
                $snapshot_scope->addVariable($variable);
            }
            $thrown_union_type ??= $this->getThrownUnionType($context, $node);
            $this->try_throw_frames[$frame_index]['throws'][] = [$snapshot_scope, $thrown_union_type];
            if ($frame_index === 0 || $this->try_throw_frames[$frame_index]['has_finally']) {
                // Don't record the exception for the enclosing try statements past a finally block,
                // which runs before they catch it and may modify the variables.
                return;
            }
            $caught_types = [];
            foreach ($this->getCaughtTypesOfTryFrame($frame_index, $context) as $catch_clause_types) {
                \array_push($caught_types, ...$catch_clause_types);
            }
            if ($this->isDefinitelyCaughtByTypes($thrown_union_type, $caught_types)) {
                return;
            }
        }
    }

    /**
     * @param Node $node a node of kind ast\AST_THROW
     */
    private function getThrownUnionType(Context $context, Node $node): UnionType
    {
        try {
            return UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node->children['expr'], false);
        } catch (IssueException) {
            // Already reported when analyzing the thrown expression.
            return UnionType::empty();
        }
    }

    /**
     * Returns the classes of each catch clause of the try statement of the frame at $frame_index (computed when first needed).
     * @return list<list<Type>>
     */
    private function getCaughtTypesOfTryFrame(int $frame_index, Context $context): array
    {
        $caught_types = $this->try_throw_frames[$frame_index]['caught_types'];
        if ($caught_types === null) {
            $caught_types = $this->getCaughtTypesOfCatchClauses($this->try_throw_frames[$frame_index]['node'], $context);
            $this->try_throw_frames[$frame_index]['caught_types'] = $caught_types;
        }
        return $caught_types;
    }

    /**
     * Returns the classes of each catch clause of a try statement (e.g. `catch (A|B $e)` has two).
     * The list is empty for a catch clause with classes that can't be resolved.
     * @param Node $node a node of kind ast\AST_TRY
     * @return list<list<Type>>
     */
    private function getCaughtTypesOfCatchClauses(Node $node, Context $context): array
    {
        $caught_types = [];
        foreach ($node->children['catches']->children as $catch_node) {
            $catch_clause_types = [];
            if ($catch_node instanceof Node) {
                try {
                    $catch_clause_types = UnionTypeVisitor::unionTypeFromClassNode($this->code_base, $context, $catch_node->children['class'])->getTypeSet();
                } catch (IssueException | FQSENException) {
                    // e.g. `catch (self $e)` outside of a class. Reported elsewhere.
                }
            }
            $caught_types[] = $catch_clause_types;
        }
        return $caught_types;
    }

    /**
     * Returns true if an exception of type $thrown_union_type is definitely caught by a catch clause for $caught_types
     * (i.e. every thrown type is a known class that is a subtype of one of $caught_types).
     * @param list<Type> $caught_types
     */
    private function isDefinitelyCaughtByTypes(UnionType $thrown_union_type, array $caught_types): bool
    {
        if ($thrown_union_type->isEmpty() || !$caught_types) {
            return false;
        }
        $code_base = $this->code_base;
        foreach ($thrown_union_type->getTypeSet() as $type) {
            if (!$type->isObjectWithKnownFQSEN() || !$type->isSubtypeOfAnyTypeInSet($caught_types, $code_base)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns true if an exception of type $thrown_union_type may be caught by a catch clause for $caught_types:
     * the thrown type is unknown, the catch clause's classes are unknown,
     * or the thrown type (or a subclass of it) can be an instance of one of $caught_types.
     * (e.g. a thrown value of type `Exception` may be a `RuntimeException`)
     * @param list<Type> $caught_types
     */
    private function isPossiblyCaughtByTypes(UnionType $thrown_union_type, array $caught_types): bool
    {
        if (!$caught_types) {
            return true;
        }
        foreach ($caught_types as $caught_type) {
            // This is true for an empty $thrown_union_type.
            if ($thrown_union_type->canPossiblyCastToClass($this->code_base, $caught_type)) {
                return true;
            }
        }
        return false;
    }

    /**
     * TODO: Diagram similar to visit() for this and other visitors handling branches?
     *
     * @param Node $node
     * An AST node we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after visiting the node
     */
    /**
     * Emit PhanDeprecatedReturnInFinally for the return statements of a finally block (deprecated in PHP 8.6):
     * such a return discards the exception being thrown and the value being returned by the try or catch block.
     *
     * This does not look into the functions and classes declared in the block.
     */
    private function warnAboutReturnInFinally(Node $node): void
    {
        foreach ($node->children as $child_node) {
            if (!($child_node instanceof Node)) {
                continue;
            }
            switch ($child_node->kind) {
                case ast\AST_RETURN:
                    $this->emitIssue(
                        Issue::DeprecatedReturnInFinally,
                        $child_node->lineno
                    );
                    break;
                case ast\AST_CLOSURE:
                case ast\AST_ARROW_FUNC:
                case ast\AST_FUNC_DECL:
                case ast\AST_CLASS:
                    break;
                default:
                    $this->warnAboutReturnInFinally($child_node);
            }
        }
    }

    public function visitTry(Node $node): Context
    {
        $context = $this->context->withLineNumberStart(
            $node->lineno
        );

        $context = $this->preOrderAnalyze($context, $node);
        $original_context_for_try = $context;

        // With a context that is inside of the node passed
        // to this method, we analyze all children of the
        // node.

        $try_node = $node->children['try'];

        // The conditions need to communicate to the outer
        // scope for things like assigning variables.
        $try_context = $context->withScope(
            new BranchScope($context->getScope())
        );

        $try_context->withLineNumberStart(
            $try_node->lineno
        );

        $catch_nodes = $node->children['catches']->children ?? [];
        $has_finally = isset($node->children['finally']);
        if ($has_finally && Config::get_closest_target_php_version_id() >= 80600) {
            $this->warnAboutReturnInFinally($node->children['finally']);
        }

        // Step into each try node and get an
        // updated context for the node
        if ($catch_nodes || $has_finally) {
            // Record the variables at `throw` statements and expressions within the try block (see visitThrow()).
            // A try statement without catch clauses or finally block doesn't push a frame,
            // so that the `throw`s within it are recorded for the catch blocks of the enclosing try statement.
            // A `throw` is also recorded for the enclosing try statements unless the catch clauses of this one definitely catch it
            // or this one has a finally block;
            // the end states of the catch blocks (including any `throw` within them) flow into the enclosing try block as usual.
            $frame_index = \count($this->try_throw_frames);
            $this->try_throw_frames[] = [
                'scope' => $original_context_for_try->getScope(),
                'throws' => [],
                'node' => $node,
                'caught_types' => null,
                'has_catches' => (bool)$catch_nodes,
                'has_finally' => $has_finally,
            ];
            try {
                $try_context = $this->analyzeAndGetUpdatedContext($try_context, $node, $try_node);
                $throw_list = $this->try_throw_frames[$frame_index]['throws'];
                $caught_types = $this->try_throw_frames[$frame_index]['caught_types'];
            } finally {
                \array_pop($this->try_throw_frames);
            }
            if ($throw_list) {
                $caught_types ??= $this->getCaughtTypesOfCatchClauses($node, $original_context_for_try);
            }
        } else {
            $try_context = $this->analyzeAndGetUpdatedContext($try_context, $node, $try_node);
            $throw_list = [];
            $caught_types = [];
        }

        // Analyze the catch blocks and finally blocks with a mix of the types
        // from the try block and the catch blocks.
        // There's still some ways this could be improved for combining contexts.
        // (It's difficult to do this perfectly, especially since almost any expression in a try block
        // may throw under some circumstances)
        //
        // NOTE: We let ContextMergeVisitor->visitTry decide if the block exit status is valid.
        $context = (new ContextMergeVisitor(
            $context,
            [$try_context],
            $this->code_base
        ))->mergeTryContext($node);

        // The catch blocks see the state before the try block and the state at the end of the try block.
        // Each catch block also sees the state at each `throw` within the try block whose exception it may catch,
        // unless an earlier catch clause definitely catches that exception.
        // (These include assignments made in branches of the try block that end in a `throw`,
        // which the state at the end of the try block lacks.)
        // The finally block and the statements after the try statement do not see the states at the `throw`s directly.
        $catch_base_scope_list = [
            $original_context_for_try->getScope(),
            $try_context->getScope(),
        ];
        // The merged contexts for the catch blocks, by the indices of the states at the `throw`s that they include
        $catch_base_contexts = [];

        // We collect all child context so that the
        // PostOrderAnalysisVisitor can optionally operate on
        // them
        $catch_context_list = [$try_context];

        $all_catches_skip_remaining = true;

        foreach ($catch_nodes as $i => $catch_node) {
            // Note: ContextMergeVisitor expects to get each individual catch
            if (!$catch_node instanceof Node) {
                throw new AssertionError("Expected catch_node to be a Node");
            }

            $included_throw_indices = [];
            $included_throw_scopes = [];
            $catch_clause_types = $caught_types[$i] ?? [];
            foreach ($throw_list as $j => [$throw_scope, $thrown_union_type]) {
                if ($this->isPossiblyCaughtByTypes($thrown_union_type, $catch_clause_types)) {
                    $included_throw_indices[] = $j;
                    $included_throw_scopes[] = $throw_scope;
                    if ($this->isDefinitelyCaughtByTypes($thrown_union_type, $catch_clause_types)) {
                        // Later catch clauses can't catch this exception.
                        unset($throw_list[$j]);
                    }
                }
            }
            $catch_base_key = \implode(',', $included_throw_indices);
            $catch_base_context = $catch_base_contexts[$catch_base_key] ?? null;
            if (!$catch_base_context) {
                $catch_base_context = (new ContextMergeVisitor(
                    $original_context_for_try,
                    [$try_context],
                    $this->code_base
                ))->combineScopeList(\array_merge($catch_base_scope_list, $included_throw_scopes));
                $catch_base_contexts[$catch_base_key] = $catch_base_context;
            }

            // The conditions need to communicate to the outer
            // scope for things like assigning variables.
            $catch_context = $catch_base_context->withScope(
                new BranchScope($catch_base_context->getScope())
            );

            $catch_context->withLineNumberStart(
                $catch_node->lineno
            );

            // Step into each catch node and get an
            // updated context for the node
            if ($has_finally) {
                // A `throw` in this catch block reaches the enclosing try statements only after the finally block runs,
                // so it isn't recorded for them (see self::$try_throw_frames).
                $this->try_throw_frames[] = [
                    'scope' => $original_context_for_try->getScope(),
                    'throws' => [],
                    'node' => $node,
                    'caught_types' => [],
                    'has_catches' => false,
                    'has_finally' => true,
                ];
                try {
                    $catch_context = $this->analyzeAndGetUpdatedContext($catch_context, $node, $catch_node);
                } finally {
                    \array_pop($this->try_throw_frames);
                }
            } else {
                $catch_context = $this->analyzeAndGetUpdatedContext($catch_context, $node, $catch_node);
            }
            $catch_stmts_node = $catch_node->children['stmts'];
            if ($catch_stmts_node instanceof Node && BlockExitStatusChecker::willUnconditionallySkipRemainingStatements($catch_stmts_node, $this->code_base, $catch_context)) {
                // e.g. "} catch (Exception $e) { break; }"
                if (!BlockExitStatusChecker::willUnconditionallyThrowOrReturn($catch_stmts_node, $this->code_base, $catch_context)) {
                    $this->recordLoopContextForBreakOrContinue($catch_context, $catch_stmts_node);
                }
            } else {
                $all_catches_skip_remaining = false;
            }
            // NOTE: We let ContextMergeVisitor->mergeCatchContext decide if the block exit status is valid.
            $catch_context_list[] = $catch_context;
        }

        $this->checkUnreachableCatch($catch_nodes, $context);

        // first context is the try. If there's a second context, it's a catch.
        if (count($catch_context_list) >= 2) {
            // For switch/try statements, we need to merge the contexts
            // of all child context into a single scope based
            // on any possible branching structure
            $context = (new ContextMergeVisitor(
                $context,
                $catch_context_list,
                $this->code_base
            ))->mergeCatchContext($node, BlockExitStatusChecker::willUnconditionallyThrowOrReturn($try_node, $this->code_base, $try_context));
        }

        $finally_node = $node->children['finally'] ?? null;
        if ($finally_node) {
            if (!($finally_node instanceof Node)) {
                throw new AssertionError("Expected non-null finally node to be a Node");
            }
            // Because finally is always executed, we reuse $context

            // The conditions need to communicate to the outer
            // scope for things like assigning variables.
            $context = $context->withScope(
                new BranchScope($context->getScope())
            );

            $context->withLineNumberStart(
                $finally_node->lineno
            );

            // Step into each finally node and get an
            // updated context for the node.
            // Don't bother checking if finally unconditionally returns here
            // If it does, dead code detection would also warn.
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $finally_node);

            // If all catch blocks unconditionally skip remaining statements
            // (return/throw/break/continue), then code after the try-catch-finally
            // can only be reached if the try block succeeded. In that case,
            // variables definitely assigned in try are definitely defined here
            // too — clear any possibly-undefined flags that were conservatively
            // added by mergeTryContext for the finally analysis path.
            if ($all_catches_skip_remaining) {
                self::clearPossiblyUndefinedFromTryContext($context, $try_context);
            }
        }

        // When coming out of a scoped element, we pop the
        // context to be the incoming context. Otherwise,
        // we pass our new context up to our parent
        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * After analyzing a finally block when all catches exit, clear possibly-undefined flags
     * for variables that were definitely defined in the try block.
     * Code after the try-catch-finally can only be reached via the try-succeeded path,
     * so variables definitely assigned in try are definitely defined at that point.
     */
    private static function clearPossiblyUndefinedFromTryContext(Context $context, Context $try_context): void
    {
        $post_finally_scope = $context->getScope();
        $try_scope = $try_context->getScope();
        // Iterate only over variables defined in the try branch itself,
        // excluding inherited parent-scope variables. This avoids the
        // full BranchScope::getVariableMap() merge on large scopes.
        foreach ($try_scope->getVariableMapExcludingScope($try_scope->getParentScope()) as $variable_name => $try_variable) {
            $variable_name = (string)$variable_name;
            $try_type = $try_variable->getUnionType();
            if ($try_type->isPossiblyUndefined() || $try_type->isDefinitelyUndefined()) {
                continue;
            }
            $variable = $post_finally_scope->getVariableByNameOrNull($variable_name);
            if ($variable === null) {
                continue;
            }
            $union_type = $variable->getUnionType();
            if ($union_type->isPossiblyUndefined()) {
                // Definitely defined in try: clear the possibly-undefined flag
                $variable->setUnionType($union_type->withIsPossiblyUndefined(false));
            }
        }
    }

    /**
     * @param list<Node> $catch_nodes
     * @param Context $context
     */
    private function checkUnreachableCatch(array $catch_nodes, Context $context): void
    {
        if (count($catch_nodes) <= 1) {
            return;
        }
        $caught_union_types = [];
        $code_base = $this->code_base;

        foreach ($catch_nodes as $catch_node) {
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall should be impossible to throw
            $union_type = UnionTypeVisitor::unionTypeFromClassNode(
                $code_base,
                $context,
                $catch_node->children['class']
            )->objectTypesWithKnownFQSENs();

            $catch_line = $catch_node->lineno;

            foreach ($union_type->getUniqueFlattenedTypeSet() as $type) {
                foreach ($type->asExpandedTypes($code_base)->getTypeSet() as $ancestor_type) {
                    // Check if any of the ancestors were already caught by a previous catch statement
                    $line = $caught_union_types[\spl_object_id($ancestor_type)] ?? null;

                    if ($line !== null) {
                        Issue::maybeEmit(
                            $code_base,
                            $context,
                            Issue::UnreachableCatch,
                            $catch_line,
                            (string)$type,
                            $line,
                            (string)$ancestor_type
                        );
                        break;
                    }
                }
            }
            foreach ($union_type->getTypeSet() as $type) {
                // Track where this ancestor type was thrown
                $caught_union_types[\spl_object_id($type)] = $catch_line;
            }
        }
    }

    /**
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitBinaryOp(Node $node): Context
    {
        $flags = $node->flags;
        switch ($flags) {
            case ast\flags\BINARY_BOOL_AND:
                return $this->analyzeBinaryBoolAnd($node);
            case ast\flags\BINARY_BOOL_OR:
                return $this->analyzeBinaryBoolOr($node);
            case ast\flags\BINARY_COALESCE:
                return $this->analyzeBinaryCoalesce($node);
        }
        return $this->visit($node);
    }

    /**
     * @param Node $node
     * A node to parse (for `&&` or `and` operator)
     *
     * @return Context
     * A new context resulting from analyzing this logical `&&` operator.
     */
    public function analyzeBinaryBoolAnd(Node $node): Context
    {
        $context = $this->context->withLineNumberStart(
            $node->lineno
        );

        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );

        $left_node = $node->children['left'];
        $right_node = $node->children['right'];

        // With (left) && (right)
        // 1. Update context with any side effects of left
        // 2. Create a context to analyze the right-hand side with any inferences possible from left (e.g. ($x instanceof MyClass) && $x->foo()
        // 3. Analyze the right-hand side
        // 4. Merge the possibly evaluated $right_context for the right-hand side into the original context. (The left_node is guaranteed to have been evaluated, so it becomes $context)

        // TODO: Warn about non-node, they're guaranteed to be always false or true
        if ($left_node instanceof Node) {
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $left_node);

            $base_context = $context;
            $base_context_scope = $base_context->getScope();
            if ($base_context_scope instanceof GlobalScope) {
                $base_context = $context->withScope(new BranchScope($base_context_scope));
            }
            $context_with_left_condition = (new ConditionVisitor(
                $this->code_base,
                $base_context
            ))->__invoke($left_node);
            $context_with_false_left_condition = (new NegatedConditionVisitor(
                $this->code_base,
                $base_context
            ))->__invoke($left_node);
        } else {
            $context_with_left_condition = $context;
            $context_with_false_left_condition = $context;
        }

        if ($right_node instanceof Node) {
            // In `PHP_VERSION_ID < 80000 && expr`, expr cannot run on any targeted PHP version: analyze it without reporting issues.
            $was_hiding_issues = Issue::$is_hiding_issues;
            if (PHPVersionGuard::evaluate($this->code_base, $this->context, $left_node) === false) {
                Issue::$is_hiding_issues = true;
            }
            try {
                $right_context = $this->analyzeAndGetUpdatedContext($context_with_left_condition, $node, $right_node);
                if (BlockExitStatusChecker::willUnconditionallySkipRemainingStatements($right_node, $this->code_base, $context_with_left_condition)) {
                    $context = $context_with_false_left_condition;
                } elseif (ScopeImpactCheckingVisitor::hasPossibleImpact($this->code_base, $context, $right_node)) {
                    // If the expression on the right side does have side effects (e.g. `$cond || $x = foo()`), then we need to merge all possibilities.
                    //
                    // However, if it doesn't have side effects (e.g. `$a && $b` in `var_export($a || $b)`, then adding the inferences is counterproductive)
                    $context = (new ContextMergeVisitor(
                        $context,
                        [$context, $context_with_false_left_condition, $right_context]
                    ))->combineChildContextList();
                }
            } finally {
                Issue::$is_hiding_issues = $was_hiding_issues;
            }
        }

        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * @param Node $node
     * A node to parse (for `||` or `or` operator)
     *
     * @return Context
     * A new context resulting from analyzing this `||` operator.
     */
    public function analyzeBinaryBoolOr(Node $node): Context
    {
        $context = $this->context->withLineNumberStart(
            $node->lineno
        );

        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );

        $left_node = $node->children['left'];
        $right_node = $node->children['right'];

        // With (left) || (right)
        // 1. Update context with any side effects of left
        // 2. Create a context to analyze the right-hand side with any inferences possible from left (e.g. (!($x instanceof MyClass)) || $x->foo()
        // 3. Analyze the right-hand side
        // 4. Merge the possibly evaluated $right_context for the right-hand side into the original context. (The left_node is guaranteed to have been evaluated, so it becomes $context)

        // TODO: Warn about non-node, they're guaranteed to be always false or true
        if ($left_node instanceof Node) {
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $left_node);

            $base_context = $context;
            $base_context_scope = $base_context->getScope();
            if ($base_context_scope instanceof GlobalScope) {
                $base_context = $context->withScope(new BranchScope($base_context_scope));
            }
            $context_with_true_left_condition = (new ConditionVisitor(
                $this->code_base,
                $base_context
            ))($left_node);
            $context_with_false_left_condition = (new NegatedConditionVisitor(
                $this->code_base,
                $base_context
            ))($left_node);
        } else {
            $context_with_false_left_condition = $context;
            $context_with_true_left_condition = $context;
        }

        if ($right_node instanceof Node) {
            // In `PHP_VERSION_ID >= 80000 || expr`, expr cannot run on any targeted PHP version: analyze it without reporting issues.
            $was_hiding_issues = Issue::$is_hiding_issues;
            if (PHPVersionGuard::evaluate($this->code_base, $this->context, $left_node) === true) {
                Issue::$is_hiding_issues = true;
            }
            try {
                $right_context = $this->analyzeAndGetUpdatedContext($context_with_false_left_condition, $node, $right_node);
                if (BlockExitStatusChecker::willUnconditionallySkipRemainingStatements($right_node, $this->code_base, $context_with_false_left_condition)) {
                    $context = $context_with_true_left_condition;
                } elseif (ScopeImpactCheckingVisitor::hasPossibleImpact($this->code_base, $context, $right_node)) {
                    // If the expression on the right side does have side effects (e.g. `$cond || $x = foo()`), then we need to merge all possibilities.
                    //
                    // However, if it doesn't have side effects (e.g. `$a || $b` in `var_export($a || $b)`, then adding the inferences is counterproductive)
                    $context = (new ContextMergeVisitor(
                        $context,
                        // XXX don't merge $context?
                        [$context, $context_with_true_left_condition, $right_context]
                    ))->combineChildContextList();
                }
            } finally {
                Issue::$is_hiding_issues = $was_hiding_issues;
            }
        }

        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * @param Node $node
     * A node to parse (for `??` operator)
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function analyzeBinaryCoalesce(Node $node): Context
    {
        $context = $this->context->withLineNumberStart(
            $node->lineno
        );

        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );

        $left_node = $node->children['left'];
        $right_node = $node->children['right'];

        // With (left) ?? (right)
        // 1. Analyze left and update context with any side effects of left
        // 2. Check if left is always null or never null, if redundant_condition_detection is enabled
        // 3. Analyze right-hand side and update context with any side effects of the right-hand side
        //    (TODO: consider using a branch here for analyzing variable assignments, etc.)
        // 4. Return the updated context

        if ($left_node instanceof Node) {
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $left_node);
        }
        if (Config::getValue('redundant_condition_detection')) {
            // Check for always null or never null values *before* modifying the context with inferences from the right hand side.
            // Useful for analyzing `$x ?? ($x = expr)`
            $this->analyzeBinaryCoalesceForRedundantCondition($context, $node);
        }
        if ($right_node instanceof Node) {
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $right_node);
        }
        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * Returns true if $node represents an expression that can't be undefined
     */
    private static function isAlwaysDefined(Context $context, Node $node): bool
    {
        switch ($node->kind) {
            case ast\AST_VAR:
                $var_name = $node->children['name'];
                if (is_string($var_name) && !$context->isInLoop() && $context->isInFunctionLikeScope() && !Variable::isSuperglobalVariableWithName($var_name)) {
                    $variable = $context->getScope()->getVariableByNameOrNull($var_name);
                    return $variable && !$variable->getUnionType()->isPossiblyUndefined();
                }
                return false;
            case ast\AST_BINARY_OP:
                if ($node->flags === ast\flags\BINARY_COALESCE) {
                    $right_node = $node->children['right'];
                    return !($right_node instanceof Node) || self::isAlwaysDefined($context, $right_node);
                }
                return true;
            case ast\AST_PROP:
            case ast\AST_STATIC_PROP:
            case ast\AST_DIM:
                return false;
            default:
                return true;
        }
    }

    /**
     * Checks if the left hand side of a null coalescing operator is never null or always null
     */
    private function analyzeBinaryCoalesceForRedundantCondition(Context $context, Node $node): void
    {
        $left_node = $node->children['left'];
        $right_node = $node->children['right'];
        // @phan-suppress-next-line PhanPartialTypeMismatchArgumentInternal
        if ($right_node instanceof Node && $right_node->kind === ast\AST_CONST && \strcasecmp($right_node->children['name']->children['name'] ?? '', 'null') === 0) {
            if ($left_node instanceof Node && self::isAlwaysDefined($context, $left_node)) {
                $this->emitIssue(
                    Issue::CoalescingNeverUndefined,
                    $node->lineno,
                    ASTReverter::toShortString($left_node)
                );
            }
        }
        $left = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $left_node);
        if (!$left->hasRealTypeSet()) {
            return;
        }
        $left = $left->getRealUnionType();
        if (!$left->containsNullableOrUndefined()) {
            if (RedundantCondition::shouldNotWarnAboutIssetCheckForNonNullExpression($this->code_base, $context, $left_node)) {
                return;
            }
            RedundantCondition::emitInstance(
                $left_node,
                $this->code_base,
                (clone $context)->withLineNumberStart($node->lineno),
                Issue::CoalescingNeverNull,
                [
                    ASTReverter::toShortString($left_node),
                    $left
                ],
                static function (UnionType $type): bool {
                    return !$type->containsNullableOrUndefined();
                },
                self::canNodeKindBeNull($left_node)
            );
            return;
        } elseif ($left->isNull()) {
            RedundantCondition::emitInstance(
                $left_node,
                $this->code_base,
                (clone $context)->withLineNumberStart($node->lineno),
                Issue::CoalescingAlwaysNull,
                [
                    ASTReverter::toShortString($left_node),
                    $left
                ],
                static function (UnionType $type): bool {
                    return $type->isNull();
                }
            );
            return;
        }
    }

    private static function canNodeKindBeNull(Node|float|int|string $node): bool
    {
        if (!$node instanceof Node) {
            return false;
        }
        // Look at the nodes that can be null
        switch ($node->kind) {
            case ast\AST_CAST:
                return $node->flags === ast\flags\TYPE_NULL;
            case ast\AST_UNARY_OP:
                return $node->flags === ast\flags\UNARY_SILENCE &&
                    self::canNodeKindBeNull($node->children['expr']);
            case ast\AST_BINARY_OP:
                return $node->flags === ast\flags\BINARY_COALESCE &&
                    self::canNodeKindBeNull($node->children['left']) &&
                    self::canNodeKindBeNull($node->children['right']);
            case ast\AST_CONST:
            case ast\AST_VAR:
            case ast\AST_SHELL_EXEC:  // SHELL_EXEC will return null instead of an empty string for no output.
            case ast\AST_INCLUDE_OR_EVAL:
                // $x++, $x--, and --$x return null when $x is null. ++$x doesn't.
            case ast\AST_PRE_INC:
            case ast\AST_PRE_DEC:
            case ast\AST_POST_DEC:
            case ast\AST_YIELD_FROM:
            case ast\AST_YIELD:
            case ast\AST_DIM:
            case ast\AST_PROP:
            case ast\AST_NULLSAFE_PROP:
            case ast\AST_STATIC_PROP:
            case ast\AST_CALL:
            case ast\AST_CLASS_CONST:
            case ast\AST_ASSIGN:
            case ast\AST_ASSIGN_REF:
            case ast\AST_ASSIGN_OP:  // XXX could figure out what kinds of assign ops are guaranteed to be non-null
            case ast\AST_METHOD_CALL:
            case ast\AST_NULLSAFE_METHOD_CALL:
            case ast\AST_STATIC_CALL:
                return true;
            case ast\AST_CONDITIONAL:
                return self::canNodeKindBeNull($node->children['right']);
            default:
                return false;
        }
    }

    public function visitConditional(Node $node): Context
    {
        $context = $this->context->withLineNumberStart(
            $node->lineno
        );

        // Visit the given node populating the code base
        // with anything we learn and get a new context
        // indicating the state of the world within the
        // given node
        // NOTE: unused for AST_CONDITIONAL
        // $context = (new PreOrderAnalysisVisitor(
        //     $this->code_base, $context
        // ))($node);

        // Let any configured plugins do a pre-order
        // analysis of the node.
        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );

        $true_node = $node->children['true'] ?? null;
        $false_node = $node->children['false'] ?? null;

        $cond_node = $node->children['cond'];
        if ($cond_node instanceof Node) {
            // Step into each child node and get an
            // updated context for the node
            // (e.g. there may be assignments such as '($x = foo()) ? $a : $b)
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $cond_node);

            // TODO: Use different contexts and merge those, in case there were assignments or assignments by reference in both sides of the conditional?
            // Reuse the BranchScope (sort of unintuitive). The ConditionVisitor returns a clone and doesn't modify the original.
            $base_context = $context;
            $base_context_scope = $base_context->getScope();
            if ($base_context_scope instanceof GlobalScope) {
                $base_context = $context->withScope(new BranchScope($base_context_scope));
            }
            $true_context = (new ConditionVisitor(
                $this->code_base,
                isset($true_node) ? $base_context : $context  // special case: (($d = foo()) ?: 'fallback')
            ))->__invoke($cond_node);
            $false_context = (new NegatedConditionVisitor(
                $this->code_base,
                $base_context
            ))->__invoke($cond_node);
        } else {
            $true_context = $context;
            $false_context = $context;
            if (Config::getValue('redundant_condition_detection')) {
                (new ConditionVisitor($this->code_base, $context))->warnRedundantOrImpossibleScalar($cond_node);
            }
        }

        $child_context_list = [];
        // A side that cannot run on any targeted PHP version (e.g. `PHP_VERSION_ID < 80000 ? expr : other`) is analyzed without reporting issues.
        $version_guard = PHPVersionGuard::evaluate($this->code_base, $this->context, $cond_node);
        // In the long form, there's a $true_node, but in the short form (?:),
        // $cond_node is the (already processed) value for truthy.
        if ($true_node instanceof Node) {
            $child_context = $version_guard === false
                ? $this->analyzeAndGetUpdatedContextHidingIssues($true_context, $node, $true_node)
                : $this->analyzeAndGetUpdatedContext($true_context, $node, $true_node);
            $child_context_list[] = $child_context;
        }

        if ($false_node instanceof Node) {
            $child_context = $version_guard === true
                ? $this->analyzeAndGetUpdatedContextHidingIssues($false_context, $node, $false_node)
                : $this->analyzeAndGetUpdatedContext($false_context, $node, $false_node);
            $child_context_list[] = $child_context;
        }
        if (count($child_context_list) >= 1) {
            if (count($child_context_list) < 2) {
                $child_context_list[] = $context;
            }
            $context = (new ContextMergeVisitor(
                $context,
                $child_context_list
            ))->combineChildContextList();
        }

        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * @param Node $node
     * An AST node we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after visiting the node
     *
     * @see self::visitClosedContext()
     */
    public function visitClass(Node $node): Context
    {
        return $this->visitClosedContext($node);
    }

    /**
     * @param Node $node
     * An AST node we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after visiting the node
     *
     * @see self::visitClosedContext()
     */
    public function visitMethod(Node $node): Context
    {
        if (self::shouldSkipMethodNode($node)) {
            return $this->context;
        }
        // Make a copy of the internal context so that we don't
        // leak any changes within the method to the
        // outer scope
        $context = $this->context;
        $context->setLineNumberStart($node->lineno);
        $context = $this->preOrderAnalyze($context, $node);
        $quick_mode_function = $this->recordQuickModeFunctionNode($context, $node);

        // With a context that is inside of the node passed
        // to this method, we analyze all children of the
        // node.
        foreach ($node->children as $child_node) {
            // Skip any non Node children.
            if (!($child_node instanceof Node)) {
                continue;
            }

            // Step into each child node and get an
            // updated context for the node
            $this->analyzeAndGetUpdatedContext($context, $node, $child_node);
        }

        $this->postOrderAnalyze($context, $node);
        if ($quick_mode_function) {
            FallbackMethodTypesVisitor::setNodeBeingAnalyzed($quick_mode_function, null);
        }

        // Return the initial context as we exit
        return $this->context;
    }

    /**
     * @param Node $node
     * An AST node of kind ast\AST_FUNC_DECL we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after visiting the node
     *
     * @see self::visitClosedContext()
     */
    public function visitFuncDecl(Node $node): Context
    {
        // Analyze nodes with AST_FUNC_DECL the same way as AST_METHOD
        return $this->visitMethod($node);
    }

    /**
     * @param Node $node
     * An AST node of kind ast\AST_CLOSURE we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after visiting the node
     *
     * @see self::visitClosedContext()
     */
    public function visitClosure(Node $node): Context
    {
        $this->applyInferredClosureScope($node);
        return $this->visitClosedContext($node);
    }

    /**
     * If this closure literal is the direct receiver of `Closure::bind()`, `->bindTo()` or `->call()`
     * with a known class as the scope, analyze its body as if it had `@phan-closure-scope ThatClass`
     * (https://github.com/phan/phan/issues/5260).
     *
     * This reuses the `@phan-closure-scope` machinery of ClosureScope and PreOrderAnalysisVisitor,
     * which reads the override right before the closure's body is analyzed.
     *
     * A closure stored in a variable before being bound is not handled: its body was already analyzed.
     */
    private function applyInferredClosureScope(Node $node): void
    {
        $depth = count($this->parent_node_list);
        $parent = $this->parent_node_list[$depth - 1] ?? null;
        if (!($parent instanceof Node)) {
            return;
        }
        if ($parent->kind === ast\AST_NAMED_ARG) {
            // Closure::bind(closure: function () {...}, ...)
            $depth--;
            $parent = $this->parent_node_list[$depth - 1] ?? null;
            if (!($parent instanceof Node)) {
                return;
            }
        }
        if ($parent->kind === ast\AST_ARG_LIST) {
            // Closure::bind(function () {...}, $newThis, $scope)
            $call = $this->parent_node_list[$depth - 2] ?? null;
            if (!($call instanceof Node) || $call->kind !== ast\AST_STATIC_CALL) {
                return;
            }
            $method = $call->children['method'];
            if (!is_string($method) || \strcasecmp($method, 'bind') !== 0) {
                return;
            }
            $class_node = $call->children['class'];
            if (!($class_node instanceof Node) || $class_node->kind !== ast\AST_NAME) {
                return;
            }
            try {
                $class_type = UnionTypeVisitor::unionTypeFromClassNode($this->code_base, $this->context, $class_node);
            } catch (IssueException | FQSENException) {
                return;
            }
            if ((string)$class_type !== '\Closure') {
                return;
            }
            $args = $this->closureMethodArgsInDeclarationOrder($parent->children, 'bind');
            if (($args[0] ?? null) !== $node) {
                return;
            }
            $new_this_node = $args[1] ?? null;
            $scope_node = $args[2] ?? null;
        } elseif ($parent->kind === ast\AST_METHOD_CALL && $parent->children['expr'] === $node) {
            // (function () {...})->bindTo($newThis, $scope) or (function () {...})->call($newThis, ...)
            $method = $parent->children['method'];
            if (!is_string($method)) {
                return;
            }
            if (\strcasecmp($method, 'bindTo') === 0) {
                $args = $this->closureMethodArgsInDeclarationOrder($parent->children['args']->children, 'bindTo');
                $new_this_node = $args[0] ?? null;
                $scope_node = $args[1] ?? null;
            } elseif (\strcasecmp($method, 'call') === 0) {
                $args = $this->closureMethodArgsInDeclarationOrder($parent->children['args']->children, 'call');
                $new_this_node = $args[0] ?? null;
                $scope_node = $new_this_node;
            } else {
                return;
            }
        } else {
            return;
        }
        if ($scope_node === null) {
            // No scope argument: PHP keeps the declaring scope.
            return;
        }
        $closure_fqsen = FullyQualifiedFunctionName::fromClosureInContext(
            $this->context->withLineNumberStart($node->lineno),
            $node
        );
        if (!$this->code_base->hasFunctionWithFQSEN($closure_fqsen)) {
            return;
        }
        $func = $this->code_base->getFunctionByFQSEN($closure_fqsen);
        $scope = $func->getInternalScope();
        if (!($scope instanceof ClosureScope) || $scope->getOverrideClassFQSEN() !== null) {
            // An explicit @phan-closure-scope annotation wins, and a second analysis pass has nothing to do.
            return;
        }
        $class_fqsen = $this->closureScopeFQSENFromNode($scope_node);
        if ($class_fqsen === null || !$this->code_base->hasClassWithFQSEN($class_fqsen)) {
            // An undeclared class is reported by the normal analysis of the argument.
            return;
        }
        $has_this = true;
        if ($new_this_node !== $scope_node) {
            if (self::isNullLiteral($new_this_node)) {
                // Closure::bind($closure, null, SomeClass::class): the scope applies, but there is no $this.
                $has_this = false;
            } elseif ($new_this_node !== null && !$this->isInstanceOfClass($new_this_node, $class_fqsen)) {
                // The bound object is known to be unrelated to the scope class: don't guess what $this is.
                return;
            }
        }
        $scope->overrideClassFQSEN($class_fqsen);
        $scope->setOverrideHasThis($has_this);
        $func->getContext()->setScope($scope);
    }

    /**
     * Put the arguments of a call to the given method of \Closure in declaration order,
     * so that named arguments (`newScope: Foo::class`) can be looked up by position.
     *
     * @param list<Node|int|string|float> $args
     * @return array<int, Node|int|string|float>
     */
    private function closureMethodArgsInDeclarationOrder(array $args, string $method_name): array
    {
        // @phan-suppress-next-line PhanThrowTypeAbsentForCall this is valid
        $method_fqsen = FullyQualifiedMethodName::make(FullyQualifiedClassName::fromFullyQualifiedString('\Closure'), $method_name);
        if (!$this->code_base->hasMethodWithFQSEN($method_fqsen)) {
            return $args;
        }
        return ArgumentType::normalizeNamedArgs($args, $this->code_base->getMethodByFQSEN($method_fqsen));
    }

    private static function isNullLiteral(Node|string|int|float|null $node): bool
    {
        return $node instanceof Node
            && $node->kind === ast\AST_CONST
            && \strcasecmp((string)($node->children['name']->children['name'] ?? ''), 'null') === 0;
    }

    /**
     * Whether the object expression $node may be an instance of $class_fqsen (or of one of its parent classes,
     * since the declared type of an expression may be a parent class of its runtime class).
     * True when the expression's class is unknown.
     */
    private function isInstanceOfClass(Node|string|int|float $node, FullyQualifiedClassName $class_fqsen): bool
    {
        $this_fqsen = $this->closureScopeFQSENFromNode($node);
        if ($this_fqsen === null || !$this->code_base->hasClassWithFQSEN($this_fqsen)) {
            return true;
        }
        if ((string)$this_fqsen === (string)$class_fqsen) {
            return true;
        }
        $this_type = $this_fqsen->asType();
        $scope_type = $class_fqsen->asType();
        return $this_type->isSubclassOf($scope_type, $this->code_base) || $scope_type->isSubclassOf($this_type, $this->code_base);
    }

    /**
     * Resolve the scope argument of Closure::bind()/bindTo()/call() to a single class, if possible.
     */
    private function closureScopeFQSENFromNode(Node|string|int|float $scope_node): ?FullyQualifiedClassName
    {
        if (is_string($scope_node)) {
            // 'static' keeps the current scope; 'self' and 'parent' are not meaningful as a literal here.
            if (\in_array(\strtolower($scope_node), ['static', 'self', 'parent'], true)) {
                return null;
            }
            try {
                return FullyQualifiedClassName::fromFullyQualifiedString('\\' . \ltrim($scope_node, '\\'));
            } catch (FQSENException) {
                return null;
            }
        }
        if (!($scope_node instanceof Node)) {
            return null;
        }
        try {
            if ($scope_node->kind === ast\AST_CLASS_NAME && ($scope_node->children['class']->kind ?? null) === ast\AST_NAME) {
                // Foo::class
                $union_type = UnionTypeVisitor::unionTypeFromClassNode($this->code_base, $this->context, $scope_node->children['class']);
            } else {
                // $obj, new Foo(), $this, ... : the scope becomes the class of that object.
                // Don't let unionTypeFromNode emit issues here; the argument is analyzed normally later.
                $union_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $scope_node, false);
            }
        } catch (IssueException | FQSENException | NodeException) {
            return null;
        }
        // Only a single, non-nullable class is used (e.g. `?Foo` or `Foo|Bar` is not).
        // The declared type may be a parent class of the runtime class; Phan then analyzes the closure
        // as that parent class, as it does with an explicit @phan-closure-scope naming a parent class.
        $result = null;
        foreach ($union_type->getTypeSet() as $type) {
            if ($type->isNullable() || $type->isNativeType() || $type->isSelfType() || $type->isStaticType() || !$type->isObjectWithKnownFQSEN()) {
                return null;
            }
            $fqsen = $type->asFQSEN();
            if (!($fqsen instanceof FullyQualifiedClassName)) {
                return null;
            }
            if ($result !== null && (string)$result !== (string)$fqsen) {
                // More than one possible class: don't guess.
                return null;
            }
            $result = $fqsen;
        }
        return $result;
    }

    /**
     * @param Node $node
     * An AST node of kind ast\AST_ARROW_FUNC we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after visiting the node
     *
     * @see self::visitClosedContext()
     */
    public function visitArrowFunc(Node $node): Context
    {
        $this->applyInferredClosureScope($node);
        return $this->visitClosedContext($node);
    }

    /**
     * Run the common steps for pre-order analysis phase of a Node.
     *
     * 1. Run the pre-order analysis steps, updating the context and scope
     * 2. Run plugins with pre-order steps, usually (but not always) updating the context and scope.
     *
     * @param Context $context - The context before pre-order analysis
     *
     * @param Node $node
     * An AST node we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after pre-order analysis of the node
     */
    private function preOrderAnalyze(Context $context, Node $node): Context
    {
        // Visit the given node populating the code base
        // with anything we learn and get a new context
        // indicating the state of the world within the
        // given node
        // Equivalent to (new PostOrderAnalysisVisitor(...)($node)) but faster than using __invoke()
        $context = (new PreOrderAnalysisVisitor(
            $this->code_base,
            $context
        ))->{Element::VISIT_LOOKUP_TABLE[$node->kind] ?? 'handleMissingNodeKind'}($node);

        // Let any configured plugins do a pre-order
        // analysis of the node.
        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );
        return $context;
    }

    /**
     * Common options for post-order analysis phase of a Node.
     *
     * 1. Run analysis steps and update the scope and context
     * 2. Run plugins (usually (but not always) without updating the scope)
     *
     * @param Context $context - The context before post-order analysis
     *
     * @param Node $node
     * An AST node we'd like to analyze the statements for
     *
     * @return Context
     * The updated context after post-order analysis of the node
     */
    private function postOrderAnalyze(Context $context, Node $node): Context
    {
        // Now that we know all about our context (like what
        // 'self' means), we can analyze statements like
        // assignments and method calls.
        // Equivalent to (new PostOrderAnalysisVisitor(...)($node)) but faster than using __invoke()
        $context = (new PostOrderAnalysisVisitor(
            $this->code_base,
            $context->withLineNumberStart($node->lineno),
            $this->parent_node_list
        ))->{Element::VISIT_LOOKUP_TABLE[$node->kind] ?? 'handleMissingNodeKind'}($node);

        // let any configured plugins analyze the node
        ConfigPluginSet::instance()->postAnalyzeNode(
            $this->code_base,
            $context,
            $node,
            $this->parent_node_list
        );
        return $context;
    }

    /**
     * Analyzes a node of type \ast\AST_GROUP_USE
     * This is the same as visit(), but does not recurse into the child nodes.
     *
     * If this function override didn't exist,
     * then visit() would recurse into \ast\AST_USE,
     * which would lack part of the namespace.
     * (E.g. for use \NS\{const X, const Y}, we don't want to analyze const X or const Y
     * without the preceding \NS\)
     */
    public function visitGroupUse(Node $node): Context
    {
        $context = $this->context->withLineNumberStart(
            $node->lineno
        );

        // Visit the given node populating the code base
        // with anything we learn and get a new context
        // indicating the state of the world within the
        // given node
        $context = (new PreOrderAnalysisVisitor(
            $this->code_base,
            $context
        ))->{Element::VISIT_LOOKUP_TABLE[$node->kind] ?? 'handleMissingNodeKind'}($node);

        // Let any configured plugins do a pre-order
        // analysis of the node.
        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );

        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * @param Node $node
     * An AST node we'd like to analyze the statements for
     * @see self::visit() - This is similar to visit() except that the check if $is_static requires parent_node,
     * so PreOrderAnalysisVisitor can't be used to modify the Context.
     *
     * @return Context
     * The updated context after visiting the node
     */
    public function visitPropElem(Node $node): Context
    {
        $prop_name = (string)$node->children['name'];

        $context = $this->context;
        $class = $context->getClassInScope($this->code_base);

        $context = $this->context->withScope(new PropertyScope(
            $context->getScope(),
            FullyQualifiedPropertyName::make($class->getFQSEN(), $prop_name)
        ))->withLineNumberStart(
            $node->lineno
        );

        // Don't bother calling PreOrderAnalysisVisitor, it does nothing

        // Let any configured plugins do a pre-order
        // analysis of the node.
        ConfigPluginSet::instance()->preAnalyzeNode(
            $this->code_base,
            $context,
            $node
        );

        // With a context that is inside of the node passed
        // to this method, we analyze all children of the
        // node.
        $default = $node->children['default'] ?? null;
        if ($default instanceof Node) {
            // Step into each child node and get an
            // updated context for the node
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $default);
        }

        // Recurse into property hook bodies so that function/class references
        // inside hooks are tracked (prevents false PhanUnreferencedUseFunction, etc.)
        $hooks = $node->children['hooks'] ?? null;
        if ($hooks instanceof Node) {
            $this->analyzeAndGetUpdatedContext($context, $node, $hooks);
        }

        return $this->postOrderAnalyze($context, $node);
    }

    /**
     * Visit a property hook (AST_PROPERTY_HOOK) to set up a function-like scope
     * so that hook bodies are properly analyzed with $this and parameters available.
     *
     * Without this, function/class references inside hook bodies would not be
     * tracked, causing false PhanUnreferencedUseFunction warnings.
     *
     * @param Node $node
     * A node of kind AST_PROPERTY_HOOK
     *
     * @return Context
     * The updated context after visiting the node
     */
    public function visitPropertyHook(Node $node): Context
    {
        $context = $this->context;
        $context->setLineNumberStart($node->lineno);

        $hook_name = (string)$node->children['name'];
        $scope = $context->getScope();
        $clazz = $context->isInClassScope() ? $context->getClassInScope($this->code_base) : null;
        if ($clazz && !$scope->isInPropertyScope()) {
            // A hook of a promoted constructor property. It is not part of the body of the constructor:
            // the parameters of the constructor are not in scope, and `return` returns from the hook.
            $param_node = $this->getPromotedPropertyParamNode();
            if ($param_node) {
                $scope = new PropertyScope(
                    $clazz->getInternalScope(),
                    FullyQualifiedPropertyName::make($clazz->getFQSEN(), (string)$param_node->children['name'])
                );
            }
        }
        if (!$scope->isInPropertyScope()) {
            // Unexpected: analyze the body in the current scope.
            $hook_context = $context->withScope(new BranchScope($scope));
        } else {
            // Create a branch scope for the hook body rather than a FunctionLikeScope,
            // because hooks don't have their own method FQSEN in the codebase.
            $hook_context = $context->withScope(
                new PropertyHookScope($scope, $scope->getPropertyFQSEN(), $hook_name)
            );
        }

        // Add $this — hooks are always non-static, but the parent PropertyScope
        // is a ClosedScope that doesn't inherit $this from the class scope.
        if ($clazz && $clazz->getInternalScope()->hasVariableWithName('this')) {
            $hook_context->addScopeVariable(
                $clazz->getInternalScope()->getVariableByName('this')
            );
        }

        // Add hook parameters to scope (set hooks have a parameter)
        $params_node = $node->children['params'] ?? null;
        if ($params_node instanceof Node) {
            foreach (Parameter::listFromNode($hook_context, $this->code_base, $params_node) as $parameter) {
                $hook_context->addScopeVariable(
                    $parameter->cloneAsNonVariadic()
                );
            }
        } elseif ($hook_name === 'set') {
            // Set hooks without explicit params have an implicit $value variable
            // with the property's declared type (PHP 8.4 semantics)
            if ($scope->isInPropertyScope()) {
                $property_fqsen = $scope->getPropertyFQSEN();
                if ($this->code_base->hasPropertyWithFQSEN($property_fqsen)) {
                    $property = $this->code_base->getPropertyByFQSEN($property_fqsen);
                    $hook_context->addScopeVariable(
                        new Variable($hook_context, 'value', $property->getUnionType(), 0)
                    );
                }
            }
        }

        // Recurse into children (params, stmts, etc.)
        foreach ($node->children as $child_node) {
            if (!($child_node instanceof Node)) {
                continue;
            }
            $this->analyzeAndGetUpdatedContext($hook_context, $node, $child_node);
        }

        $this->postOrderAnalyze($hook_context, $node);

        // Return the outer context — hook is a closed scope
        return $this->context;
    }

    /**
     * @return ?Node the node of kind ast\AST_PARAM declaring the promoted constructor property that the hook being visited belongs to
     */
    private function getPromotedPropertyParamNode(): ?Node
    {
        for ($i = \count($this->parent_node_list) - 1; $i >= 0; $i--) {
            $parent_node = $this->parent_node_list[$i];
            if ($parent_node->kind === ast\AST_PARAM) {
                return $parent_node;
            }
            if ($parent_node->kind !== ast\AST_STMT_LIST) {
                break;
            }
        }
        return null;
    }

    /**
     * Visit a class constant element (AST_CONST_ELEM) to set up proper scope
     * for suppression annotations on the constant's PHPDoc.
     *
     * This is necessary to fix issue #4461 where @suppress annotations on class
     * constants are ignored because the context doesn't have the constant's scope.
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitConstElem(Node $node): Context
    {
        $context = $this->context;

        // Only create a ClassConstantScope for class constants, not global constants
        if ($context->isInClassScope()) {
            $const_name = (string)$node->children['name'];
            $class = $context->getClassInScope($this->code_base);

            $context = $this->context->withScope(new ClassConstantScope(
                $context->getScope(),
                FullyQualifiedClassConstantName::make($class->getFQSEN(), $const_name)
            ))->withLineNumberStart(
                $node->lineno
            );

            // Don't bother calling PreOrderAnalysisVisitor, it does nothing

            // Let any configured plugins do a pre-order
            // analysis of the node.
            ConfigPluginSet::instance()->preAnalyzeNode(
                $this->code_base,
                $context,
                $node
            );
        }

        // With a context that is inside of the node passed
        // to this method, we analyze all children of the
        // node.
        $value = $node->children['value'] ?? null;
        if ($value instanceof Node) {
            // Step into each child node and get an
            // updated context for the node
            $context = $this->analyzeAndGetUpdatedContext($context, $node, $value);
        }

        return $this->postOrderAnalyze($context, $node);
    }
}

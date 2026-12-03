<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast\Node;
use Phan\AST\PhanAnnotationAdder;
use Phan\BlockAnalysisVisitor;
use Phan\CodeBase;
use Phan\Config;
use Phan\Language\Context;
use Phan\Language\Element\Parameter;
use Phan\Language\Scope\ClosedScope;

/**
 * Objects implementing this trait store a handle to
 * the AST node that defines them and allows us to
 * reanalyze them later on
 */
trait Analyzable
{

    /**
     * @var Node
     * The AST Node defining this object. We keep a
     * reference to this so that we can come to it
     * and
     */
    private $node = null;

    /**
     * @var int
     * The depth of recursion on this analyzable
     * object
     */
    private static $recursion_depth = 0;

    /**
     * @var int
     * The depth of nested calls of analyzeWithPluginRecursionLimit() (separate from $recursion_depth)
     */
    private static $plugin_recursion_depth = 0;

    /**
     * Records a change of the state owned by this element (TypedElement::bumpStateVersion())
     */
    abstract protected function bumpStateVersion(): void;

    /** @return list<Parameter> the parameters (FunctionTrait::getParameterList()) */
    abstract public function getParameterList();

    /** Returns the scope of the body (ClosedScopeElement::getInternalScope()) */
    abstract public function getInternalScope(): ClosedScope;

    /** Sets the scope of the body (ClosedScopeElement::setInternalScope()) */
    abstract public function setInternalScope(ClosedScope $internal_scope): void;

    /**
     * Keep a reference to the Node which declared this analyzable object so that we can use it later.
     *
     * @param Node $node
     * The AST Node defining this object.
     */
    public function setNode(Node $node): void
    {
        // Don't waste the memory if we're in quick mode
        if (Config::get_quick_mode()) {
            return;
        }

        $this->bumpStateVersion();
        $this->node = $node;
    }

    /**
     * @return bool
     * True if we have a node defined on this object
     */
    public function hasNode(): bool
    {
        return $this->node !== null;
    }

    /**
     * @return Node
     * The AST node associated with this object
     * NOTE: This is non-null if hasNode is true
     * @suppress PhanTypeMismatchDeclaredReturnNullable
     */
    public function getNode(): ?Node
    {
        return $this->node;
    }

    /**
     * Clears the node so that it won't be used for analysis.
     * @suppress PhanTypeMismatchPropertyProbablyReal
     */
    protected function clearNode(): void
    {
        $this->bumpStateVersion();
        $this->node = null;
    }

    /**
     * Ensure that annotations about what flags a function declaration has have been added
     * @suppress PhanUndeclaredProperty deliberately using dynamic properties
     */
    public static function ensureDidAnnotate(Node $node): void
    {
        if (!isset($node->did_annotate_node)) {
            // Set this to true to indicate that this node has already
            // been annotated with any extra information
            // from the class.
            // (Nodes for a FunctionInterface can be both from the parse phase and the analysis phase)
            $node->did_annotate_node = true;
            PhanAnnotationAdder::applyToScope($node);
        }
    }

    /**
     * @return Context
     * Analyze the node associated with this object
     * in the given context
     * @suppress PhanUnreferencedPublicMethod phan has issues with dead code detection with traits and interfaces
     */
    public function analyze(Context $context, CodeBase $code_base): Context
    {
        // Don't do anything if we care about being
        // fast
        if (Config::get_quick_mode()) {
            return $context;
        }

        $definition_node = $this->node;
        if (!$definition_node) {
            return $context;
        }
        static::ensureDidAnnotate($definition_node);

        // Closures depend on the context surrounding them such
        // as for getting `use(...)` variables. Since we don't
        // have them, we can't re-analyze them until we change
        // that.
        //
        // TODO: Store the parent context on Analyzable objects
        if ($definition_node->kind === \ast\AST_CLOSURE) {
            // TODO: Pick up 'uses' when this is a closure invoked inline (e.g. array_map(function($x) use($localVar) {...}, args
            // TODO: Investigate replacing the types of these with 'mixed' for quick mode re-analysis, or checking if the type will never vary.
            if (isset($definition_node->children['uses'])) {
                return $context;
            }
        }
        // Stop upon reaching the maximum depth
        if (self::$recursion_depth >= self::getMaxRecursionDepth()) {
            return $context;
        }

        self::$recursion_depth++;

        try {
            // Analyze the node in a cloned context so that we
            // don't overwrite anything
            return (new BlockAnalysisVisitor($code_base, clone($context)))->__invoke(
                $definition_node
            );
        } finally {
            self::$recursion_depth--;
        }
    }

    /**
     * For plugins that analyze a function or method on demand: analyzes the node of the declaration in a clone of $context,
     * as analyze() does, but limited by the plugin's own $max_depth instead of the config setting `maximum_recursion_depth`.
     *
     * The nesting of these calls is counted separately from Phan's own recursion depth (getRecursionDepth()):
     * a call is not blocked by Phan's limit and does not use up any of it, and the analyses that Phan does itself
     * inside the body (e.g. of a called method with the types of the arguments) are done or skipped as they would be at Phan's current depth.
     * Like Phan's own depth, the depth is counted separately for methods (Method) and for functions and closures (Func).
     *
     * The plugin is responsible for:
     * - choosing $max_depth: it is the only protection against infinite recursion (e.g. a function that calls itself, when the plugin analyzes each callee).
     *   The body is not analyzed if this many of these calls are already in progress (so 0 never analyzes).
     * - not analyzing more than needed (e.g. the function being analyzed when it is reached again): Phan does not skip a body that was already analyzed.
     *
     * The parameters have their declared types in the body, also when Phan's depth is not 0
     * (where PreOrderAnalysisVisitor leaves the parameters in the scope as the caller set them, for an analysis with the types of the arguments).
     * A method node that Phan marked as already analyzed (BlockAnalysisVisitor::markMethodNodeAsAlreadyAnalyzed()) is analyzed, and stays marked for Phan.
     * Like analyze(), this does nothing in quick mode, or for a closure with `use` variables.
     */
    public function analyzeWithPluginRecursionLimit(Context $context, CodeBase $code_base, int $max_depth): Context
    {
        $definition_node = $this->node;
        if (Config::get_quick_mode() || !$definition_node || self::$plugin_recursion_depth >= $max_depth) {
            return $context;
        }
        static::ensureDidAnnotate($definition_node);
        if ($definition_node->kind === \ast\AST_CLOSURE && isset($definition_node->children['uses'])) {
            return $context;
        }
        // PreOrderAnalysisVisitor::visitMethod() uses the scope of the method of the class of $context (e.g. of the parent class for an inherited method)
        $owner = $definition_node->kind === \ast\AST_METHOD && $context->isInClassScope()
            ? $context->getClassInScope($code_base)->getMethodByName($code_base, (string)$definition_node->children['name'])
            : $this;
        $original_scope = null;
        if (self::$recursion_depth !== 0) {
            $original_scope = $owner->getInternalScope();
            $scope = clone $original_scope;
            foreach ($owner->getParameterList() as $parameter) {
                $scope->addVariable($parameter->cloneForFunctionScope());
            }
            $owner->setInternalScope($scope);
        }
        // Analyze a method node that Phan marked as already analyzed (the mark is for Phan's own next analysis of the node, so it is put back)
        $was_marked = BlockAnalysisVisitor::shouldSkipMethodNode($definition_node);
        self::$plugin_recursion_depth++;
        try {
            return (new BlockAnalysisVisitor($code_base, clone($context)))->__invoke($definition_node);
        } finally {
            self::$plugin_recursion_depth--;
            if ($original_scope) {
                $owner->setInternalScope($original_scope);
            }
            if ($was_marked) {
                BlockAnalysisVisitor::markMethodNodeAsAlreadyAnalyzed($definition_node);
            }
        }
    }

    /**
     * Gets the recursion depth. Starts at 0, increases the deeper the recursion goes
     */
    public function getRecursionDepth(): int
    {
        return self::$recursion_depth;
    }

    /**
     * Gets the maximum recursion depth.
     */
    public static function getMaxRecursionDepth(): int
    {
        return Config::getValue('maximum_recursion_depth');
    }
}

<?php

declare(strict_types=1);

namespace Phan\Plugin\Internal\UseReturnValuePlugin;

use ast;
use ast\Node;
use Exception;
use Phan\Analysis\BlockExitStatusChecker;
use Phan\AST\ASTReverter;
use Phan\AST\ContextNode;
use Phan\Config;
use Phan\Exception\CodeBaseException;
use Phan\Language\Element\Func;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Element\Method;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Plugin\Internal\UseReturnValuePlugin;
use Phan\PluginV3\PluginAwarePostAnalysisVisitor;
use WeakMap;

use function is_array;
use function iterator_to_array;

/**
 * 1. Checks for invocations of functions/methods where the return value should be used.
 *    Also, gathers statistics on how often those functions/methods are used.
 * 2. Checks for invocations of functions/methods that return 'never' but the return value gets used.
 *    e.g. $x = alwaysExits();
 *
 */
class UseReturnValueVisitor extends PluginAwarePostAnalysisVisitor
{
    /** @var list<Node> set by plugin framework */
    protected $parent_node_list;

    /**
     * Skip unary ops when determining the parent node.
     * E.g. for `@foo();`, the parent node is AST_STMT_LIST (which we infer means the result is unused)
     * For `$x = +foo();` the parent node is AST_ASSIGN.
     * @return array{0:?Node,1:bool} - [$parent, $used]
     * $used is whether the expression is used - it should only be checked if the parent is known.
     */
    private function findNonUnaryParentNode(Node $node): array
    {
        $parent = \end($this->parent_node_list);
        if (!$parent) {
            return [null, true];
        }
        while (true) {
            switch ($parent->kind) {
                case ast\AST_UNARY_OP:
                    break;
                case ast\AST_CONDITIONAL:
                    if ($node === $parent->children['cond']) {
                        return [null, true];
                    }
                    break;
                case ast\AST_BINARY_OP:
                    if (!\in_array($parent->flags, [ast\flags\BINARY_COALESCE, ast\flags\BINARY_BOOL_OR, ast\flags\BINARY_BOOL_AND], true) || $node !== $parent->children['right']) {
                        return [null, true];
                    }
                    break;
                default:
                    break 2;
            }

            $node = $parent;
            $parent = \prev($this->parent_node_list);
            if (!$parent) {
                return [null, true];
            }
        }
        switch ($parent->kind) {
            case ast\AST_STMT_LIST:
                return [$parent, false];
            case ast\AST_EXPR_LIST:
                return [$parent, $this->isUsedExpressionInExprList($node, $parent)];
        }
        return [$parent, true];
    }

    /**
     * Find the parent node for the purpose of checking if the usage is safe
     *
     * @return array{0:?Node,1:bool} - [$parent, $used]
     * $used is whether the expression is used - it should only be checked if the parent is known.
     *
     * (Also return the parent node to make debugging easier)
     */
    private function findParentNodeForCheckingNeverType(Node $node): array
    {
        $parent = \end($this->parent_node_list);
        if (!$parent) {
            return [null, true];
        }
        switch ($parent->kind) {
            case ast\AST_CONDITIONAL:
                return [$parent, $node === $parent->children['cond']];
            case ast\AST_BINARY_OP:
                return [$parent, !\in_array($parent->flags, [ast\flags\BINARY_COALESCE, ast\flags\BINARY_BOOL_OR, ast\flags\BINARY_BOOL_AND], true) || $node !== $parent->children['right']];
            case ast\AST_STMT_LIST:
                return [$parent, false];
            case ast\AST_EXPR_LIST:
                return [$parent, $this->isUsedExpressionInExprList($node, $parent)];
            case ast\AST_RETURN:
                // `fn () => fail()`: the body of an arrow function is an implicit return,
                // and there is no other way to write an arrow function that never returns.
                $grandparent = \prev($this->parent_node_list);
                return [$parent, !($grandparent instanceof Node && $grandparent->kind === ast\AST_ARROW_FUNC && $grandparent->children['stmts'] === $parent)];
        }
        return [$parent, true];
    }

    private function isUsedExpressionInExprList(Node $node, Node $parent): bool
    {
        $grandparent = \prev($this->parent_node_list);
        if (!$grandparent instanceof Node) {
            return false;
        }
        if ($grandparent->kind === ast\AST_MATCH_ARM) {
            // `match (true) { is_string($v), is_int($v) => ... }`: each condition of an arm is compared with the subject.
            return true;
        }
        // In the condition list of a `for`, only the last value is used.
        return $node === \end($parent->children) && $parent === ($grandparent->children['cond'] ?? null);
    }

    public function visitExit(Node $node): void
    {
        $used = $this->findParentNodeForCheckingNeverType($node)[1];
        if (!$used) {
            return;
        }
        // To reduce false positives, only emit this issue if all functions have the same return type
        $this->emitPluginIssue(
            $this->code_base,
            (clone $this->context)->withLineNumberStart($node->lineno),
            UseReturnValuePlugin::UseReturnValueOfNever,
            "Saw use of value of expression {CODE} which likely uses the {CODE} statement with a return type of '{TYPE}' - this will not return normally",
            [ASTReverter::toShortString($node), 'exit', 'never']
        );
    }

    /**
     * @param Node $node a node of type AST_CALL
     * @override
     */
    public function visitCall(Node $node): void
    {
        $used = $this->findNonUnaryParentNode($node)[1];
        if (!$used && $node->children['args']->kind === ast\AST_CALLABLE_CONVERT) {
            $this->warnUnusedCallableConvert($node);
            return;
        }
        //fwrite(STDERR, "Saw parent of type " . ast\get_kind_name($parent->kind)  . "\n");

        $expression = $node->children['expr'];
        try {
            $function_list = (new ContextNode(
                $this->code_base,
                $this->context,
                $expression
            ))->getFunctionFromNode();

            // Convert the generator to an array so that iterating over it will not consume the elements
            if (!is_array($function_list)) {
                $function_list = iterator_to_array($function_list, false);
            }
            $this->checkIfUsingFunctionThatNeverReturns($function_list, $node);
            if ($used && !UseReturnValuePlugin::$use_dynamic) {
                return;
            }
            if (!$used && $this->isJsonDecodeForValidation($node, $function_list)) {
                return;
            }

            foreach ($function_list as $function) {
                $this->checkUseReturnValueGenerator($function, $node);
                if ($function instanceof Method) {
                    $fqsen = $function->getDefiningFQSEN()->__toString();
                } else {
                    $fqsen = $function->getFQSEN()->__toString();
                }
                if (!UseReturnValuePlugin::$use_dynamic) {
                    $this->quickWarn($function, $fqsen, $node);
                    continue;
                }
                if ($function instanceof Func && $function->isClosure()) {
                    continue;
                }
                $counter = UseReturnValuePlugin::$stats[$fqsen] ?? null;
                if (!$counter) {
                    UseReturnValuePlugin::$stats[$fqsen] = $counter = new StatsForFQSEN($function);
                }
                $key = $this->context->__toString();
                if ($used) {
                    $counter->used_locations[$key] = $this->context;
                } else {
                    $counter->unused_locations[$key] = $this->context;
                }
            }
        } catch (CodeBaseException) {
        }
    }

    /**
     * @param Node $node a call of which the result is not used
     * @param array<mixed,FunctionInterface> $function_list the functions that it may call
     * @return bool whether this is `json_decode()` that is called to check that a string is JSON:
     * with `JSON_THROW_ON_ERROR` in an argument, or in a function (or a file, outside of functions) that calls
     * `json_last_error()` or `json_last_error_msg()`.
     */
    private function isJsonDecodeForValidation(Node $node, array $function_list): bool
    {
        $is_json_decode = false;
        foreach ($function_list as $function) {
            // (Also for `use function json_decode as decode;`)
            if ($function->getFQSEN()->__toString() !== '\json_decode') {
                return false;
            }
            $is_json_decode = true;
        }
        if (!$is_json_decode) {
            return false;
        }
        if (self::containsNameIn($node->children['args'], ast\AST_CONST, ['json_throw_on_error' => true])) {
            return true;
        }
        // The function that the call is in, or the file
        $scope_node = $this->parent_node_list[0] ?? null;
        for ($i = \count($this->parent_node_list) - 1; $i >= 0; $i--) {
            $parent = $this->parent_node_list[$i];
            if (\in_array($parent->kind, self::FUNCTION_LIKE_KINDS, true)) {
                $scope_node = $parent->children['stmts'] ?? null;
                break;
            }
        }
        if (!($scope_node instanceof Node)) {
            return false;
        }
        // (Looked for once for each function or file)
        self::$checks_json_error_cache ??= new WeakMap();
        return self::$checks_json_error_cache[$scope_node]
            ??= self::containsNameIn($scope_node, ast\AST_CALL, ['json_last_error' => true, 'json_last_error_msg' => true]);
    }

    private const FUNCTION_LIKE_KINDS = [ast\AST_FUNC_DECL, ast\AST_METHOD, ast\AST_CLOSURE, ast\AST_ARROW_FUNC, ast\AST_PROPERTY_HOOK];

    /** @var ?WeakMap<Node,bool> whether the statements of a function or a file call json_last_error() or json_last_error_msg() */
    private static $checks_json_error_cache;

    /**
     * @param int $kind ast\AST_CALL or ast\AST_CONST
     * @param array<string,true> $names names in lower case
     * @return bool whether $node has a call of a function, or a use of a constant, with one of these names.
     * Not in the functions, closures and classes that are declared in $node: what they call is not called by running $node.
     */
    private static function containsNameIn(Node $node, int $kind, array $names): bool
    {
        // (`json_last_error(...)` creates a closure and checks nothing)
        if ($node->kind === $kind && ($kind !== ast\AST_CALL || $node->children['args']->kind !== ast\AST_CALLABLE_CONVERT)) {
            $name = $node->children[$kind === ast\AST_CALL ? 'expr' : 'name']->children['name'] ?? null;
            if (\is_string($name) && isset($names[\strtolower(\ltrim($name, '\\'))])) {
                return true;
            }
        }
        foreach ($node->children as $child) {
            if (!($child instanceof Node) || $child->kind === ast\AST_CLASS || \in_array($child->kind, self::FUNCTION_LIKE_KINDS, true)) {
                continue;
            }
            if (self::containsNameIn($child, $kind, $names)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Does what this calls depend on a variable or property, in a function that contains `goto`?
     * (`$var->method()`, `$this->method()`, `$var?->method()`, `$var::method()`, `$var()`, `f($var)->method()`,
     * but not `f()`, `C::method()` or `(new C())->method()`)
     *
     * The inferred type is then not reliable enough to mark the call as never returning: types are inferred as if `goto` did not jump,
     * and the jump may skip the assignment or the check that the type comes from.
     * (`$x = new A(); if ($c) { goto done; } $x = new B(); done: $x->run();`)
     */
    private function isCallOnVariableInFunctionWithGoto(Node $node): bool
    {
        $target = $node->children[$node->kind === ast\AST_STATIC_CALL ? 'class' : 'expr'] ?? null;
        if (!($target instanceof Node) || !self::dependsOnVariable($target)) {
            return false;
        }
        $scope_node = $this->parent_node_list[0] ?? null;
        for ($i = \count($this->parent_node_list) - 1; $i >= 0; $i--) {
            $parent = $this->parent_node_list[$i];
            if (\in_array($parent->kind, [ast\AST_FUNC_DECL, ast\AST_METHOD, ast\AST_CLOSURE, ast\AST_ARROW_FUNC], true)) {
                $scope_node = $parent->children['stmts'];
                break;
            }
        }
        if (!($scope_node instanceof Node)) {
            return false;
        }
        // (Cached: a visitor is created for each node)
        self::$contains_goto_cache ??= new WeakMap();
        return self::$contains_goto_cache[$scope_node] ??= BlockExitStatusChecker::containsGoto($scope_node);
    }

    /** @var ?WeakMap<Node,bool> whether the body of a function contains `goto` */
    private static $contains_goto_cache;

    /**
     * @return bool whether the value of $node depends on a variable (including $this and the variables used by a closure) or on a property
     */
    private static function dependsOnVariable(Node $node): bool
    {
        switch ($node->kind) {
            case ast\AST_VAR:
            case ast\AST_PROP:
            case ast\AST_NULLSAFE_PROP:
            case ast\AST_STATIC_PROP:
                return true;
            case ast\AST_NEW:
                // The arguments don't change the class of the object.
                $class = $node->children['class'];
                return $class instanceof Node && $class->kind !== ast\AST_CLASS && self::dependsOnVariable($class);
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node && self::dependsOnVariable($child)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<FunctionInterface> $function_list
     */
    private function checkIfUsingFunctionThatNeverReturns(array $function_list, Node $node): void
    {
        if (!$function_list) {
            return;
        }
        if ($node->children['args']->kind === ast\AST_CALLABLE_CONVERT) {
            // This isn't calling the function, it's creating a closure.
            return;
        }
        foreach ($function_list as $function) {
            if (!$function->getUnionType()->isNeverType()) {
                return;
            }
        }
        if (Config::getValue('dead_code_detection_treat_never_type_as_unreachable') && !$this->isCallOnVariableInFunctionWithGoto($node)) {
            // We now know that this is AST_CALL, AST_STATIC_CALL, or AST_METHOD_CALL
            // Mark this to affect BlockExitStatusChecker
            $node->flags = (($node->flags & ~BlockExitStatusChecker::STATUS_PROCEED) | BlockExitStatusChecker::STATUS_THROW);
        }

        $used = $this->findParentNodeForCheckingNeverType($node)[1];
        if (!$used) {
            // Don't warn about $x = value() ?? exit('expected non-null')
            return;
        }

        // To reduce false positives, only emit this issue if all functions have the same return type
        $this->emitPluginIssue(
            $this->code_base,
            (clone $this->context)->withLineNumberStart($node->lineno),
            UseReturnValuePlugin::UseReturnValueOfNever,
            "Saw use of value of expression {CODE} which likely uses the function {FUNCTIONLIKE} with a return type of '{TYPE}' - this will not return normally",
            [ASTReverter::toShortString($node), $function->getRepresentationForIssue(true), 'never']
        );
    }

    /**
     * Checks if a method has unnecessary branches leading to the same returned value
     *
     * @param Node $node a node of type AST_METHOD
     * @override
     */
    public function visitMethod(Node $node): void
    {
        $this->analyzeFunctionLike($node);
    }

    /**
     * Checks if a global function has unnecessary branches leading to the same returned value
     *
     * @param Node $node a node of type AST_FUNC_DECL
     * @override
     */
    public function visitFuncDecl(Node $node): void
    {
        $this->analyzeFunctionLike($node);
    }

    /**
     * Checks if a closure has unnecessary branches leading to the same returned value
     *
     * NOTE: There is no need to implement this for AST_ARROW_FUNC,
     * which is currently limited to only one possible returned expression.
     * @param Node $node a node of type AST_CLOSURE
     * @override
     */
    public function visitClosure(Node $node): void
    {
        $this->analyzeFunctionLike($node);
    }

    /**
     * Checks if a function-like has unnecessary branches leading to the same returned value
     */
    private function analyzeFunctionLike(Node $node): void
    {
        if (!$this->context->isInFunctionLikeScope()) {
            return;
        }
        $method = $this->context->getFunctionLikeInScope($this->code_base);
        if (!$method->isPure()) {
            return;
        }
        if ($method instanceof Method) {
            if ($method->isAbstract()) {
                return;
            }
        }
        if (!$method->hasReturn() || $method->hasYield()) {
            return;
        }
        $stmts = $node->children['stmts'];
        if ($stmts instanceof Node) {
            (new RedundantReturnVisitor($this->code_base, $this->context, $stmts))->analyze();
        }
    }

    /**
     * @param Node $node a node of type AST_NULLSAFE_METHOD_CALL
     * @override
     */
    public function visitNullsafeMethodCall(Node $node): void
    {
        $this->visitMethodCall($node);
    }

    /**
     * @param Node $node a node of type AST_METHOD_CALL
     * @override
     */
    public function visitMethodCall(Node $node): void
    {
        [$parent, $used] = $this->findNonUnaryParentNode($node);
        if (!$parent) {
            //fwrite(STDERR, "No parent in " . __METHOD__ . "\n");
            return;
        }
        if (!$used && $node->children['args']->kind === ast\AST_CALLABLE_CONVERT) {
            $this->warnUnusedCallableConvert($node);
            return;
        }
        $key = $this->context->getFile() . ':' . $this->context->getLineNumberStart();
        //fwrite(STDERR, "Saw parent of type " . ast\get_kind_name($parent->kind)  . "\n");

        $method_name = $node->children['method'];

        if (!\is_string($method_name)) {
            return;
        }
        try {
            $method = (new ContextNode(
                $this->code_base,
                $this->context,
                $node
            ))->getMethod($method_name, false, true);
        } catch (Exception) {
            return;
        }
        $this->checkIfUsingFunctionThatNeverReturns([$method], $node);
        if ($used && !UseReturnValuePlugin::$use_dynamic) {
            return;
        }
        $this->checkUseReturnValueGenerator($method, $node);
        $fqsen = $method->getDefiningFQSEN()->__toString();
        if (!UseReturnValuePlugin::$use_dynamic) {
            $this->quickWarn($method, $fqsen, $node);
            return;
        }
        $counter = UseReturnValuePlugin::$stats[$fqsen] ?? null;
        if (!$counter) {
            UseReturnValuePlugin::$stats[$fqsen] = $counter = new StatsForFQSEN($method);
        }
        if ($used) {
            $counter->used_locations[$key] = $this->context;
        } else {
            $counter->unused_locations[$key] = $this->context;
        }
    }

    protected function warnUnusedCallableConvert(Node $node): void
    {
        $this->emitPluginIssue(
            $this->code_base,
            (clone $this->context)->withLineNumberStart($node->lineno),
            UseReturnValuePlugin::UseReturnValueCallableConvert,
            'Expected to use the Closure created from {CODE}',
            [ASTReverter::toShortString($node)]
        );
    }

    /**
     * @param Node $node a node of type AST_STATIC_CALL
     * @override
     */
    public function visitStaticCall(Node $node): void
    {
        [$parent, $used] = $this->findNonUnaryParentNode($node);
        if (!$parent) {
            //fwrite(STDERR, "No parent in " . __METHOD__ . "\n");
            return;
        }
        //fwrite(STDERR, "Saw parent of type " . ast\get_kind_name($parent->kind)  . "\n");

        if (!$used && $node->children['args']->kind === ast\AST_CALLABLE_CONVERT) {
            $this->warnUnusedCallableConvert($node);
            return;
        }

        $method_name = $node->children['method'];

        if (!\is_string($method_name)) {
            return;
        }
        try {
            $method = (new ContextNode(
                $this->code_base,
                $this->context,
                $node
            ))->getMethod($method_name, true, true);
        } catch (Exception) {
            return;
        }

        $this->checkIfUsingFunctionThatNeverReturns([$method], $node);
        if ($used && !UseReturnValuePlugin::$use_dynamic) {
            return;
        }

        $this->checkUseReturnValueGenerator($method, $node);
        $fqsen = $method->getDefiningFQSEN()->__toString();
        if ($this->quickWarn($method, $fqsen, $node)) {
            return;
        }
        if (!UseReturnValuePlugin::$use_dynamic) {
            return;
        }
        $counter = UseReturnValuePlugin::$stats[$fqsen] ?? null;
        if (!$counter) {
            UseReturnValuePlugin::$stats[$fqsen] = $counter = new StatsForFQSEN($method);
        }
        $key = $this->context->getFile() . ':' . $this->context->getLineNumberStart();
        if ($used) {
            $counter->used_locations[$key] = $this->context;
        } else {
            $counter->unused_locations[$key] = $this->context;
        }
    }

    private function checkUseReturnValueGenerator(FunctionInterface $function, Node $node): void
    {
        if ($function->hasYield() || $function->getUnionType()->isExclusivelyGenerators()) {
            $this->emitPluginIssue(
                $this->code_base,
                (clone $this->context)->withLineNumberStart($node->lineno),
                UseReturnValuePlugin::UseReturnValueGenerator,
                'Expected to use the return value of the function/method {FUNCTION} returning a generator of type {TYPE}',
                [$function->getRepresentationForIssue(true), $function->getUnionType()]
            );
        }
    }

    private static function isSecondArgumentEqualToConst(Node $node, string $const_name): bool
    {
        $args = $node->children['args']->children;
        $bool_node = $args[1] ?? null;
        if (!$bool_node instanceof Node) {
            if ($const_name === 'true') {
                return (bool)$bool_node;
            } elseif ($const_name === 'false') {
                return (bool)$bool_node;
            }
            return false;
        }
        if ($bool_node->kind !== ast\AST_CONST) {
            return false;
        }
        $name = $bool_node->children['name']->children['name'] ?? null;
        return \is_string($name) && \strcasecmp($name, $const_name) === 0;
    }

    /**
     * @return bool true if $fqsen_key should be treated as if it were read-only.
     * Precondition: $fqsen_key is found as a special case in this plugin's set of functions.
     */
    public static function doesSpecialCaseHaveSideEffects(string $fqsen_key, Node $node): bool
    {
        switch ($fqsen_key) {
            case 'var_export':
            case 'print_r':
                // var_export and print_r take a second bool argument.
                // Warn if that argument is true.
                return !self::isSecondArgumentEqualToConst($node, 'true');
            case 'class_exists':
            case 'interface_exists':
            case 'trait_exists':
                // Triggers autoloader unless second argument is false
                return !self::isSecondArgumentEqualToConst($node, 'false');
            case 'preg_match':
            case 'preg_match_all':
            case 'similar_text':
                return \count($node->children['args']->children) >= 3;
        }
        return true;
    }

    private function shouldNotWarnForSpecialCase(string $fqsen_key, Node $node): bool
    {
        switch ($fqsen_key) {
            case 'call_user_func':
            case 'call_user_func_array':
                return $this->shouldNotWarnForDynamicCall($node->children['args']->children[0] ?? null);
            default:
                return self::doesSpecialCaseHaveSideEffects($fqsen_key, $node);
        }
    }

    private function shouldNotWarnForDynamicCall(Node|float|int|null|string $node_name): bool
    {
        if ($node_name instanceof Node) {
            foreach ((new ContextNode(
                $this->code_base,
                $this->context,
                $node_name
            ))->getFunctionFromNode() as $function) {
                $node_name = $function->getFQSEN()->__toString();
                break;
            }
        }
        if (!\is_string($node_name)) {
            return true;
        }
        $fqsen_key = \strtolower(\ltrim($node_name, "\\"));
        return (UseReturnValuePlugin::HARDCODED_FQSENS[$fqsen_key] ?? null) !== true;
    }

    /**
     * @return bool true if there is no need to perform dynamic checks later
     */
    private function quickWarn(FunctionInterface $method, string $fqsen, Node $node): bool
    {
        if (!$method->isPure()) {
            $fqsen_key = \strtolower(\ltrim($fqsen, "\\"));
            $result = UseReturnValuePlugin::HARDCODED_FQSENS[$fqsen_key] ?? null;
            if (!$result) {
                // Polyfill support for #[\NoDiscard]
                $attribs = $method->getAttributeList();
                if ($attribs) {
                    // @phan-suppress-next-line PhanThrowTypeAbsentForCall
                    $noDiscardFQSEN = FullyQualifiedClassName::make('', 'NoDiscard');
                    foreach ($attribs as $attrib) {
                        if ($attrib->getFQSEN() !== $noDiscardFQSEN) {
                            continue;
                        }
                        if ($method->isPHPInternal()) {
                            $code = UseReturnValuePlugin::UseReturnValueInternalKnown;
                            $msg = 'Expected to use the return value of the internal function/method {FUNCTION}';
                            $params = [$fqsen];
                        } else {
                            $code = UseReturnValuePlugin::UseReturnValueKnown;
                            $msg = 'Expected to use the return value of the user-defined function/method {FUNCTION} defined at {FILE}:{LINE}';
                            $params = [$method->getRepresentationForIssue(), $method->getContext()->getFile(), $method->getContext()->getLineNumberStart()];
                        }
                        $this->emitPluginIssue(
                            $this->code_base,
                            (clone $this->context)->withLineNumberStart($node->lineno),
                           $code,
                           $msg,
                           $params
                        );
                        return true;
                    }
                }
                return $result ?? true;
            }
            if ($result === UseReturnValuePlugin::SPECIAL_CASE) {
                if ($this->shouldNotWarnForSpecialCase($fqsen_key, $node)) {
                    return false;
                }
            }
        }
        if ($method->isPHPInternal()) {
            $this->emitPluginIssue(
                $this->code_base,
                (clone $this->context)->withLineNumberStart($node->lineno),
                UseReturnValuePlugin::UseReturnValueInternalKnown,
                'Expected to use the return value of the internal function/method {FUNCTION}',
                [$fqsen]
            );
            return true;
        }
        $phpdoc_return_type = $method->getPHPDocReturnType();
        if (($phpdoc_return_type && $phpdoc_return_type->isNull()) || $method->getRealReturnType()->isNull() || !($method->hasReturn() || $method->isFromPHPDoc())) {
            return false;
        }
        $this->emitPluginIssue(
            $this->code_base,
            (clone $this->context)->withLineNumberStart($node->lineno),
            UseReturnValuePlugin::UseReturnValueKnown,
            'Expected to use the return value of the user-defined function/method {FUNCTION} defined at {FILE}:{LINE}',
            [$method->getRepresentationForIssue(), $method->getContext()->getFile(), $method->getContext()->getLineNumberStart()]
        );
        return true;
    }
}

// Every plugin needs to return an instance of itself at the
// end of the file in which it's defined.

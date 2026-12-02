<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\Node;
use Exception;
use Phan\AST\ContextNode;
use Phan\CodeBase;
use Phan\Language\Context;

/**
 * Finds the local variables that a piece of code (a condition, a loop, the body of a function) may modify
 * (see CorrelatedDefinedness).
 *
 * This visits every child of every node, except for the bodies of nested functions, closures, arrow functions and classes,
 * which have their own variables (a closure's `use (&$x)` is handled explicitly). It records:
 *
 * - `written`: the variables that are assigned (`=`, `.=`, `??=`, `++`, list() elements, `foreach` keys and values,
 *   `catch`, `static`, `global`, `unset()`, the base variable of an assigned element or property)
 * - `unset`: the variables that are unset (`unset($x)`)
 * - `references`: the variables that are references or that something refers to
 *   (`=&` on either side, `foreach (... as &$v)`, `[&$a] = ...`, `use (&$x)`, `static`, `global`)
 * - `calls`: for each variable passed to a call (or an element or property of it), the calls that may take it by reference
 *   (see mayTakeArgumentsByReference(), which is only called when it matters)
 * - `all`: whether the code may modify any variable (`$$name`, `extract()`, `parse_str()`, `eval()`, `include`, `goto`)
 *
 * @phan-type ScanResult = array{written:array<string,true>,unset:array<string,true>,references:array<string,true>,calls:array<string,list<Node>>,all:bool}
 */
final class VariableWriteScanner
{
    /** @var array<string,true> */
    private $written = [];
    /** @var array<string,true> */
    private $unset = [];
    /** @var array<string,true> */
    private $references = [];
    /** @var array<string,list<Node>> */
    private $calls = [];
    /** @var bool */
    private $all = false;

    private function __construct(
        private readonly ?Context $context,
        private readonly ?CodeBase $code_base
    ) {
    }

    /**
     * Returns what $node may modify (see the description of this class).
     * @param ?Context $context the context of the code, to resolve the names of called functions (`use function`)
     * @return ScanResult
     */
    public static function scan(Node $node, ?Context $context = null, ?CodeBase $code_base = null): array
    {
        $scanner = new self($context, $code_base);
        $scanner->visit($node);
        return [
            'written' => $scanner->written,
            'unset' => $scanner->unset,
            'references' => $scanner->references,
            'calls' => $scanner->calls,
            'all' => $scanner->all,
        ];
    }

    /**
     * @param ScanResult $result
     * @return bool true if the code that $result was scanned from may modify the variable $name
     */
    public static function mayWrite(array $result, string $name, Context $context, CodeBase $code_base): bool
    {
        return $result['all'] || isset($result['written'][$name]) || self::mayCallsWrite($result['calls'][$name] ?? [], $context, $code_base);
    }

    /**
     * @param list<Node> $calls
     * @return bool true if any of these calls may take arguments by reference
     */
    public static function mayCallsWrite(array $calls, Context $context, CodeBase $code_base): bool
    {
        foreach ($calls as $call) {
            if (self::mayTakeArgumentsByReference($call, $context, $code_base)) {
                return true;
            }
        }
        return false;
    }

    private function visit(Node $node): void
    {
        switch ($node->kind) {
            case ast\AST_FUNC_DECL:
            case ast\AST_CLASS:
            case ast\AST_ARROW_FUNC:
                // Their variables are other variables (an arrow function captures by value).
                // (The default values and attribute arguments are constant expressions.)
                return;
            case ast\AST_CLOSURE:
                $uses = $node->children['uses'];
                if ($uses instanceof Node) {
                    foreach ($uses->children as $use) {
                        if ($use instanceof Node && ($use->flags & ast\flags\CLOSURE_USE_REF)) {
                            $name = $use->children['name'];
                            if (\is_string($name)) {
                                $this->written[$name] = true;
                                $this->references[$name] = true;
                            }
                        }
                    }
                }
                // (The body of the closure has its own variables)
                return;
            case ast\AST_ASSIGN:
            case ast\AST_ASSIGN_OP:
            case ast\AST_PRE_INC:
            case ast\AST_PRE_DEC:
            case ast\AST_POST_INC:
            case ast\AST_POST_DEC:
            case ast\AST_CATCH:
                $this->recordTarget($node->children['var'], false);
                break;
            case ast\AST_ASSIGN_REF:
                $this->recordTarget($node->children['var'], true);
                $this->recordTarget($node->children['expr'], true);
                break;
            case ast\AST_STATIC:
            case ast\AST_GLOBAL:
                // (A static variable may be modified by a recursive call, a global variable by any call)
                $this->recordTarget($node->children['var'], true);
                break;
            case ast\AST_UNSET:
                $var = $node->children['var'];
                $this->recordTarget($var, false);
                if ($var instanceof Node && $var->kind === ast\AST_VAR && \is_string($var->children['name'])) {
                    $this->unset[$var->children['name']] = true;
                }
                break;
            case ast\AST_FOREACH:
                $this->recordTarget($node->children['key'], false);
                $this->recordTarget($node->children['value'], false);
                break;
            case ast\AST_REF:
                // `foreach ($a as &$v)`, `[&$v] = $a`, `fn(&$x)`
                $this->recordTarget($node->children['var'], true);
                break;
            case ast\AST_ARRAY_ELEM:
                if ($node->flags & ast\flags\ARRAY_ELEM_REF) {
                    // `[&$a] = $b`, `$x = [&$a]`
                    $this->recordTarget($node->children['value'], true);
                }
                break;
            case ast\AST_VAR:
                if (!\is_string($node->children['name'])) {
                    // `$$name` may be any variable
                    $this->all = true;
                }
                break;
            case ast\AST_INCLUDE_OR_EVAL:
            case ast\AST_GOTO:
            case ast\AST_LABEL:
                $this->all = true;
                break;
            case ast\AST_CALL:
                if ($this->isCallOfScopeModifyingFunction($node)) {
                    $this->all = true;
                }
                $this->recordArguments($node);
                break;
            case ast\AST_METHOD_CALL:
            case ast\AST_NULLSAFE_METHOD_CALL:
            case ast\AST_STATIC_CALL:
            case ast\AST_NEW:
                $this->recordArguments($node);
                break;
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node) {
                $this->visit($child);
            }
        }
    }

    /**
     * Records the variable that an assignment or another write modifies: the variable itself,
     * or the base variable of an element or property of it. (The expressions within it are visited by visit())
     */
    private function recordTarget(Node|int|string|float|null $node, bool $is_reference): void
    {
        while ($node instanceof Node) {
            switch ($node->kind) {
                case ast\AST_VAR:
                    $name = $node->children['name'];
                    if (\is_string($name)) {
                        $this->written[$name] = true;
                        if ($is_reference) {
                            $this->references[$name] = true;
                        }
                    } else {
                        $this->all = true;
                    }
                    return;
                case ast\AST_DIM:
                case ast\AST_PROP:
                case ast\AST_NULLSAFE_PROP:
                    $node = $node->children['expr'];
                    break;
                case ast\AST_REF:
                    $node = $node->children['var'];
                    $is_reference = true;
                    break;
                case ast\AST_ARRAY:
                    // `[$a, 'k' => $b] = ...`
                    foreach ($node->children as $elem) {
                        if ($elem instanceof Node) {
                            $this->recordTarget($elem->children['value'] ?? null, $is_reference || ($elem->flags & ast\flags\ARRAY_ELEM_REF) !== 0);
                        }
                    }
                    return;
                default:
                    return;
            }
        }
    }

    /**
     * Records the variables passed to a call, which it may take by reference.
     */
    private function recordArguments(Node $call): void
    {
        $args = $call->children['args'] ?? null;
        if (!$args instanceof Node) {
            return;
        }
        foreach ($args->children as $arg) {
            while ($arg instanceof Node && ($arg->kind === ast\AST_NAMED_ARG || $arg->kind === ast\AST_UNPACK)) {
                $arg = $arg->children['expr'];
            }
            while ($arg instanceof Node && \in_array($arg->kind, [ast\AST_DIM, ast\AST_PROP, ast\AST_NULLSAFE_PROP], true)) {
                $arg = $arg->children['expr'];
            }
            if ($arg instanceof Node && $arg->kind === ast\AST_VAR) {
                $name = $arg->children['name'];
                if (\is_string($name)) {
                    $this->calls[$name][] = $call;
                }
            }
        }
    }

    /**
     * @return bool true if $node may call extract() or parse_str(), which can assign any variable
     */
    private function isCallOfScopeModifyingFunction(Node $node): bool
    {
        $name_node = $node->children['expr'];
        if (!$name_node instanceof Node || $name_node->kind !== ast\AST_NAME) {
            // (extract() can't be called dynamically)
            return false;
        }
        $raw_name = $name_node->children['name'];
        if (!\is_string($raw_name)) {
            return false;
        }
        $names = [\strtolower(\ltrim($raw_name, '\\'))];
        if ($this->context && $this->code_base) {
            // e.g. `use function extract as inject;`
            $names[] = ConditionVisitor::getGlobalFunctionName($node, $this->context, $this->code_base);
        }
        foreach ($names as $name) {
            if (\is_string($name) && \preg_match('/(^|\\\\)(extract|parse_str)$/D', $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool true if a call of $node (a call of a function, a method, a closure, or `new`) may take arguments by reference
     */
    public static function mayTakeArgumentsByReference(Node $node, Context $context, CodeBase $code_base): bool
    {
        if ($node->kind === ast\AST_METHOD_CALL || $node->kind === ast\AST_STATIC_CALL) {
            // A method of `$this` or of a named class (`self::`, `static::`, `Foo::`), which a subclass can't override
            // with reference parameters instead. Not a method of another variable: Phan does not know its class here.
            $method_name = $node->children['method'];
            $receiver = $node->children[$node->kind === ast\AST_METHOD_CALL ? 'expr' : 'class'];
            if (!\is_string($method_name) || !$receiver instanceof Node) {
                return true;
            }
            if ($node->kind === ast\AST_METHOD_CALL ? ($receiver->kind !== ast\AST_VAR || $receiver->children['name'] !== 'this') : $receiver->kind !== ast\AST_NAME) {
                return true;
            }
            try {
                $method = (new ContextNode($code_base, $context, $node))->getMethod($method_name, $node->kind === ast\AST_STATIC_CALL, false);
            } catch (Exception) {
                return true;
            }
            if (\strcasecmp($method->getName(), $method_name) !== 0) {
                // (e.g. __call())
                return true;
            }
            foreach ($method->getParameterList() as $parameter) {
                if ($parameter->isPassByReference()) {
                    return true;
                }
            }
            return false;
        }
        if ($node->kind !== ast\AST_CALL) {
            return true;
        }
        $name_node = $node->children['expr'];
        if (!$name_node instanceof Node || $name_node->kind !== ast\AST_NAME) {
            return true;
        }
        try {
            $functions = (new ContextNode($code_base, $context, $name_node))->getFunctionFromNode();
            foreach ($functions as $function) {
                foreach ($function->getParameterList() as $parameter) {
                    if ($parameter->isPassByReference()) {
                        return true;
                    }
                }
                return false;
            }
        } catch (Exception) {
        }
        return true;
    }
}

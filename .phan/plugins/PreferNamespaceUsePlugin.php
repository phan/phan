<?php

declare(strict_types=1);

use ast\Node;
use Phan\AST\ASTReverter;
use Phan\CodeBase;
use Phan\IssueInstance;
use Phan\Language\Context;
use Phan\Language\Element\Func;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Element\Method;
use Phan\Library\FileCacheEntry;
use Phan\Plugin\Internal\IssueFixingPlugin\FileEditSet;
use Phan\PluginV3;
use Phan\PluginV3\AnalyzeFunctionCapability;
use Phan\PluginV3\AnalyzeMethodCapability;
use Phan\PluginV3\AnalyzeMethodSkipsInheritedCopiesCapability;
use Phan\PluginV3\AutomaticFixCapability;
use PreferNamespaceUsePlugin\Fixers;
use const ast\AST_TYPE;

/**
 * This plugin checks for FQSEN usages that could be simplified by leveraging an `use` already present in the
 * current file.
 */
class PreferNamespaceUsePlugin extends PluginV3 implements
    AnalyzeFunctionCapability,
    AnalyzeMethodCapability,
    AnalyzeMethodSkipsInheritedCopiesCapability,
    AutomaticFixCapability
{
    private const PreferNamespaceUseParamType = 'PhanPluginPreferNamespaceUseParamType';
    private const PreferNamespaceUseReturnType = 'PhanPluginPreferNamespaceUseReturnType';

    /**
     * The issue types that this plugin cannot emit in quick mode (`--quick`), which does not keep the nodes of functions and methods.
     * (UnusedSuppressionPlugin does not report their suppressions as unused in quick mode)
     * @suppress PhanUnreferencedPublicClassConstant read with constant() by ConfigPluginSet::getIssueTypesNotEmittedInQuickMode()
     */
    public const ISSUE_TYPES_NOT_EMITTED_IN_QUICK_MODE = [self::PreferNamespaceUseParamType, self::PreferNamespaceUseReturnType];

    public function analyzeFunction(CodeBase $code_base, Func $function): void
    {
        self::analyzeFunctionLike($code_base, $function);
    }

    public function analyzeMethod(CodeBase $code_base, Method $method): void
    {
        if ($method->isMagic() || $method->isPHPInternal()) {
            return;
        }
        if ($method->getFQSEN() !== $method->getDefiningFQSEN()) {
            return;
        }
        self::analyzeFunctionLike($code_base, $method);
    }

    private static function analyzeFunctionLike(CodeBase $code_base, FunctionInterface $method): void
    {
        $node = $method->getNode();
        if (!$node) {
            return;
        }
        $return_type = $node->children['returnType'];
        if ($return_type instanceof Node) {
            self::analyzeFunctionLikeReturn($code_base, $method, $return_type);
        }
        foreach ($node->children['params']->children ?? [] as $param_node) {
            if (!($param_node instanceof Node)) {
                // impossible?
                continue;
            }
            self::analyzeFunctionLikeParam($code_base, $method, $param_node);
        }
    }

    private static function analyzeFunctionLikeReturn(CodeBase $code_base, FunctionInterface $method, Node $return_type): void
    {
        $shorter_return_type = self::determineShorterType($method->getContext(), $return_type);
        if (is_string($shorter_return_type)) {
            self::emitIssue(
                $code_base,
                $method->getContext(),
                self::PreferNamespaceUseReturnType,
                'Could write return type of {FUNCTION} as {TYPE} instead of {TYPE}',
                [$method->getName(), $shorter_return_type, ASTReverter::toShortString($return_type)]
            );
        }
    }

    private static function analyzeFunctionLikeParam(CodeBase $code_base, FunctionInterface $method, Node $param_node): void
    {
        $param_type = $param_node->children['type'];
        if (!$param_type instanceof Node) {
            return;
        }
        $shorter_param_type = self::determineShorterType($method->getContext(), $param_type);
        if (is_string($shorter_param_type)) {
            $param_name = $param_node->children['name'];
            if (!is_string($param_name)) {
                // should be impossible
                return;
            }

            self::emitIssue(
                $code_base,
                $method->getContext(),
                self::PreferNamespaceUseParamType,
                'Could write param type of ${PARAMETER} of {FUNCTION} as {TYPE} instead of {TYPE}',
                [$param_name, $method->getName(), $shorter_param_type, ASTReverter::toShortString($param_type)]
            );
        }
    }

    /**
     * Given a node with a parameter or return type, return a string with a shorter represented of the type (if possible), or return null if this is not possible.
     *
     * This does not try all possibilities, and only affects fully qualified types.
     */
    private static function determineShorterType(Context $context, Node $type_node): ?string
    {
        if ($type_node->kind === ast\AST_TYPE_UNION) {
            $shorter_types = [];
            $found_shorter = false;
            foreach ($type_node->children as $child) {
                if (!$child instanceof Node) {
                    throw new AssertionError( 'Children should always be nodes' );
                }
                if ($child->kind === AST_TYPE) {
                    $shorter_types[] = ASTReverter::toShortTypeString($child);
                } else {
                    $shorter_type = self::determineShorterType($context, $child);
                    if ($shorter_type !== null) {
                        $found_shorter = true;
                    } else {
                        $shorter_type = ASTReverter::toShortString($child);
                    }
                    $shorter_types[] = $shorter_type;
                }
            }
            return $found_shorter ? implode( '|', $shorter_types ) : null;
        }
        // TODO: Intersection types

        if ($type_node->kind === ast\AST_NULLABLE_TYPE) {
            $inner_type_node = $type_node->children['type'];
            if (!$inner_type_node instanceof Node) {
                throw new AssertionError( 'Inner nullable type should always be a Node' );
            }
            $shorter_type = self::determineShorterType($context, $inner_type_node);
            return $shorter_type !== null ? "?$shorter_type" : null;
        }

        if ($type_node->kind !== ast\AST_NAME) {
            return null;
        }

        if ($type_node->flags !== ast\flags\NAME_FQ) {
            return null;
        }
        $name = $type_node->children['name'];
        if (!is_string($name)) {
            return null;
        }
        $parts = explode('\\', $name);
        $name_end = (string)array_pop($parts);
        $namespace = implode('\\', $parts);

        if ($context->hasNamespaceMapFor(ast\flags\USE_NORMAL, $name_end)) {
            $fqsen = $context->getNamespaceMapFor(ast\flags\USE_NORMAL, $name_end);
            if ($fqsen->getName() === $name_end && strcasecmp(ltrim($fqsen->getNamespace(), '\\'), $namespace) === 0) {
                // found `use Bar\Something` when looking for `\Bar\Something`, so suggest `Something`
                return $name_end;
            }
            // TODO: Could look for `use \Foo\Bar as FB;`
        } elseif (strcasecmp($namespace, ltrim($context->getNamespace(), "\\")) === 0) {
            // Foo\Bar\Baz in Foo\Bar is Baz unless there is another namespace use shadowing it.
            return $name_end;
        }
        return null;
    }

    /**
     * @return array<string,Closure(CodeBase,FileCacheEntry,IssueInstance):(?FileEditSet)>
     */
    public function getAutomaticFixers(): array
    {
        require_once __DIR__ .  '/PreferNamespaceUsePlugin/Fixers.php';
        return [
            self::PreferNamespaceUseReturnType => Closure::fromCallable([Fixers::class, 'fixReturnType']),
            self::PreferNamespaceUseParamType => Closure::fromCallable([Fixers::class, 'fixParamType']),
            //self::RedundantClosureComment => $function_like_fixer,
        ];
    }
}

// Every plugin needs to return an instance of itself at the
// end of the file in which it's defined.
return new PreferNamespaceUsePlugin();

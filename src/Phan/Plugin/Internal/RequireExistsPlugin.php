<?php

declare(strict_types=1);

namespace Phan\Plugin\Internal;

use ast;
use ast\Node;
use Phan\Analysis\ConditionVisitor;
use Phan\AST\ASTReverter;
use Phan\AST\ContextNode;
use Phan\AST\UnionTypeVisitor;
use Phan\Config;
use Phan\Issue;
use Phan\Language\Type\StringType;
use Phan\Library\Paths;
use Phan\PluginV3;
use Phan\PluginV3\PluginAwarePostAnalysisVisitor;
use Phan\PluginV3\PostAnalyzeNodeCapability;

use function file_exists;
use function is_file;
use function is_string;

/**
 * Analyzes require/include/require_once/include_once statements to check if the file exists
 */
class RequireExistsPlugin extends PluginV3 implements PostAnalyzeNodeCapability
{
    public static function getPostAnalyzeNodeVisitorClassName(): string
    {
        return RequireExistsVisitor::class;
    }
}

/**
 * Visits require/include/require_once/include_once statements to check if the file exists
 */
class RequireExistsVisitor extends PluginAwarePostAnalysisVisitor
{
    /**
     * @var list<Node> set by the plugin framework: the parents of the node being analyzed
     * @suppress PhanReadOnlyProtectedProperty
     */
    protected $parent_node_list;

    /**
     * @override
     */
    public function visitIncludeOrEval(Node $node): void
    {
        if ($node->flags === ast\flags\EXEC_EVAL) {
            $this->analyzeEval($node);
            return;
        }
        $expr = $node->children['expr'];
        if ($expr instanceof Node) {
            $path = (new ContextNode($this->code_base, $this->context, $expr))->getEquivalentPHPScalarValue();
        } else {
            $path = $expr;
        }

        if (!\is_string($path)) {
            $type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $expr);
            if (!$type->canCastToUnionType(StringType::instance(false)->asPHPDocUnionType(), $this->code_base)) {
                $this->emitIssue(
                    Issue::TypeInvalidRequire,
                    $expr->lineno ?? $node->lineno,
                    $type
                );
            }
            return;
        }
        $this->checkPathExistsInContext($node, $path);
    }

    private function analyzeEval(Node $node): void
    {
        $expr = $node->children['expr'];
        $type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $expr);
        if (!$type->canCastToUnionType(StringType::instance(false)->asPHPDocUnionType(), $this->code_base)) {
            $this->emitIssue(
                Issue::TypeInvalidEval,
                $expr->lineno ?? $node->lineno,
                $type
            );
        }
    }

    /**
     * Check if the path provided to include()/require_once()/etc is valid.
     */
    private function checkPathExistsInContext(Node $node, string $relative_path): void
    {
        $absolute_path = $this->getAbsolutePath($node, $relative_path);
        if (!file_exists($absolute_path)) {
            if ($this->isIncludeOfCheckedPath($node)) {
                // An optional file, e.g. `if (file_exists($f = __DIR__ . '/maintenance.php')) { require $f; }`
                return;
            }
            $this->emitIssue(
                Issue::MissingRequireFile,
                $node->children['expr']->lineno ?? $node->lineno,
                Paths::escapePathForIssue($relative_path)
            );
            return;
        }
        if (!is_file($absolute_path)) {
            $this->emitIssue(
                Issue::InvalidRequireFile,
                $node->children['expr']->lineno ?? $node->lineno,
                Paths::escapePathForIssue($relative_path)
            );
            return;
        }
    }

    private function getAbsolutePath(Node $node, string $relative_path): string
    {
        if (Paths::isAbsolutePath($relative_path)) {
            return $relative_path;
        }

        if (Config::getValue('warn_about_relative_include_statement')) {
            $this->emitIssue(
                Issue::RelativePathUsed,
                $node->children['exec']->lineno ?? $node->lineno,
                ASTReverter::EXEC_NODE_FLAG_NAMES[$node->flags] ?? 'unknown',
                Paths::escapePathForIssue($relative_path)
            );
        }

        $first_absolute_path = null;
        foreach (Config::getValue('include_paths') ?: ['.'] as $include_path) {
            if (!Paths::isAbsolutePath($include_path)) {
                $include_path = Paths::toAbsolutePath(\dirname(Config::projectPath($this->context->getFile())), $include_path);
            }
            $absolute_path = Paths::toAbsolutePath($include_path, $relative_path);
            if (file_exists($absolute_path)) {
                return $absolute_path;
            }
            $first_absolute_path ??= $absolute_path;
        }
        // If we searched every directory in include_paths, but none existed,
        // then give up and return the first (missing) resolved path.
        return $first_absolute_path ?? '(unknown)';
    }

    /**
     * Returns true if the include $node of an optional file is the first statement of an `if` that checks that the file exists
     * (Laravel's `public/index.php`): `if (file_exists(P)) { require P; }` or `if (file_exists($f = P)) { require $f; }`,
     * also with is_file() or is_readable(), where P consists only of string literals, `__DIR__`, `__FILE__` and `.`.
     * (As the first statement, a `goto` can't reach it without the check.)
     */
    private function isIncludeOfCheckedPath(Node $node): bool
    {
        [$if, $if_elem, $stmts] = \array_slice(\array_pad($this->parent_node_list, -3, null), -3);
        if (!$if instanceof Node || $if->kind !== ast\AST_IF || ($if->children[0] ?? null) !== $if_elem ||
            !$if_elem instanceof Node || $if_elem->children['stmts'] !== $stmts ||
            !$stmts instanceof Node || ($stmts->children[0] ?? null) !== $node) {
            return false;
        }
        $cond = $if_elem->children['cond'];
        if (!$cond instanceof Node || $cond->kind !== ast\AST_CALL ||
            !\in_array(ConditionVisitor::getGlobalFunctionName($cond, $this->context, $this->code_base), ['file_exists', 'is_file', 'is_readable'], true)) {
            return false;
        }
        $args = $cond->children['args'];
        $arg = $args instanceof Node && \count($args->children) === 1 ? $args->children[0] : null;
        $expr = $node->children['expr'];
        if ($arg instanceof Node && $arg->kind === ast\AST_ASSIGN) {
            // `if (file_exists($f = P)) { require $f; }`
            $var = $arg->children['var'];
            $name = $var instanceof Node && $var->kind === ast\AST_VAR ? $var->children['name'] : null;
            if (!is_string($name) || !$expr instanceof Node || $expr->kind !== ast\AST_VAR || $expr->children['name'] !== $name) {
                return false;
            }
            $arg = $arg->children['expr'];
        } elseif (!self::isSameNode($arg, $expr)) {
            return false;
        }
        return self::isLiteralPath($arg);
    }

    /** Returns true if $a and $b are the same AST, except for line numbers */
    private static function isSameNode(Node|string|int|float|null $a, Node|string|int|float|null $b): bool
    {
        if (!$a instanceof Node || !$b instanceof Node) {
            return $a === $b;
        }
        if ($a->kind !== $b->kind || $a->flags !== $b->flags || \count($a->children) !== \count($b->children)) {
            return false;
        }
        foreach ($a->children as $key => $child) {
            if (!\array_key_exists($key, $b->children) || !self::isSameNode($child, $b->children[$key])) {
                return false;
            }
        }
        return true;
    }

    /** Returns true if $node consists only of string literals, `__DIR__`, `__FILE__` and `.` */
    private static function isLiteralPath(Node|string|int|float|null $node): bool
    {
        if (!$node instanceof Node) {
            return is_string($node);
        }
        if ($node->kind === ast\AST_MAGIC_CONST) {
            return $node->flags === ast\flags\MAGIC_DIR || $node->flags === ast\flags\MAGIC_FILE;
        }
        return $node->kind === ast\AST_BINARY_OP && $node->flags === ast\flags\BINARY_CONCAT &&
            self::isLiteralPath($node->children['left']) && self::isLiteralPath($node->children['right']);
    }
}

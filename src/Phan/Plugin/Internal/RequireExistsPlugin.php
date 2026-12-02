<?php

declare(strict_types=1);

namespace Phan\Plugin\Internal;

use ast;
use ast\Node;
use Phan\Analysis\BlockExitStatusChecker;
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
use function ltrim;
use function strtolower;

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
            if ($this->isGuardedByCheckThatPathExists($node, $relative_path)) {
                // e.g. `if (file_exists($f = __DIR__ . '/maintenance.php')) { require $f; }` includes an optional file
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
     * Returns true if the include $node is only reached where the code checked that $path exists,
     * with file_exists(), is_file() or is_readable() of an expression that resolves to the same path:
     * the true branch of `if`/`elseif`/`?:`, the right side of `&&`, or after `if (!file_exists(P)) { return; }`.
     */
    private function isGuardedByCheckThatPathExists(Node $node, string $path): bool
    {
        $child = $node;
        for ($i = \count($this->parent_node_list) - 1; $i >= 0; $i--) {
            $parent = $this->parent_node_list[$i];
            switch ($parent->kind) {
                case ast\AST_IF_ELEM:
                    if ($parent->children['stmts'] === $child && $this->conditionChecksPathExists($parent->children['cond'], $path)) {
                        return true;
                    }
                    break;
                case ast\AST_CONDITIONAL:
                    if ($parent->children['true'] === $child && $this->conditionChecksPathExists($parent->children['cond'], $path)) {
                        return true;
                    }
                    break;
                case ast\AST_BINARY_OP:
                    if ($parent->flags === ast\flags\BINARY_BOOL_AND && $parent->children['right'] === $child &&
                        $this->conditionChecksPathExists($parent->children['left'], $path)) {
                        return true;
                    }
                    break;
                case ast\AST_STMT_LIST:
                    // Look for an earlier `if (!file_exists(P)) { return; }` in the same statement list
                    foreach ($parent->children as $stmt) {
                        if ($stmt === $child) {
                            break;
                        }
                        if ($stmt instanceof Node && $stmt->kind === ast\AST_IF && $this->ifStatementChecksPathExists($stmt, $path)) {
                            return true;
                        }
                    }
                    break;
                case ast\AST_FUNC_DECL:
                case ast\AST_METHOD:
                case ast\AST_CLOSURE:
                case ast\AST_ARROW_FUNC:
                case ast\AST_CLASS:
                    // A check outside of a function does not hold when the function is called.
                    return false;
            }
            $child = $parent;
        }
        return false;
    }

    /**
     * Returns true if the statements after the `if` statement $node are only reached when $path exists:
     * `if (!file_exists(P)) { return; }` (which Phan's AST simplifier may turn into `if (file_exists(P)) {} else { return; }`)
     */
    private function ifStatementChecksPathExists(Node $node, string $path): bool
    {
        $first_elem = $node->children[0] ?? null;
        if (!$first_elem instanceof Node) {
            return false;
        }
        if ($this->conditionChecksPathIsMissing($first_elem->children['cond'], $path)) {
            return self::willSkipRemainingStatements($first_elem);
        }
        $else_elem = $node->children[1] ?? null;
        return \count($node->children) === 2 && $else_elem instanceof Node && $else_elem->children['cond'] === null &&
            $this->conditionChecksPathExists($first_elem->children['cond'], $path) &&
            self::willSkipRemainingStatements($else_elem);
    }

    private static function willSkipRemainingStatements(Node $if_elem): bool
    {
        $stmts = $if_elem->children['stmts'];
        return $stmts instanceof Node && BlockExitStatusChecker::willUnconditionallySkipRemainingStatements($stmts);
    }

    /**
     * Returns true if $cond being truthy implies that $path exists (`file_exists(P)`, `$x && is_file(P)`)
     */
    private function conditionChecksPathExists(Node|string|int|float|null $cond, string $path): bool
    {
        if (!$cond instanceof Node) {
            return false;
        }
        if ($cond->kind === ast\AST_BINARY_OP && $cond->flags === ast\flags\BINARY_BOOL_AND) {
            return $this->conditionChecksPathExists($cond->children['left'], $path) ||
                $this->conditionChecksPathExists($cond->children['right'], $path);
        }
        if ($cond->kind !== ast\AST_CALL) {
            return false;
        }
        $name_node = $cond->children['expr'];
        if (!$name_node instanceof Node || $name_node->kind !== ast\AST_NAME) {
            return false;
        }
        $name = $name_node->children['name'];
        if (!is_string($name)) {
            return false;
        }
        $name = strtolower(ltrim($name, '\\'));
        if ($name !== 'file_exists' && $name !== 'is_file' && $name !== 'is_readable') {
            return false;
        }
        $args = $cond->children['args'];
        if (!$args instanceof Node || $args->kind !== ast\AST_ARG_LIST || \count($args->children) !== 1) {
            return false;
        }
        $arg = $args->children[0];
        // `file_exists($f = P)` checks P
        while ($arg instanceof Node && $arg->kind === ast\AST_ASSIGN) {
            $arg = $arg->children['expr'];
        }
        if ($arg instanceof Node) {
            $arg = (new ContextNode($this->code_base, $this->context, $arg))->getEquivalentPHPScalarValue();
        }
        return $arg === $path;
    }

    /**
     * Returns true if $cond being falsey implies that $path exists (`!file_exists(P)`, `!is_file(P) || $x`)
     */
    private function conditionChecksPathIsMissing(Node|string|int|float|null $cond, string $path): bool
    {
        if (!$cond instanceof Node) {
            return false;
        }
        if ($cond->kind === ast\AST_BINARY_OP && $cond->flags === ast\flags\BINARY_BOOL_OR) {
            return $this->conditionChecksPathIsMissing($cond->children['left'], $path) ||
                $this->conditionChecksPathIsMissing($cond->children['right'], $path);
        }
        return $cond->kind === ast\AST_UNARY_OP && $cond->flags === ast\flags\UNARY_BOOL_NOT &&
            $this->conditionChecksPathExists($cond->children['expr'], $path);
    }
}

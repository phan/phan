<?php

declare(strict_types=1);

namespace Phan\Library;

use ast;
use ast\Node;
use Phan\AST\TolerantASTConverter\TolerantASTConverter;
use Phan\Config;

/**
 * Finds the files that a PHP file includes with paths that are known without running it,
 * by parsing the file (with php-ast, or with Phan's polyfill parser): Phan never includes or runs the files of a project.
 *
 * This is used by `phan --init` to follow the files of composer.json's `autoload.files`
 * (e.g. a `helpers.php` that requires the files of a directory) and by LaravelPlugin to read configuration files.
 *
 * A path expression is known if it is built only from:
 *
 * - string literals (a relative path is resolved against the directory of the file, and must exist there),
 * - `__DIR__` and `__FILE__`,
 * - `dirname(<known path>)` and `dirname(<known path>, <int>)`,
 * - the constant `DIRECTORY_SEPARATOR`,
 * - concatenation of those.
 *
 * Nothing here throws or emits warnings (Phan's error handler treats a warning as a crash).
 */
final class StaticIncludeResolver
{
    /** The most nodes of one file that findIncludes() looks at */
    public const MAX_NODES = 200000;

    /**
     * Parses PHP code with php-ast (or with Phan's polyfill parser if php-ast is not used). Never throws.
     */
    public static function parseCode(string $code): ?Node
    {
        try {
            if (\extension_loaded('ast') && !Config::getValue('use_polyfill_parser')) {
                return @\ast\parse_code($code, Config::AST_VERSION);
            }
            $errors = [];
            $node = (new TolerantASTConverter())->parseCodeAsPHPAST($code, Config::AST_VERSION, $errors);
            return $errors ? null : $node;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Parses PHP code with php-ast if it is loaded (even when Phan is configured to use the polyfill parser,
     * which is much slower), or with the polyfill parser otherwise. Never throws.
     */
    public static function parseCodePreferringAST(string $code): ?Node
    {
        if (\extension_loaded('ast')) {
            try {
                return @\ast\parse_code($code, Config::AST_VERSION);
            } catch (\Throwable) {
                return null;
            }
        }
        return self::parseCode($code);
    }

    /**
     * Reads and parses a PHP file. Returns null if it is missing, unreadable or unparsable. Never throws.
     *
     * @param bool $prefer_ast use php-ast if it is loaded, even if Phan is configured to use the polyfill parser
     */
    public static function parseFile(string $path, bool $prefer_ast = false): ?Node
    {
        if (!\is_file($path) || !\is_readable($path)) {
            return null;
        }
        \set_error_handler(static function (): bool {
            return true;
        });
        try {
            $code = \file_get_contents($path);
        } finally {
            \restore_error_handler();
        }
        if (!\is_string($code)) {
            return null;
        }
        return $prefer_ast ? self::parseCodePreferringAST($code) : self::parseCode($code);
    }

    /**
     * Returns the path that the expression evaluates to in the file $file, or null if it is not known statically (see the class comment).
     * The result uses `/` as the separator for the parts that the expression adds.
     *
     * @param Node|string|int|float|bool|null $expr
     */
    public static function resolvePathExpression(Node|string|int|float|bool|null $expr, string $file): ?string
    {
        return self::resolve($expr, $file, 0);
    }

    /**
     * @param Node|string|int|float|bool|null $expr
     */
    private static function resolve(Node|string|int|float|bool|null $expr, string $file, int $depth): ?string
    {
        if ($depth > 20) {
            return null;
        }
        if (\is_string($expr)) {
            return $expr;
        }
        if (!($expr instanceof Node)) {
            return null;
        }
        switch ($expr->kind) {
            case ast\AST_MAGIC_CONST:
                if ($expr->flags === ast\flags\MAGIC_DIR) {
                    return \dirname($file);
                }
                if ($expr->flags === ast\flags\MAGIC_FILE) {
                    return $file;
                }
                return null;
            case ast\AST_BINARY_OP:
                if ($expr->flags !== ast\flags\BINARY_CONCAT) {
                    return null;
                }
                $left = self::resolve($expr->children['left'], $file, $depth + 1);
                if ($left === null) {
                    return null;
                }
                $right = self::resolve($expr->children['right'], $file, $depth + 1);
                return $right === null ? null : $left . $right;
            case ast\AST_CONST:
                return self::getName($expr->children['name']) === 'directory_separator' ? '/' : null;
            case ast\AST_CALL:
                $function = $expr->children['expr'];
                if (self::getName($function) !== 'dirname') {
                    return null;
                }
                $args = $expr->children['args'];
                if (!($args instanceof Node) || $args->kind !== ast\AST_ARG_LIST || \count($args->children) === 0 || \count($args->children) > 2) {
                    return null;
                }
                $path = self::resolve($args->children[0], $file, $depth + 1);
                $levels = $args->children[1] ?? 1;
                if ($path === null || !\is_int($levels) || $levels < 1 || $levels > 10) {
                    return null;
                }
                return \dirname($path, $levels);
        }
        return null;
    }

    /**
     * Returns the lowercase name of an AST_NAME node without a leading backslash (e.g. `dirname` for `\dirname`), or null for anything else.
     */
    private static function getName(mixed $node): ?string
    {
        if (!($node instanceof Node) || $node->kind !== ast\AST_NAME) {
            return null;
        }
        $name = $node->children['name'];
        return \is_string($name) ? \strtolower(\ltrim($name, '\\')) : null;
    }

    /**
     * Returns the absolute path of the file that `$path` (the result of resolvePathExpression()) names, as PHP would include it
     * from $file, if that file exists. A relative path is resolved against the directory of $file.
     */
    public static function resolveIncludedFile(string $path, string $file): ?string
    {
        if ($path === '') {
            return null;
        }
        if (!Paths::isAbsolutePath($path)) {
            $path = \dirname($file) . '/' . $path;
        }
        return \is_file($path) ? $path : null;
    }

    /**
     * Finds what a parsed file includes with known paths:
     *
     * - the existing files of `require`, `require_once`, `include` and `include_once` (anywhere in the file, also in functions),
     * - the patterns of `glob(<known path>)` calls, if the file also includes a file whose path is not known
     *   (as in `foreach (glob(__DIR__ . '/helpers/*.php') as $file) { require $file; }`).
     *
     * @return array{0:list<string>,1:list<string>} [the included files, the glob patterns], as resolved from $file
     */
    public static function findIncludes(Node $root, string $file): array
    {
        $files = [];
        $globs = [];
        $has_dynamic_include = false;
        $remaining = self::MAX_NODES;
        /** @var list<Node> $stack */
        $stack = [$root];
        while (\count($stack) > 0 && $remaining-- > 0) {
            $node = \array_pop($stack);
            if ($node->kind === ast\AST_INCLUDE_OR_EVAL) {
                if ($node->flags !== ast\flags\EXEC_EVAL) {
                    $path = self::resolve($node->children['expr'], $file, 0);
                    $included = $path !== null ? self::resolveIncludedFile($path, $file) : null;
                    if ($included !== null) {
                        $files[] = $included;
                    } elseif ($path === null) {
                        $has_dynamic_include = true;
                    }
                }
            } elseif ($node->kind === ast\AST_CALL) {
                $function = $node->children['expr'];
                $args = $node->children['args'];
                if (self::getName($function) === 'glob' &&
                    $args instanceof Node && $args->kind === ast\AST_ARG_LIST && \count($args->children) >= 1) {
                    $pattern = self::resolve($args->children[0], $file, 0);
                    if ($pattern !== null) {
                        $globs[] = Paths::isAbsolutePath($pattern) ? $pattern : \dirname($file) . '/' . $pattern;
                    }
                }
            }
            foreach ($node->children as $child) {
                if ($child instanceof Node) {
                    $stack[] = $child;
                }
            }
        }
        return [\array_values(\array_unique($files)), $has_dynamic_include ? \array_values(\array_unique($globs)) : []];
    }
}

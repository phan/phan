<?php

declare(strict_types=1);

namespace LaravelPlugin;

use ast;
use ast\Node;
use Phan\Library\StaticIncludeResolver;

/**
 * The value of an expression that StaticEvaluator does not evaluate (a call of a function, a variable, `env('X')` without a default, ...).
 *
 * In an array, it only stands for that element: the other elements of the array are still known.
 */
final class UnresolvedValue
{
    /** @var ?self the only instance */
    private static ?self $instance = null;

    private function __construct()
    {
    }

    /**
     * Returns the value that stands for any value that is not known statically.
     */
    public static function instance(): self
    {
        return self::$instance ??= new self();
    }
}

/**
 * Evaluates the literal parts of PHP expressions in configuration files and in a few methods of the Laravel framework,
 * without running them: Phan must never include, require or execute the files of the analyzed project.
 *
 * What it evaluates:
 *
 * - literals (`'x'`, `1`, `1.5`, `true`, `false`, `null`; `-1`) and arrays of them (`[...]`, `array(...)`) with literal keys,
 * - `Foo::class` (resolved with the namespace and the `use` statements of the file, and `self::class` in a class),
 * - `env('NAME', <default>)`: the default, evaluated in the same way. The environment and `.env` are never read,
 * - `Facade::defaultAliases()`, `->merge([...])`, `->forget($keys)`, `->except($keys)`, `->only($keys)` and `->toArray()` on it (only when the value of
 *   `Illuminate\Support\Facades\Facade::defaultAliases()` was passed to the constructor).
 *
 * Anything else (`env('NAME')` without a default, concatenation with something that is not a literal, ternaries, other calls,
 * variables, constants, spread, ...) is UnresolvedValue. An array with an element that cannot be evaluated keeps its other elements,
 * unless the key of that element is unknown (then the whole array is UnresolvedValue).
 */
final class StaticEvaluator
{
    public const FACADE_CLASS = 'Illuminate\Support\Facades\Facade';

    /**
     * @param string $namespace the namespace of the code, without a leading or trailing backslash ('' for the global namespace)
     * @param array<string,string> $use_map maps the lowercase alias of a `use` statement for a class to the fully qualified name (without a leading backslash)
     * @param ?string $self_class the fully qualified name of the class for `self::class` and `static::class`, if the code is in a class
     * @param ?array<mixed> $default_aliases the value of `Facade::defaultAliases()` (alias => class name), if it is known
     */
    public function __construct(
        private readonly string $namespace = '',
        private readonly array $use_map = [],
        private readonly ?string $self_class = null,
        private readonly ?array $default_aliases = null
    ) {
    }

    /**
     * Evaluates an expression.
     *
     * @param Node|string|int|float|bool|null $node
     * @return array<mixed>|string|int|float|bool|null|UnresolvedValue the value (an array may contain UnresolvedValue), or UnresolvedValue
     */
    public function evaluate(Node|string|int|float|bool|null $node): array|string|int|float|bool|null|UnresolvedValue
    {
        if (!($node instanceof Node)) {
            return $node;
        }
        switch ($node->kind) {
            case ast\AST_ARRAY:
                return $this->evaluateArray($node);
            case ast\AST_CONST:
                return self::evaluateConstant($node);
            case ast\AST_CLASS_NAME:
                $class = $node->children['class'];
                if ($class instanceof Node && $class->kind === ast\AST_NAME) {
                    return $this->resolveClassName($class) ?? UnresolvedValue::instance();
                }
                return UnresolvedValue::instance();
            case ast\AST_UNARY_OP:
                $expr = $node->children['expr'];
                if (($node->flags === ast\flags\UNARY_MINUS || $node->flags === ast\flags\UNARY_PLUS) && (\is_int($expr) || \is_float($expr))) {
                    return $node->flags === ast\flags\UNARY_MINUS ? -$expr : $expr;
                }
                return UnresolvedValue::instance();
            case ast\AST_CALL:
                return $this->evaluateCall($node);
            case ast\AST_STATIC_CALL:
            case ast\AST_METHOD_CALL:
                return $this->evaluateDefaultAliasesChain($node) ?? UnresolvedValue::instance();
        }
        return UnresolvedValue::instance();
    }

    /**
     * @return array<mixed>|UnresolvedValue
     */
    private function evaluateArray(Node $node): array|UnresolvedValue
    {
        $result = [];
        foreach ($node->children as $elem) {
            if (!($elem instanceof Node) || $elem->kind !== ast\AST_ARRAY_ELEM) {
                // A spread (`...$x`) or an omitted element (in a list())
                return UnresolvedValue::instance();
            }
            if ($elem->flags & ast\flags\ARRAY_ELEM_REF) {
                return UnresolvedValue::instance();
            }
            $value = $this->evaluate($elem->children['value']);
            $key_node = $elem->children['key'];
            if ($key_node === null) {
                $result[] = $value;
                continue;
            }
            $key = $this->evaluate($key_node);
            if (\is_string($key) || \is_int($key)) {
                $result[$key] = $value;
            } elseif (\is_bool($key) || \is_float($key)) {
                // PHP casts these keys to integers
                $result[(int)$key] = $value;
            } elseif ($key === null) {
                $result[''] = $value;
            } else {
                // The key is unknown: the array may have any keys
                return UnresolvedValue::instance();
            }
        }
        return $result;
    }

    /**
     * @return bool|null|UnresolvedValue
     */
    private static function evaluateConstant(Node $node): bool|null|UnresolvedValue
    {
        $name = $node->children['name']->children['name'] ?? null;
        if (!\is_string($name)) {
            return UnresolvedValue::instance();
        }
        switch (\strtolower(\ltrim($name, '\\'))) {
            case 'true':
                return true;
            case 'false':
                return false;
            case 'null':
                return null;
        }
        return UnresolvedValue::instance();
    }

    /**
     * @return array<mixed>|string|int|float|bool|null|UnresolvedValue
     */
    private function evaluateCall(Node $node): array|string|int|float|bool|null|UnresolvedValue
    {
        $function_name = self::getGlobalFunctionName($node->children['expr']);
        if ($function_name !== 'env') {
            return UnresolvedValue::instance();
        }
        $args = $node->children['args'];
        if (!($args instanceof Node) || $args->kind !== ast\AST_ARG_LIST) {
            // e.g. env(...)
            return UnresolvedValue::instance();
        }
        if (!\array_key_exists(1, $args->children)) {
            // env('NAME') is null unless the variable is set: unknown
            return UnresolvedValue::instance();
        }
        $default = $args->children[1];
        if ($default instanceof Node && \in_array($default->kind, [ast\AST_NAMED_ARG, ast\AST_UNPACK], true)) {
            return UnresolvedValue::instance();
        }
        foreach ($args->children as $arg) {
            if ($arg instanceof Node && \in_array($arg->kind, [ast\AST_NAMED_ARG, ast\AST_UNPACK], true)) {
                return UnresolvedValue::instance();
            }
        }
        return $this->evaluate($default);
    }

    /**
     * Returns the lowercase name of the global function that is called, if the call can only call a global function with that name
     * (`env()` in a namespace falls back to the global function unless the namespace declares one: Laravel's files don't).
     */
    private static function getGlobalFunctionName(mixed $expr): ?string
    {
        if (!($expr instanceof Node) || $expr->kind !== ast\AST_NAME) {
            return null;
        }
        $name = $expr->children['name'];
        if (!\is_string($name)) {
            return null;
        }
        if ($expr->flags & ast\flags\NAME_RELATIVE) {
            return null;
        }
        if (\str_contains(\ltrim($name, '\\'), '\\')) {
            return null;
        }
        return \strtolower(\ltrim($name, '\\'));
    }

    /**
     * Evaluates `Facade::defaultAliases()`, `Facade::defaultAliases()->merge([...])`, `->forget($keys)`, `->except($keys)`,
     * `->only($keys)` (with keys that are known statically) and `...->toArray()`.
     * (A Collection is represented as an array)
     *
     * @return ?array<mixed> null if this is not such an expression or the default aliases are unknown
     */
    private function evaluateDefaultAliasesChain(Node $node): ?array
    {
        if ($this->default_aliases === null) {
            return null;
        }
        if ($node->kind === ast\AST_STATIC_CALL) {
            $class = $node->children['class'];
            if (!($class instanceof Node) || $class->kind !== ast\AST_NAME) {
                return null;
            }
            if (\strcasecmp($this->resolveClassName($class) ?? '', self::FACADE_CLASS) !== 0) {
                return null;
            }
            $method = $node->children['method'];
            if (!\is_string($method) || \strcasecmp($method, 'defaultAliases') !== 0 || \count($node->children['args']->children ?? [1]) !== 0) {
                return null;
            }
            return $this->default_aliases;
        }
        // AST_METHOD_CALL
        $method = $node->children['method'];
        if (!\is_string($method)) {
            return null;
        }
        $object = $node->children['expr'];
        if (!($object instanceof Node) || !\in_array($object->kind, [ast\AST_STATIC_CALL, ast\AST_METHOD_CALL], true)) {
            return null;
        }
        $args = $node->children['args'];
        if (!($args instanceof Node) || $args->kind !== ast\AST_ARG_LIST) {
            return null;
        }
        switch (\strtolower($method)) {
            case 'toarray':
            case 'all':
                if (\count($args->children) !== 0) {
                    return null;
                }
                return $this->evaluateDefaultAliasesChain($object);
            case 'merge':
                if (\count($args->children) !== 1) {
                    return null;
                }
                $collection = $this->evaluateDefaultAliasesChain($object);
                if ($collection === null) {
                    return null;
                }
                $items = $this->evaluate($args->children[0]);
                if (!\is_array($items)) {
                    return null;
                }
                // Collection::merge() is array_merge() of the items: string keys replace, integer keys are appended
                return \array_merge($collection, $items);
            case 'forget':
            case 'except':
            case 'only':
                $collection = $this->evaluateDefaultAliasesChain($object);
                $keys = self::evaluateKeys($args, \strcasecmp($method, 'forget') !== 0);
                if ($collection === null || $keys === null) {
                    return null;
                }
                // forget() and except() remove the keys (Arr::forget() unsets a key that exists), only() keeps just them
                return \strcasecmp($method, 'only') === 0 ? \array_intersect_key($collection, $keys) : \array_diff_key($collection, $keys);
        }
        return null;
    }

    /**
     * Evaluates the keys passed to forget(), except() or only(): one literal key, or a list of literal keys
     * (except() and only() also take several keys as separate arguments).
     *
     * @return ?array<int|string,true> the keys (as the keys of the array), or null if they are not known
     */
    private static function evaluateKeys(Node $args, bool $allow_variadic): ?array
    {
        $count = \count($args->children);
        if ($count === 0 || ($count > 1 && !$allow_variadic)) {
            return null;
        }
        $nodes = $args->children;
        $list = $nodes[0];
        if ($count === 1 && $list instanceof Node && $list->kind === ast\AST_ARRAY) {
            $nodes = [];
            foreach ($list->children as $elem) {
                if (!($elem instanceof Node) || $elem->kind !== ast\AST_ARRAY_ELEM) {
                    // A spread
                    return null;
                }
                $nodes[] = $elem->children['value'];
            }
        }
        $result = [];
        foreach ($nodes as $key) {
            if (!\is_string($key) && !\is_int($key)) {
                // Not a literal (a key that depends on the environment must not remove an alias), a named argument or a spread
                return null;
            }
            $result[$key] = true;
        }
        return $result;
    }

    /**
     * Resolves the class name in an AST_NAME node to a fully qualified name without a leading backslash,
     * with the namespace and `use` statements of the file.
     */
    public function resolveClassName(Node $name_node): ?string
    {
        $name = $name_node->children['name'] ?? null;
        if (!\is_string($name) || $name === '') {
            return null;
        }
        $flags = $name_node->flags;
        if ($flags & ast\flags\NAME_RELATIVE) {
            // namespace\Foo
            return self::joinNamespace($this->namespace, $name);
        }
        if ($name[0] === '\\') {
            return \ltrim($name, '\\');
        }
        if (($flags & ast\flags\NAME_NOT_FQ) === 0) {
            // NAME_FQ
            return $name;
        }
        $lower = \strtolower($name);
        if (\in_array($lower, ['self', 'static'], true)) {
            return $this->self_class;
        }
        if (\in_array($lower, ['parent', 'int', 'string', 'float', 'bool', 'array', 'mixed', 'void', 'null', 'object', 'callable', 'iterable', 'never', 'false', 'true'], true)) {
            return null;
        }
        $parts = \explode('\\', $name, 2);
        $imported = $this->use_map[\strtolower($parts[0])] ?? null;
        if ($imported !== null) {
            return isset($parts[1]) ? $imported . '\\' . $parts[1] : $imported;
        }
        return self::joinNamespace($this->namespace, $name);
    }

    private static function joinNamespace(string $namespace, string $name): string
    {
        return $namespace === '' ? $name : $namespace . '\\' . $name;
    }

    /**
     * Parses PHP code with php-ast (or with Phan's polyfill parser if php-ast is not used). Never throws.
     */
    public static function parseCode(string $code): ?Node
    {
        return StaticIncludeResolver::parseCode($code);
    }

    /**
     * Reads and parses a PHP file. Returns null if it is missing, unreadable or unparsable. Never throws.
     */
    public static function parseFile(string $path): ?Node
    {
        return StaticIncludeResolver::parseFile($path);
    }

    /**
     * Returns true if the file calls the static method $method_name of the class $class_name anywhere
     * (e.g. `Application::configure(...)` in `bootstrap/app.php`), resolving the class name with the file's `use` statements.
     *
     * @param string $class_name the fully qualified class name, without a leading backslash
     */
    public static function containsStaticCall(Node $root, string $class_name, string $method_name): bool
    {
        $namespace = '';
        $use_map = [];
        // Collect the namespace and the `use` statements (of the last namespace of the file)
        self::walkTopLevel($root, $namespace, $use_map, /** @param array<string,string> $unused_use_map */ static function (Node $unused_stmt, string $unused_namespace, array $unused_use_map): bool {
            return false;
        });
        return self::containsStaticCallInner($root, new self($namespace, $use_map), $class_name, $method_name);
    }

    private static function containsStaticCallInner(Node $node, self $evaluator, string $class_name, string $method_name): bool
    {
        if ($node->kind === ast\AST_STATIC_CALL) {
            $class = $node->children['class'];
            $method = $node->children['method'];
            if ($class instanceof Node && $class->kind === ast\AST_NAME && \is_string($method) && \strcasecmp($method, $method_name) === 0 &&
                \strcasecmp($evaluator->resolveClassName($class) ?? '', $class_name) === 0) {
                return true;
            }
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node && self::containsStaticCallInner($child, $evaluator, $class_name, $method_name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if the code calls an instance method named $method_name anywhere (e.g. `$app->dontMergeFrameworkConfiguration()`).
     */
    public static function containsMethodCall(Node $node, string $method_name): bool
    {
        if ($node->kind === ast\AST_METHOD_CALL || $node->kind === ast\AST_NULLSAFE_METHOD_CALL) {
            $method = $node->children['method'];
            if (\is_string($method) && \strcasecmp($method, $method_name) === 0) {
                return true;
            }
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node && self::containsMethodCall($child, $method_name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The most files that evaluateFile() follows through `return require __DIR__ . '/other.php';`
     */
    public const MAX_INCLUDE_DEPTH = 5;

    /**
     * Evaluates the value that a PHP file returns (as a configuration file does), without running it.
     *
     * If the file returns `require __DIR__ . '/other.php'` (or `include`, `require_once`, `include_once`) with a literal path
     * that is in $allowed_root, the value that file returns is evaluated in the same way (at most MAX_INCLUDE_DEPTH files, no cycles).
     *
     * @param string $allowed_root the directory that included files must be in (the project root)
     * @param ?array<mixed> $default_aliases see the constructor
     * @param array<string,true> $visited the files being evaluated (to stop at cycles)
     * @return array<mixed>|string|int|float|bool|UnresolvedValue|null null if the file does not exist,
     * UnresolvedValue if it exists but what it returns is not known (unreadable, unparsable, no `return`, or not a literal value)
     */
    public static function evaluateFile(string $path, string $allowed_root, ?array $default_aliases = null, array $visited = []): array|string|int|float|bool|UnresolvedValue|null
    {
        if (!\file_exists($path)) {
            return null;
        }
        $root = self::parseFile($path);
        if (!$root) {
            return UnresolvedValue::instance();
        }
        $found = self::findReturnedExpression($root, $default_aliases);
        if (!$found) {
            return UnresolvedValue::instance();
        }
        [$evaluator, $expr] = $found;
        $included = self::getIncludedPath($expr, $path);
        if ($included === null) {
            return $evaluator->evaluate($expr);
        }
        // `return require __DIR__ . '/other.php';`
        $real_path = \realpath($included);
        $real_root = \realpath($allowed_root);
        $visited[(string)\realpath($path)] = true;
        if (!\is_string($real_path) || !\is_string($real_root) || isset($visited[$real_path]) || \count($visited) > self::MAX_INCLUDE_DEPTH ||
            !\str_starts_with($real_path, \rtrim($real_root, \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR)) {
            return UnresolvedValue::instance();
        }
        return self::evaluateFile($real_path, $allowed_root, $default_aliases, $visited) ?? UnresolvedValue::instance();
    }

    /**
     * Returns the path of the file in `require __DIR__ . '/other.php'` (also include, require_once, include_once), or null if $expr is not that.
     *
     * @param Node|string|int|float|bool|null $expr
     */
    private static function getIncludedPath(Node|string|int|float|bool|null $expr, string $path): ?string
    {
        if (!($expr instanceof Node) || $expr->kind !== ast\AST_INCLUDE_OR_EVAL || $expr->flags === ast\flags\EXEC_EVAL) {
            return null;
        }
        $concat = $expr->children['expr'];
        if (!($concat instanceof Node) || $concat->kind !== ast\AST_BINARY_OP || $concat->flags !== ast\flags\BINARY_CONCAT) {
            return null;
        }
        $dir = $concat->children['left'];
        $relative = $concat->children['right'];
        if (!($dir instanceof Node) || $dir->kind !== ast\AST_MAGIC_CONST || $dir->flags !== ast\flags\MAGIC_DIR ||
            !\is_string($relative) || $relative === '' || ($relative[0] !== '/' && $relative[0] !== '\\')) {
            return null;
        }
        return \dirname($path) . $relative;
    }

    /**
     * Finds the `return <expr>;` statement at the top level of a file (as in a configuration file that returns an array),
     * and returns the expression with an evaluator for the namespace and `use` statements before it.
     * Returns null unless that is the only `return` statement of the file's code (one in an `if`, a loop, `try`, ... makes the value unknown).
     *
     * @param ?array<mixed> $default_aliases see the constructor
     * @return ?array{0:self,1:Node|string|int|float|bool|null}
     */
    public static function findReturnedExpression(Node $root, ?array $default_aliases = null): ?array
    {
        $namespace = '';
        $use_map = [];
        $found = null;
        self::walkTopLevel($root, $namespace, $use_map, /** @param array<string,string> $use_map */ static function (Node $stmt, string $namespace, array $use_map) use (&$found, $default_aliases): bool {
            if ($stmt->kind !== ast\AST_RETURN) {
                return false;
            }
            $found = [new self($namespace, $use_map, null, $default_aliases), $stmt->children['expr']];
            return true;
        });
        if ($found !== null && self::countReturns($root) !== 1) {
            // Another `return` (e.g. `if (file_exists($f)) { return require $f; }` before `return [...];`):
            // which one returns the value of the file is not known statically
            return null;
        }
        return $found;
    }

    /**
     * Counts the `return` statements of the code of a file (not those of the functions, closures and classes it declares).
     */
    private static function countReturns(Node $node): int
    {
        $count = 0;
        foreach ($node->children as $child) {
            if (!($child instanceof Node)) {
                continue;
            }
            switch ($child->kind) {
                case ast\AST_RETURN:
                    $count++;
                    break;
                case ast\AST_FUNC_DECL:
                case ast\AST_CLOSURE:
                case ast\AST_ARROW_FUNC:
                case ast\AST_CLASS:
                    // Another scope
                    continue 2;
            }
            $count += self::countReturns($child);
        }
        return $count;
    }

    /**
     * Finds the declaration of a method of a class in a file, and returns its statements with an evaluator for the code of that class.
     *
     * @param string $class_name the fully qualified name of the class, without a leading backslash
     * @return ?array{0:self,1:Node} the evaluator and the AST_STMT_LIST of the method
     */
    public static function findMethodStatements(Node $root, string $class_name, string $method_name): ?array
    {
        $namespace = '';
        $use_map = [];
        $found = null;
        self::walkTopLevel($root, $namespace, $use_map, /** @param array<string,string> $use_map */ static function (Node $stmt, string $namespace, array $use_map) use (&$found, $class_name, $method_name): bool {
            $name = $stmt->children['name'] ?? null;
            if ($stmt->kind !== ast\AST_CLASS || !\is_string($name)) {
                return false;
            }
            $fqcn = self::joinNamespace($namespace, $name);
            if (\strcasecmp($fqcn, $class_name) !== 0) {
                return false;
            }
            foreach ($stmt->children['stmts']->children ?? [] as $member) {
                if (!($member instanceof Node) || $member->kind !== ast\AST_METHOD) {
                    continue;
                }
                $member_name = $member->children['name'];
                if (\is_string($member_name) && \strcasecmp($member_name, $method_name) === 0) {
                    $stmts = $member->children['stmts'];
                    if ($stmts instanceof Node) {
                        $found = [new self($namespace, $use_map, $fqcn), $stmts];
                    }
                    return true;
                }
            }
            return true;
        });
        return $found;
    }

    /**
     * Finds the declaration of a property of a class in a file, and evaluates its default value.
     *
     * @param string $class_name the fully qualified name of the class, without a leading backslash
     * @return array<mixed>|string|int|float|bool|null|UnresolvedValue the default value (null without one), or UnresolvedValue
     * if the class or the property is not in the file
     */
    public static function findPropertyDefault(Node $root, string $class_name, string $property_name): array|string|int|float|bool|null|UnresolvedValue
    {
        $namespace = '';
        $use_map = [];
        $found = UnresolvedValue::instance();
        self::walkTopLevel($root, $namespace, $use_map, /** @param array<string,string> $use_map */ static function (Node $stmt, string $namespace, array $use_map) use (&$found, $class_name, $property_name): bool {
            $name = $stmt->children['name'] ?? null;
            if ($stmt->kind !== ast\AST_CLASS || !\is_string($name)) {
                return false;
            }
            $fqcn = self::joinNamespace($namespace, $name);
            if (\strcasecmp($fqcn, $class_name) !== 0) {
                return false;
            }
            foreach ($stmt->children['stmts']->children ?? [] as $member) {
                if (!($member instanceof Node) || $member->kind !== ast\AST_PROP_GROUP) {
                    continue;
                }
                foreach ($member->children['props']->children ?? [] as $prop) {
                    if ($prop instanceof Node && $prop->kind === ast\AST_PROP_ELEM && $prop->children['name'] === $property_name) {
                        $found = (new self($namespace, $use_map, $fqcn))->evaluate($prop->children['default']);
                        return true;
                    }
                }
            }
            return true;
        });
        return $found;
    }

    /**
     * Calls $callback for each top-level statement (also in `namespace X { ... }`) with the namespace and `use` map in effect,
     * until it returns true.
     *
     * @param array<string,string> $use_map
     * @param \Closure(Node,string,array<string,string>):bool $callback
     */
    private static function walkTopLevel(Node $stmts, string &$namespace, array &$use_map, \Closure $callback): bool
    {
        foreach ($stmts->children as $stmt) {
            if (!($stmt instanceof Node)) {
                continue;
            }
            switch ($stmt->kind) {
                case ast\AST_NAMESPACE:
                    $namespace_name = $stmt->children['name'];
                    $namespace = \is_string($namespace_name) ? \ltrim($namespace_name, '\\') : '';
                    $use_map = [];
                    $body = $stmt->children['stmts'];
                    if ($body instanceof Node) {
                        if (self::walkTopLevel($body, $namespace, $use_map, $callback)) {
                            return true;
                        }
                        $namespace = '';
                        $use_map = [];
                    }
                    break;
                case ast\AST_USE:
                    if ($stmt->flags === ast\flags\USE_NORMAL) {
                        self::addUses($stmt, '', $use_map);
                    }
                    break;
                case ast\AST_GROUP_USE:
                    $prefix = $stmt->children['prefix'];
                    $uses = $stmt->children['uses'];
                    if (\is_string($prefix) && $uses instanceof Node) {
                        self::addUses($uses, \ltrim($prefix, '\\') . '\\', $use_map, $stmt->flags);
                    }
                    break;
                case ast\AST_STMT_LIST:
                    if (self::walkTopLevel($stmt, $namespace, $use_map, $callback)) {
                        return true;
                    }
                    break;
                default:
                    if ($callback($stmt, $namespace, $use_map)) {
                        return true;
                    }
                    break;
            }
        }
        return false;
    }

    /**
     * @param array<string,string> $use_map
     */
    private static function addUses(Node $use, string $prefix, array &$use_map, int $group_flags = 0): void
    {
        foreach ($use->children as $elem) {
            if (!($elem instanceof Node) || $elem->kind !== ast\AST_USE_ELEM) {
                continue;
            }
            $flags = $elem->flags ?: $group_flags ?: $use->flags;
            if ($flags !== ast\flags\USE_NORMAL) {
                // `use function` or `use const`
                continue;
            }
            $name = $elem->children['name'];
            if (!\is_string($name) || $name === '') {
                continue;
            }
            $full_name = $prefix . \ltrim($name, '\\');
            $alias = $elem->children['alias'];
            if (!\is_string($alias)) {
                $pos = \strrpos($full_name, '\\');
                $alias = $pos === false ? $full_name : \substr($full_name, $pos + 1);
            }
            $use_map[\strtolower($alias)] = $full_name;
        }
    }
}

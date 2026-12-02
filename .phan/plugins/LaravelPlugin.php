<?php

declare(strict_types=1);

use ast\Node;
use LaravelPlugin\Eloquent;
use LaravelPlugin\ProjectFacts;
use LaravelPlugin\ProjectReader;
use Phan\AST\UnionTypeVisitor;
use Phan\CodeBase;
use Phan\Config;
use Phan\Language\Context;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\Comment\Assertion;
use Phan\Language\Element\Func;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Element\Method;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedFunctionName;
use Phan\Language\Type\ClassStringType;
use Phan\Language\Type\LiteralStringType;
use Phan\Language\Type\NullType;
use Phan\Language\UnionType;
use Phan\PluginV3;
use Phan\PluginV3\AnalyzeFunctionCallCapability;
use Phan\PluginV3\BeforeAnalyzeCapability;
use Phan\PluginV3\MagicMethodCapability;
use Phan\PluginV3\MagicPropertyCapability;
use Phan\PluginV3\ReturnTypeOverrideCapability;
use Phan\PluginV3\SuppressionCapability;
use Phan\Suggestion;

require_once __DIR__ . '/LaravelPlugin/StaticEvaluator.php';
require_once __DIR__ . '/LaravelPlugin/ProjectReader.php';
require_once __DIR__ . '/LaravelPlugin/RelationReader.php';
require_once __DIR__ . '/LaravelPlugin/Eloquent.php';

/**
 * Makes Phan understand a few conventions of Laravel applications that the framework's declarations do not express.
 *
 * - The global facade aliases (`\DB`, `\Log`, `\Auth`, ... and those of `config/app.php` and of installed packages)
 *   are registered as class aliases before the analysis (BeforeAnalyzeCapability).
 * - `auth()` is `Illuminate\Auth\AuthManager`, and `user()` of the authentication guards, of the `Auth` facade and of a request
 *   is the user model configured in `config/auth.php` (ReturnTypeOverrideCapability).
 * - `app('cache')`, `resolve('cache')` and `App::make('cache')` with one of the framework's container keys are the bound class,
 *   `App::make(Foo::class)` is `Foo`, and `now()`/`today()` are `Illuminate\Support\Carbon` (ReturnTypeOverrideCapability).
 * - `abort_if()`, `abort_unless()`, `throw_if()` and `throw_unless()` narrow their condition (AnalyzeFunctionCallCapability).
 * - Eloquent: a call that a model forwards to its query builder (`User::where(...)`, `User::find(1)`, `$user->where(...)`), a local scope
 *   (`User::active()`, `User::query()->active()`) and a dynamic where are the method of the builder, the scope or the base query builder
 *   that handles it, with the builder's template type TModel substituted (MagicMethodCapability); a relation property (`$user->posts`)
 *   is the result of the relation that the method of that name returns (MagicPropertyCapability); a write of a scalar, null or a date
 *   to an attribute that the model's doc comment declares (`(at)property int $count`) is not a type mismatch, since Eloquent converts it
 *   (SuppressionCapability). See LaravelPlugin/Eloquent.php.
 *
 * Everything is read statically: the configuration files and the framework's files are parsed, never included or run.
 * The plugin does nothing if the code base does not have the classes of laravel/framework.
 *
 * Set the environment variable PHAN_DEBUG_LARAVEL_PLUGIN=1 to print what was read.
 */
final class LaravelPlugin extends PluginV3 implements
    AnalyzeFunctionCallCapability,
    BeforeAnalyzeCapability,
    MagicMethodCapability,
    MagicPropertyCapability,
    ReturnTypeOverrideCapability,
    SuppressionCapability
{
    private const AUTH_HELPER = 'auth helper';
    private const DEFAULT_GUARD_USER = 'default guard user';
    private const REQUEST_USER = 'request user';
    private const ANY_GUARD_USER = 'any guard user';
    private const CONTAINER = 'container';
    private const CARBON = 'carbon';

    /**
     * The functions and methods whose return types this plugin overrides => what they return.
     * (A method or function that is not in the code base is skipped.)
     */
    private const RETURN_TYPE_OVERRIDES = [
        // auth() and auth(null): AuthManager instead of the Factory contract (AuthManager has (at)mixin Guard and StatefulGuard)
        '\auth' => self::AUTH_HELPER,
        // The user model of the default guard
        '\Illuminate\Support\Facades\Auth::user' => self::DEFAULT_GUARD_USER,
        '\Illuminate\Auth\AuthManager::user' => self::DEFAULT_GUARD_USER,
        // The user model of the guard named by the argument (the default guard without an argument)
        '\Illuminate\Http\Request::user' => self::REQUEST_USER,
        // A guard that may be any guard: the user models of all guards
        '\Illuminate\Contracts\Auth\Guard::user' => self::ANY_GUARD_USER,
        '\Illuminate\Contracts\Auth\StatefulGuard::user' => self::ANY_GUARD_USER,
        '\Illuminate\Auth\SessionGuard::user' => self::ANY_GUARD_USER,
        '\Illuminate\Auth\TokenGuard::user' => self::ANY_GUARD_USER,
        '\Illuminate\Auth\RequestGuard::user' => self::ANY_GUARD_USER,
        // A container key ('cache', 'config', ...) or a class name
        '\app' => self::CONTAINER,
        '\resolve' => self::CONTAINER,
        '\Illuminate\Support\Facades\App::make' => self::CONTAINER,
        '\Illuminate\Support\Facades\App::makeWith' => self::CONTAINER,
        // Illuminate\Support\Carbon (declared as Carbon\CarbonInterface)
        '\now' => self::CARBON,
        '\today' => self::CARBON,
    ];

    /**
     * The functions that throw unless their first argument is truthy (Assertion::IS_TRUE) or falsey (Assertion::IS_FALSE).
     */
    private const ASSERTION_FUNCTIONS = [
        '\abort_if' => Assertion::IS_FALSE,
        '\abort_unless' => Assertion::IS_TRUE,
        '\throw_if' => Assertion::IS_FALSE,
        '\throw_unless' => Assertion::IS_TRUE,
    ];

    private const AUTH_MANAGER_CLASS = '\Illuminate\Auth\AuthManager';
    private const AUTHENTICATABLE_CLASS = '\Illuminate\Contracts\Auth\Authenticatable';
    private const CARBON_CLASS = '\Illuminate\Support\Carbon';

    /** @var bool true once the project was read (it is read once per run) */
    private bool $did_read_facts = false;

    /** @var ?ProjectFacts what was read from the project, or null if it is not a Laravel project */
    private ?ProjectFacts $facts = null;

    /** @var int the process that read $facts (an analysis in a forked process reads the project again) */
    private int $facts_pid = 0;

    /** @var bool true once an analysis used $facts (the next analysis in the same process reads the project again) */
    private bool $facts_used_by_analysis = false;

    /** @var array<string,string> the lowercase names of the registered class aliases => their names */
    private array $registered_aliases = [];

    /** @var array<string,?UnionType> the type of user() for a guard name ('' for any guard), null if unknown */
    private array $user_type_cache = [];

    /** @var Eloquent|false|null what is known about Eloquent for this analysis (false if it is not supported, null before it is created) */
    private Eloquent|false|null $eloquent = null;

    /**
     * Reads the facts about the project once per run (in the main process, before the analysis workers are forked).
     */
    private function getFacts(CodeBase $code_base): ?ProjectFacts
    {
        if ($this->did_read_facts) {
            return $this->facts;
        }
        $this->did_read_facts = true;
        $this->facts_pid = (int)\getmypid();
        $this->facts_used_by_analysis = false;
        try {
            $this->facts = (new ProjectReader($code_base, Config::getProjectRootDirectory()))->read();
        } catch (\Throwable $e) {
            self::debug('failed to read the project: ' . $e->getMessage());
            $this->facts = null;
        }
        if ($this->facts) {
            foreach ($this->facts->notes as $note) {
                self::debug($note);
            }
        } else {
            self::debug('laravel/framework was not found in the code base, doing nothing');
        }
        return $this->facts;
    }

    /**
     * Returns the facts for an analysis, which starts by calling getReturnTypeOverrides().
     *
     * The daemon and the language server analyze several times (in forked processes, or in the same process without pcntl),
     * and the files can change in between: the project is read again for each analysis, except for the first one in the process
     * that read it in beforeAnalyze(). (The class aliases are only registered in beforeAnalyze(), when the daemon or the
     * language server starts; an alias whose class no longer exists, or whose name is now a declared class, is skipped.)
     */
    private function getFactsForAnalysis(CodeBase $code_base): ?ProjectFacts
    {
        if (!$this->did_read_facts || $this->facts_used_by_analysis || $this->facts_pid !== (int)\getmypid()) {
            $this->did_read_facts = false;
            $this->user_type_cache = [];
        }
        // (The Eloquent classes and the models are read again for each analysis)
        $this->eloquent = null;
        $facts = $this->getFacts($code_base);
        $this->facts_used_by_analysis = true;
        return $facts;
    }

    private static function debug(string $message): void
    {
        if (\getenv('PHAN_DEBUG_LARAVEL_PLUGIN')) {
            // @phan-suppress-next-line PhanPluginRemoveDebugCall
            \fwrite(\STDERR, "LaravelPlugin: $message\n");
        }
    }

    /**
     * Registers the facade aliases as class aliases. This runs after parsing and before the classes are hydrated
     * and before the analysis workers are forked, so the aliases exist in all of them.
     */
    public function beforeAnalyze(CodeBase $code_base): void
    {
        $facts = $this->getFacts($code_base);
        if (!$facts || !$facts->aliases) {
            return;
        }
        $context = (new Context())->withFile('config' . \DIRECTORY_SEPARATOR . 'app.php');
        $registered = 0;
        $seen = [];
        foreach ($facts->aliases as $alias => $target) {
            try {
                $alias_fqsen = FullyQualifiedClassName::fromFullyQualifiedString($alias);
                $target_fqsen = FullyQualifiedClassName::fromFullyQualifiedString($target);
                $key = \strtolower($alias_fqsen->__toString());
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                if ($code_base->hasClassWithFQSEN($alias_fqsen)) {
                    // A class (or interface, trait, enum) with that name is declared: it is used instead of the alias,
                    // as the autoloader of the aliases would never be asked for it.
                    self::debug("not registering the alias $alias: a class with that name exists");
                    continue;
                }
                if (!$code_base->hasClassWithFQSEN($target_fqsen)) {
                    self::debug("not registering the alias $alias: its class $target is not in the code base");
                    continue;
                }
                $code_base->addClassAliasFromPlugin($target_fqsen, $alias_fqsen, $context, 0);
                $this->registered_aliases[\ltrim($key, '\\')] = \ltrim($alias_fqsen->__toString(), '\\');
                $registered++;
            } catch (\Throwable) {
                // An invalid class name
                continue;
            }
        }
        self::debug("registered $registered class aliases");
    }

    /**
     * @return array<string,Closure(CodeBase,Context,FunctionInterface,list<Node|string|int|float>):UnionType>
     */
    public function getReturnTypeOverrides(CodeBase $code_base): array
    {
        $facts = $this->getFactsForAnalysis($code_base);
        if (!$facts) {
            return [];
        }
        $result = [];
        foreach (self::RETURN_TYPE_OVERRIDES as $fqsen => $kind) {
            $closure = match ($kind) {
                self::AUTH_HELPER => self::makeAuthHelperOverride($code_base),
                self::DEFAULT_GUARD_USER => $this->makeUserOverride(false),
                self::ANY_GUARD_USER => $this->makeUserOverride(true),
                self::REQUEST_USER => $this->makeRequestUserOverride(),
                self::CONTAINER => self::makeContainerOverride($facts->container_bindings, $facts->core_container_keys, $this->registered_aliases),
                self::CARBON => self::makeCarbonOverride($code_base),
            };
            if ($closure) {
                $result[$fqsen] = self::neverThrow($closure);
            }
        }
        return $result;
    }

    /**
     * @param Closure(CodeBase,Context,FunctionInterface,list<Node|string|int|float>):UnionType $closure
     * @return Closure(CodeBase,Context,FunctionInterface,list<Node|string|int|float>):UnionType
     * a closure returning the declared type if $closure throws (e.g. for an invalid class name)
     */
    private static function neverThrow(Closure $closure): Closure
    {
        /**
         * @param list<Node|string|int|float> $args
         */
        return static function (CodeBase $code_base, Context $context, FunctionInterface $function, array $args) use ($closure): UnionType {
            try {
                return $closure($code_base, $context, $function, $args);
            } catch (\Throwable) {
                return self::getDeclaredReturnType($code_base, $context, $function, $args);
            }
        };
    }

    /**
     * Returns the type that Phan infers for the call without this plugin: the declared type, with the conditional return type
     * and the template types resolved for the arguments.
     *
     * @param array<int,Node|string|int|float> $args (sparse if an argument is omitted, as for named arguments)
     */
    private static function getDeclaredReturnType(CodeBase $code_base, Context $context, FunctionInterface $function, array $args): UnionType
    {
        $template_type_map = [];
        $template_type_list = $function->getComment()?->getTemplateTypeList() ?? [];
        if ($template_type_list && ($function instanceof Func || $function instanceof Method)) {
            $args_types = null;
            foreach ($template_type_list as $template_type) {
                $extractor = $function->getTemplateTypeExtractorClosure($code_base, $template_type);
                if (!$extractor) {
                    continue;
                }
                $args_types ??= \array_map(static function (Node|string|int|float $arg) use ($code_base, $context): UnionType {
                    return UnionTypeVisitor::unionTypeFromNode($code_base, $context, $arg);
                }, $args);
                $template_type_map[$template_type->getName()] = $extractor($args_types, $context);
            }
        }
        $type = $function->resolveConditionalReturnType($code_base, $context, $args, $template_type_map) ?? $function->getUnionType();
        return $template_type_map ? $type->withTemplateParameterTypeMapKeepingUnknownMembers($template_type_map) : $type;
    }

    /**
     * Returns the possible values of an argument if each of them is a literal string or null, e.g. `['cache']` for `'cache'`,
     * `['cache', null]` for `$flag ? 'cache' : null`, and `[null]` for an omitted argument or `null`.
     * Returns null if the argument may be anything else (`string`, a variable of unknown type, a class-string, ...):
     * then only the declared type is known.
     *
     * @param Node|string|int|float|null $arg null for an omitted argument
     * @return ?list<?string>
     */
    private static function getLiteralAlternatives(CodeBase $code_base, Context $context, Node|string|int|float|null $arg): ?array
    {
        if ($arg === null || self::isNullLiteral($arg)) {
            return [null];
        }
        if (\is_string($arg)) {
            return [$arg];
        }
        if (!($arg instanceof Node)) {
            return null;
        }
        if ($arg->kind === ast\AST_UNPACK) {
            // `app(...$args)`: the type of the node is the type of the elements, and there may be no element at all
            return null;
        }
        $type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $arg);
        if ($type->isEmpty()) {
            return null;
        }
        $strings = [];
        $has_null = false;
        foreach ($type->getTypeSet() as $inner_type) {
            if ($inner_type instanceof LiteralStringType) {
                $strings[$inner_type->getValue()] = true;
                $has_null = $has_null || $inner_type->isNullable();
            } elseif ($inner_type instanceof NullType) {
                $has_null = true;
            } else {
                return null;
            }
        }
        $result = \array_map('strval', \array_keys($strings));
        if ($has_null) {
            $result[] = null;
        }
        return $result;
    }

    /**
     * @param Node|string|int|float|null $arg
     */
    private static function isNullLiteral(Node|string|int|float|null $arg): bool
    {
        return $arg instanceof Node && $arg->kind === ast\AST_CONST &&
            \strcasecmp(\ltrim((string)($arg->children['name']->children['name'] ?? ''), '\\'), 'null') === 0;
    }

    /**
     * @return ?UnionType the type of the class $fqsen_string if it is in the code base (an object type, not an interface type
     * unless $allow_interface)
     */
    private static function getClassType(CodeBase $code_base, string $fqsen_string, bool $allow_interface = false): ?UnionType
    {
        try {
            $fqsen = FullyQualifiedClassName::fromFullyQualifiedString($fqsen_string);
        } catch (\Throwable) {
            return null;
        }
        if (!$code_base->hasClassWithFQSEN($fqsen)) {
            return null;
        }
        $class = $code_base->getClassByFQSENWithoutHydrating($fqsen);
        if (!$allow_interface && ($class->isInterface() || $class->isTrait())) {
            return null;
        }
        // (The name of the declaration: $fqsen_string may differ in case, or be a class alias)
        return $class->getFQSEN()->asType()->asPHPDocUnionType();
    }

    private static function makeAuthHelperOverride(CodeBase $code_base): ?Closure
    {
        $auth_manager_type = self::getClassType($code_base, self::AUTH_MANAGER_CLASS);
        if (!$auth_manager_type) {
            return null;
        }
        /**
         * @param list<Node|string|int|float> $args
         */
        return static function (CodeBase $code_base, Context $context, FunctionInterface $function, array $args) use ($auth_manager_type): UnionType {
            $alternatives = self::getLiteralAlternatives($code_base, $context, $args[0] ?? null);
            if ($alternatives === null) {
                return self::getDeclaredReturnType($code_base, $context, $function, $args);
            }
            // For each possible value: AuthManager for null, the declared type for a guard name
            $result = UnionType::empty();
            foreach ($alternatives as $guard) {
                if ($guard === null) {
                    $type = $auth_manager_type;
                } else {
                    $alternative_args = $args;
                    $alternative_args[0] = $guard;
                    $type = self::getDeclaredReturnType($code_base, $context, $function, $alternative_args);
                }
                if ($type->isEmpty()) {
                    // One of the values gives an unknown type: so does the call
                    return self::getDeclaredReturnType($code_base, $context, $function, $args);
                }
                $result = $result->withUnionType($type);
            }
            return $result;
        };
    }

    /**
     * Returns `?Model` for the user model of the guard $guard_name (null for the default guard, '' for any guard),
     * or null if that is not known: the guard or its provider is not in config/auth.php, its model is not a literal
     * (or `env()` with a literal default), the model is not in the code base, or does not implement Authenticatable.
     */
    private function getUserType(CodeBase $code_base, ?string $guard_name): ?UnionType
    {
        $facts = $this->facts;
        if (!$facts) {
            return null;
        }
        if ($guard_name === null) {
            $guard_name = $facts->default_guard;
            if ($guard_name === null) {
                return null;
            }
            $cache_key = 'guard:' . $guard_name;
        } else {
            $cache_key = $guard_name === '' ? '*' : 'guard:' . $guard_name;
        }
        if (\array_key_exists($cache_key, $this->user_type_cache)) {
            return $this->user_type_cache[$cache_key];
        }
        $result = null;
        if ($guard_name === '') {
            // Any guard: the union of the models of all guards, if all of them are known
            $models = [];
            foreach ($facts->guard_models as $model) {
                if ($model === null) {
                    $models = [];
                    break;
                }
                $models[\strtolower($model)] = $model;
            }
            if ($models) {
                $result = UnionType::empty();
                foreach ($models as $model) {
                    $type = self::getUserModelType($code_base, $model);
                    if (!$type) {
                        $result = null;
                        break;
                    }
                    $result = $result->withUnionType($type);
                }
            }
        } else {
            $model = $facts->guard_models[$guard_name] ?? null;
            if ($model !== null) {
                $result = self::getUserModelType($code_base, $model);
            }
        }
        return $this->user_type_cache[$cache_key] = $result?->nullableClone();
    }

    private static function getUserModelType(CodeBase $code_base, string $model): ?UnionType
    {
        $type = self::getClassType($code_base, $model);
        if (!$type) {
            return null;
        }
        $authenticatable = self::getClassType($code_base, self::AUTHENTICATABLE_CLASS, true);
        if (!$authenticatable) {
            return null;
        }
        if (!$type->asExpandedTypes($code_base)->hasType($authenticatable->getTypeSet()[0])) {
            return null;
        }
        return $type;
    }

    /**
     * @param bool $any_guard true for a guard that may be any guard, false for the default guard
     */
    private function makeUserOverride(bool $any_guard): Closure
    {
        $guard_name = $any_guard ? '' : null;
        /**
         * @param list<Node|string|int|float> $args
         */
        return function (CodeBase $code_base, Context $context, FunctionInterface $function, array $args) use ($guard_name): UnionType {
            return $this->getUserType($code_base, $guard_name) ?? self::getDeclaredReturnType($code_base, $context, $function, $args);
        };
    }

    private function makeRequestUserOverride(): Closure
    {
        /**
         * @param list<Node|string|int|float> $args
         */
        return function (CodeBase $code_base, Context $context, FunctionInterface $function, array $args): UnionType {
            $alternatives = self::getLiteralAlternatives($code_base, $context, $args[0] ?? null);
            if ($alternatives === null) {
                // A guard name that is not known: any guard
                $type = $this->getUserType($code_base, '');
            } else {
                // null for the default guard, or the guard names: the union of their user models, if all of them are known
                $type = UnionType::empty();
                foreach ($alternatives as $guard) {
                    $guard_type = $this->getUserType($code_base, $guard);
                    if (!$guard_type) {
                        $type = null;
                        break;
                    }
                    $type = $type->withUnionType($guard_type);
                }
            }
            return $type ?? self::getDeclaredReturnType($code_base, $context, $function, $args);
        };
    }

    /**
     * @param array<string,string> $bindings the well-known container keys => the class bound to them (empty if not known)
     * @param array<string,true> $core_keys the core container keys of the framework (never class names, even if their classes are not known)
     * @param array<string,string> $registered_aliases the lowercase names of the class aliases registered by this plugin => their names
     */
    private static function makeContainerOverride(array $bindings, array $core_keys, array $registered_aliases): Closure
    {
        $mixed_type = UnionType::fromFullyQualifiedPHPDocString('mixed');
        /**
         * @param list<Node|string|int|float> $args
         */
        return static function (CodeBase $code_base, Context $context, FunctionInterface $function, array $args) use ($bindings, $core_keys, $registered_aliases, $mixed_type): UnionType {
            $abstract = $args[0] ?? null;
            $alternatives = self::getLiteralAlternatives($code_base, $context, $abstract);
            if ($alternatives !== null) {
                $result = UnionType::empty();
                foreach ($alternatives as $string) {
                    $type = self::getContainerAlternativeType($code_base, $context, $function, $args, $string, $bindings, $core_keys, $registered_aliases, $mixed_type);
                    if ($type->isEmpty()) {
                        // One of the values gives an unknown type (e.g. a key that the application binds): so does the call
                        return self::getDeclaredReturnType($code_base, $context, $function, $args);
                    }
                    $result = $result->withUnionType($type);
                }
                return $result;
            }
            if ($abstract instanceof Node && $function instanceof Method) {
                // The facade's (at)method has no template: `App::make($class)` with a class-string<T>
                $abstract_type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $abstract);
                $result = UnionType::empty();
                foreach ($abstract_type->getTypeSet() as $type) {
                    if (!($type instanceof ClassStringType)) {
                        $result = UnionType::empty();
                        break;
                    }
                    $class_union_type = $type->getClassUnionType();
                    if ($class_union_type->isEmpty()) {
                        // `class-string` without a class: the result is not only the classes of the other types
                        $result = UnionType::empty();
                        break;
                    }
                    $result = $result->withUnionType($class_union_type);
                }
                if (!$result->isEmpty()) {
                    return $result;
                }
            }
            return self::getDeclaredReturnType($code_base, $context, $function, $args);
        };
    }

    /**
     * Returns the type of `app($string)` (or `resolve()`, `App::make()`) for one possible value of the argument ($string, or null).
     *
     * The container looks up the string exactly: a core key is the class bound to it (or `mixed` if that is not known, never a class
     * with that name), and a string that only matches a class alias of this plugin with a different case is not that class.
     *
     * @param array<int,Node|string|int|float> $args
     * @param array<string,string> $bindings
     * @param array<string,true> $core_keys
     * @param array<string,string> $registered_aliases
     */
    private static function getContainerAlternativeType(
        CodeBase $code_base,
        Context $context,
        FunctionInterface $function,
        array $args,
        ?string $string,
        array $bindings,
        array $core_keys,
        array $registered_aliases,
        UnionType $mixed_type
    ): UnionType {
        if ($string === null) {
            unset($args[0]);
            return self::getDeclaredReturnType($code_base, $context, $function, $args);
        }
        if (isset($core_keys[$string])) {
            $binding = $bindings[$string] ?? null;
            return ($binding !== null ? self::getClassType($code_base, $binding, true) : null) ?? $mixed_type;
        }
        $name = \ltrim($string, '\\');
        $alias = $registered_aliases[\strtolower($name)] ?? null;
        if ($alias !== null && $alias !== $name) {
            // e.g. 'debugbar' for the alias 'Debugbar': the alias loader does not create it
            return $mixed_type;
        }
        $type = self::getClassType($code_base, $name, true);
        if ($type) {
            return $type;
        }
        $args[0] = $string;
        return self::getDeclaredReturnType($code_base, $context, $function, $args);
    }

    private static function makeCarbonOverride(CodeBase $code_base): ?Closure
    {
        $carbon_type = self::getClassType($code_base, self::CARBON_CLASS);
        if (!$carbon_type) {
            return null;
        }
        /**
         * @param list<Node|string|int|float> $unused_args
         */
        return static function (CodeBase $unused_code_base, Context $unused_context, FunctionInterface $unused_function, array $unused_args) use ($carbon_type): UnionType {
            return $carbon_type;
        };
    }

    /**
     * Returns what is known about Eloquent, or null if this is not a Laravel project or its Eloquent builder is not generic.
     * (Created on first use in an analysis, in the process of the analysis: the caches it fills are per analysis.)
     */
    private function getEloquent(CodeBase $code_base): ?Eloquent
    {
        if ($this->eloquent === null) {
            if (!$this->did_read_facts || !$this->facts) {
                // Not a Laravel project, or not yet in the analysis phase
                return null;
            }
            try {
                $this->eloquent = Eloquent::create($code_base) ?? false;
            } catch (\Throwable $e) {
                self::debug('failed to read the Eloquent classes: ' . $e->getMessage());
                $this->eloquent = false;
            }
            self::debug($this->eloquent ? 'Eloquent: the builder is generic, forwarding calls of models' : 'Eloquent: not supported (no generic Illuminate\\Database\\Eloquent\\Builder)');
        }
        return $this->eloquent ?: null;
    }

    /**
     * A call that an Eloquent model forwards to its query builder, a local scope, or a dynamic where.
     * @unused-param $context
     */
    public function getMagicMethod(
        CodeBase $code_base,
        Context $context,
        Clazz $class,
        UnionType $object_type,
        string $method_name,
        bool $is_static,
        ?Method $method
    ): ?Method {
        $eloquent = $this->getEloquent($code_base);
        if (!$eloquent) {
            return null;
        }
        try {
            return $eloquent->getMagicMethod($code_base, $class, $object_type, $method_name, $is_static, $method);
        } catch (\Throwable $e) {
            self::debug("failed to resolve $method_name of {$class->getFQSEN()}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * A relation property of an Eloquent model.
     * @unused-param $context
     * @unused-param $object_type
     */
    public function getMagicPropertyType(
        CodeBase $code_base,
        Context $context,
        Clazz $class,
        UnionType $object_type,
        string $property_name
    ): ?UnionType {
        $eloquent = $this->getEloquent($code_base);
        if (!$eloquent) {
            return null;
        }
        try {
            return $eloquent->getRelationPropertyType($code_base, $class, $property_name);
        } catch (\Throwable $e) {
            self::debug("failed to resolve the property $property_name of {$class->getFQSEN()}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Suppresses the type mismatches of writes to the attributes of Eloquent models that Eloquent converts
     * (see Eloquent::isConvertedAttributeWrite()).
     * @unused-param $context
     * @unused-param $lineno
     * @unused-param $suggestion
     */
    public function shouldSuppressIssue(
        CodeBase $code_base,
        Context $context,
        string $issue_type,
        int $lineno,
        array $parameters,
        ?Suggestion $suggestion
    ): bool {
        if (!isset(Eloquent::ATTRIBUTE_WRITE_ISSUE_TYPES[$issue_type])) {
            return false;
        }
        $eloquent = $this->getEloquent($code_base);
        if (!$eloquent) {
            return false;
        }
        try {
            return $eloquent->isConvertedAttributeWrite($code_base, $issue_type, $parameters);
        } catch (\Throwable $e) {
            self::debug("failed to check a write to an attribute: " . $e->getMessage());
            return false;
        }
    }

    /**
     * (The suppressions do not come from comments: there is nothing for UnusedSuppressionPlugin to check)
     * @unused-param $code_base
     * @unused-param $file_path
     * @return array<string,list<int>>
     */
    public function getIssueSuppressionList(CodeBase $code_base, string $file_path): array
    {
        return [];
    }

    /**
     * @return array<string,Closure(CodeBase,Context,FunctionInterface,list<Node|string|int|float>,?Node):void>
     */
    public function getAnalyzeFunctionCallClosures(CodeBase $code_base): array
    {
        if (!$this->getFacts($code_base)) {
            return [];
        }
        $result = [];
        foreach (self::ASSERTION_FUNCTIONS as $fqsen_string => $assertion_type) {
            try {
                $fqsen = FullyQualifiedFunctionName::fromFullyQualifiedString($fqsen_string);
                if (!$code_base->hasFunctionWithFQSEN($fqsen)) {
                    continue;
                }
                $function = $code_base->getFunctionByFQSEN($fqsen);
                if ($function->isPHPInternal()) {
                    continue;
                }
                $closure = $function->createClosureForAssertion($code_base, new Assertion(UnionType::empty(), 'condition', $assertion_type), 0);
                if ($closure) {
                    $result[$fqsen_string] = $closure;
                }
            } catch (\Throwable) {
                continue;
            }
        }
        return $result;
    }
}

// Every plugin needs to return an instance of itself at the
// end of the file in which it's defined.
return new LaravelPlugin();

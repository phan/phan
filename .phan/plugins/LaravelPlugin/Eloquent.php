<?php

declare(strict_types=1);

namespace LaravelPlugin;

use ast;
use ast\Node;
use Phan\Analysis\BlockExitStatusChecker;
use Phan\AST\UnionTypeVisitor;
use Phan\CodeBase;
use Phan\Config;
use Phan\Language\Context;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\Comment\ConditionalReturnType;
use Phan\Language\Element\Flags;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Element\Method;
use Phan\Language\Element\Parameter;
use Phan\Language\Element\Variable;
use Phan\Language\Element\VariadicParameter;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\Scope\BranchScope;
use Phan\Language\Type;
use Phan\Language\Type\MixedType;
use Phan\Language\Type\NullType;
use Phan\Language\Type\VoidType;
use Phan\Language\UnionType;

/**
 * Resolves what Eloquent does at run time with the calls and properties that its classes handle in `__call()`,
 * `__callStatic()` and `__get()`, from the declarations of the framework's classes in Phan's code base:
 *
 * - A call of a method that a model does not have (`User::where(...)`, `$user->where(...)`) is forwarded to the model's
 *   query builder (`Model::__callStatic()` → `Model::__call()` → `newQuery()`), whose `__call()` calls a local scope of the model,
 *   returns the result of the base query builder for the methods in its `$passthru` list, and returns itself for the other methods
 *   of the base query builder and for dynamic wheres (`whereEmail()`).
 * - A call of a local scope on a builder (`User::query()->active()`).
 * - A read of a relation property (`$user->posts`) is the result of `getResults()` of the relation that the method `posts()` returns
 *   (without null for a relation to a single model, nothing for MorphTo).
 *
 * The result types are those that the framework declares for the method that handles the call, with the template types
 * of the builder (TModel) or the relation substituted. Whatever is not known statically keeps the type that Phan infers without the plugin.
 *
 * Nothing here is done for a framework whose Eloquent builder is not generic (Laravel 10 and older): the builder's methods
 * are then documented with `static` for the model, which would give wrong types.
 */
final class Eloquent
{
    public const MODEL_CLASS = '\Illuminate\Database\Eloquent\Model';
    public const BUILDER_CLASS = '\Illuminate\Database\Eloquent\Builder';
    public const BUILDER_CONTRACT = '\Illuminate\Contracts\Database\Eloquent\Builder';
    public const QUERY_BUILDER_CLASS = '\Illuminate\Database\Query\Builder';
    public const RELATION_CLASS = '\Illuminate\Database\Eloquent\Relations\Relation';
    public const MORPH_TO_CLASS = '\Illuminate\Database\Eloquent\Relations\MorphTo';
    public const SCOPE_ATTRIBUTE = '\Illuminate\Database\Eloquent\Attributes\Scope';
    public const ATTRIBUTE_CLASS = '\Illuminate\Database\Eloquent\Casts\Attribute';
    public const USE_ELOQUENT_BUILDER_ATTRIBUTE = '\Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder';

    /** The name of the variable that holds the receiver of the calls whose types are inferred (it cannot be a PHP variable name) */
    private const RECEIVER_VARIABLE = 'laravel plugin receiver';

    /** @var array<string,bool> class FQSEN => whether it is a subclass of Model */
    private array $is_model_cache = [];

    /** @var array<string,bool> class FQSEN => whether it is the Eloquent builder or a subclass */
    private array $is_builder_cache = [];

    /** @var array<string,?Method> model FQSEN, `::` or `->` and the method name (as called: a dynamic where depends on the case) => the method that handles the call (null if not known) */
    private array $magic_method_cache = [];

    /** @var array<string,?Type> model FQSEN => the type of its builder (null if not known) */
    private array $builder_type_cache = [];

    /** @var array<string,?array<string,true>> builder FQSEN => the lowercase method names of its `$passthru` (null if not known) */
    private array $passthru_cache = [];

    /** @var array<string,?UnionType> scope FQSEN and builder type => the type of a call of the scope on that builder (null if not known) */
    private array $scope_result_cache = [];

    /** @var array<string,?UnionType> model FQSEN and property name => the type of the relation property (null if not known) */
    private array $relation_property_cache = [];

    private function __construct(
        private readonly Clazz $model_class,
        private readonly Clazz $builder_class,
        private readonly string $builder_template_name,
        private readonly ?Clazz $query_builder_class,
        private readonly ?Clazz $relation_class,
        private readonly bool $has_scope_attribute,
    ) {
    }

    /**
     * Returns null if the code base does not have the Eloquent classes, or if the Eloquent builder is not generic.
     */
    public static function create(CodeBase $code_base): ?self
    {
        $model_class = self::getClass($code_base, self::MODEL_CLASS);
        $builder_class = self::getClass($code_base, self::BUILDER_CLASS);
        if (!$model_class || !$builder_class) {
            return null;
        }
        $template_names = \array_keys($builder_class->getTemplateTypeMap());
        if (\count($template_names) !== 1) {
            // Laravel 10 and older: `(at)return static|null` on the builder's find() is the model, not the builder
            return null;
        }
        return new self(
            $model_class,
            $builder_class,
            (string)$template_names[0],
            self::getClass($code_base, self::QUERY_BUILDER_CLASS),
            self::getClass($code_base, self::RELATION_CLASS),
            // (Laravel 12+ has the attribute for local scopes)
            self::getClass($code_base, self::SCOPE_ATTRIBUTE) !== null
        );
    }

    private static function debug(string $message): void
    {
        if (\getenv('PHAN_DEBUG_LARAVEL_PLUGIN')) {
            // @phan-suppress-next-line PhanPluginRemoveDebugCall
            \fwrite(\STDERR, "LaravelPlugin: $message\n");
        }
    }

    private static function getClass(CodeBase $code_base, string $fqsen_string): ?Clazz
    {
        try {
            $fqsen = FullyQualifiedClassName::fromFullyQualifiedString($fqsen_string);
        } catch (\Exception) {
            return null;
        }
        if (!$code_base->hasClassWithFQSEN($fqsen)) {
            return null;
        }
        return $code_base->getClassByFQSEN($fqsen);
    }

    /**
     * Returns true if $class is $ancestor or extends it (through any chain of parent classes).
     *
     * @param array<string,bool> $cache
     */
    private static function extendsClass(CodeBase $code_base, Clazz $class, Clazz $ancestor, array &$cache): bool
    {
        $key = $class->getFQSEN()->__toString();
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        $ancestor_fqsen = $ancestor->getFQSEN();
        $result = false;
        $current = $class;
        for ($depth = 0; $depth < 100; $depth++) {
            if ($current->getFQSEN() === $ancestor_fqsen) {
                $result = true;
                break;
            }
            if (!$current->hasParentType()) {
                break;
            }
            $parent_fqsen = $current->getParentClassFQSEN();
            if (!$code_base->hasClassWithFQSEN($parent_fqsen)) {
                break;
            }
            $current = $code_base->getClassByFQSENWithoutHydrating($parent_fqsen);
        }
        return $cache[$key] = $result;
    }

    /**
     * Returns true if $class extends Illuminate\Database\Eloquent\Model (Model itself is not a model)
     */
    public function isModel(CodeBase $code_base, Clazz $class): bool
    {
        return $class !== $this->model_class && self::extendsClass($code_base, $class, $this->model_class, $this->is_model_cache);
    }

    private function isBuilder(CodeBase $code_base, Clazz $class): bool
    {
        return self::extendsClass($code_base, $class, $this->builder_class, $this->is_builder_cache);
    }

    /**
     * Returns the method that handles a call of $method_name on a model or a builder that PHP sends to `__call()` or `__callStatic()`,
     * or null if it is not known (see \Phan\PluginV3\MagicMethodCapability::getMagicMethod()).
     */
    public function getMagicMethod(
        CodeBase $code_base,
        Clazz $class,
        UnionType $object_type,
        string $method_name,
        bool $is_static,
        ?Method $method
    ): ?Method {
        if (self::hasTemplateTypeReceiver($object_type)) {
            // `$class::create()` with `class-string<T>` (`(at)template T of User`), or `$model->where()` with a `T $model`:
            // the model is T, not the class of its bound
            return null;
        }
        if ($this->isModel($code_base, $class)) {
            if ($is_static) {
                // `parent::first()` in a subclass: the magic method runs for the called class (late static binding)
                $class = $this->getCalledModelClass($code_base, $class, $object_type) ?? $class;
            }
            if ($class->isAbstract()) {
                // `new static` in __callStatic() fails for an abstract class, and the builder of `$this` is that of a subclass
                return null;
            }
            if (!self::isFrameworkMethod($code_base, $class, '__call') || ($is_static && !self::isFrameworkMethod($code_base, $class, '__callStatic'))) {
                // The model (or a parent class or trait of the application) handles calls itself: what it does is not known
                return null;
            }
            if ($method && !($method->getPhanFlags() & Flags::IS_FROM_MIXIN) && !$this->isScopeWithAttribute($method)) {
                // A method that is not accessible here: Model::__callStatic() calls it on a new instance, and Model::__call()
                // handles a few of them itself. Only a local scope with the Scope attribute is forwarded to the builder.
                return null;
            }
            // (The method that handles the call only depends on the class and the name: it is created once per analysis)
            $key = $class->getFQSEN()->__toString() . ($is_static ? '::' : '->') . $method_name;
            if (\array_key_exists($key, $this->magic_method_cache)) {
                return $this->magic_method_cache[$key];
            }
            $builder_type = $this->getBuilderType($code_base, $class);
            // (Not known while it is being resolved: resolving a scope may analyze a call of the same name)
            $this->magic_method_cache[$key] = null;
            return $this->magic_method_cache[$key] = $builder_type ? $this->getBuilderMethod($code_base, $class, $builder_type, $method_name, $is_static) : null;
        }
        if (!$is_static && $this->isBuilder($code_base, $class) && self::isFrameworkMethod($code_base, $class, '__call')) {
            if (!$method) {
                return $this->getMethodOfBuilderObject($code_base, $class, $object_type, $method_name, false);
            }
            if ($method->getPhanFlags() & Flags::IS_FROM_MIXIN) {
                // A method of the base query builder (the builder's (at)mixin): Builder::__call() calls a local scope of the model
                // with that name first (`scopeLimit()` for `limit()`)
                return $this->getMethodOfBuilderObject($code_base, $class, $object_type, $method_name, true);
            }
        }
        return null;
    }

    /**
     * Returns true if the receiver of a call is (or contains) a template type, or a class-string of one
     */
    private static function hasTemplateTypeReceiver(UnionType $object_type): bool
    {
        foreach ($object_type->getTypeSet() as $type) {
            if ($type instanceof \Phan\Language\Type\TemplateType) {
                return true;
            }
            if ($type instanceof \Phan\Language\Type\ClassStringType && $type->getClassUnionType()->hasTemplateTypeRecursive()) {
                return true;
            }
        }
        return false;
    }

    /**
     * For a static call whose receiver ($object_type) is a model that extends $class (the class of `parent::`, `self::` or `static::`
     * in that model's context, see MagicMethodCapability), returns that model; otherwise null.
     */
    private function getCalledModelClass(CodeBase $code_base, Clazz $class, UnionType $object_type): ?Clazz
    {
        if ($object_type->typeCount() !== 1) {
            return null;
        }
        $type = $object_type->getTypeSet()[0];
        if (!$type->isObjectWithKnownFQSEN()) {
            return null;
        }
        $fqsen = FullyQualifiedClassName::fromType($type);
        if ($fqsen === $class->getFQSEN() || !$code_base->hasClassWithFQSEN($fqsen)) {
            return null;
        }
        $called = $code_base->getClassByFQSEN($fqsen);
        $cache = [];
        return $this->isModel($code_base, $called) && self::extendsClass($code_base, $called, $class, $cache) ? $called : null;
    }

    /**
     * Returns the method that handles the call of $method_name on a model whose query builder is $builder_type,
     * as Model::__call() and Builder::__call() do.
     */
    private function getBuilderMethod(CodeBase $code_base, Clazz $model, Type $builder_type, string $method_name, bool $is_static): ?Method
    {
        $builder = $code_base->getClassByFQSEN(FullyQualifiedClassName::fromType($builder_type));
        // 1. A method of the builder
        $builder_method = self::getRealMethod($code_base, $builder, $method_name);
        if ($builder_method) {
            if (!$builder_method->isPublic()) {
                return null;
            }
            return self::makeForwardedMethod($code_base, $builder_method, $builder_type->asPHPDocUnionType(), $method_name, $is_static);
        }
        if (!self::isFrameworkMethod($code_base, $builder, '__call')) {
            // A builder of the application that handles the other calls itself
            return null;
        }
        // 2. A local scope of the model (Builder::__call() checks for them before it forwards the call to the base query builder)
        $scope = $this->getScope($code_base, $model, $method_name);
        if ($scope) {
            return $this->makeScopeMethod($code_base, $scope, $builder_type, $is_static);
        }
        if (self::overridesBaseQueryBuilder($code_base, $model)) {
            // The base query builder is another class (newBaseQueryBuilder()): its methods are not known here
            return null;
        }
        return $this->getQueryBuilderMethod($code_base, $builder, $builder_type, $method_name, $is_static);
    }

    private static function overridesBaseQueryBuilder(CodeBase $code_base, Clazz $model): bool
    {
        return self::getRealMethod($code_base, $model, 'newBaseQueryBuilder') !== null && !self::isFrameworkMethod($code_base, $model, 'newBaseQueryBuilder');
    }

    /**
     * Returns the method of the base query builder that Builder::__call() forwards the call of $method_name to, with the type of its result:
     * the result of the base query builder for a method of `$passthru`, else the Eloquent builder itself.
     */
    private function getQueryBuilderMethod(CodeBase $code_base, Clazz $builder, Type $builder_type, string $method_name, bool $is_static): ?Method
    {
        if (\strcasecmp($method_name, 'macro') === 0) {
            // Builder::__call() registers a local macro
            return null;
        }
        $query_builder = $this->query_builder_class;
        if (!$query_builder) {
            return null;
        }
        $passthru = $this->getPassthru($code_base, $builder);
        if ($passthru === null) {
            return null;
        }
        $query_method = self::getRealMethod($code_base, $query_builder, $method_name);
        if ($query_method) {
            if (!$query_method->isPublic()) {
                return null;
            }
            if (isset($passthru[\strtolower($method_name)])) {
                return self::makeForwardedMethod($code_base, $query_method, $query_builder->getFQSEN()->asType()->asPHPDocUnionType(), $method_name, $is_static);
            }
            return self::makeMethodReturning($query_method, $query_method->getParameterList(), $query_method->getRealParameterList(), $builder_type->asPHPDocUnionType(), $is_static);
        }
        if (\str_starts_with($method_name, 'where') && \strlen($method_name) > 5 && !isset($passthru[\strtolower($method_name)])) {
            // A dynamic where (`whereEmail($email)`): Query\Builder::__call() calls dynamicWhere()
            $parameter = new VariadicParameter($query_builder->getInternalContext(), 'parameters', UnionType::empty(), 0);
            return self::makeMethodReturning(null, [$parameter], [$parameter], $builder_type->asPHPDocUnionType(), $is_static, $query_builder, $method_name);
        }
        return null;
    }

    /**
     * Returns the method of a builder that is called on an object of $object_type ($class) that does not have $method_name:
     * a local scope of the builder's model, or a dynamic where.
     */
    private function getMethodOfBuilderObject(CodeBase $code_base, Clazz $class, UnionType $object_type, string $method_name, bool $only_scope): ?Method
    {
        $class_fqsen = $class->getFQSEN();
        $builder_type = null;
        $model = null;
        foreach ($object_type->getTypeSet() as $type) {
            if (!$type->isObjectWithKnownFQSEN() || FullyQualifiedClassName::fromType($type) !== $class_fqsen) {
                continue;
            }
            $type_model = $this->getModelOfBuilderType($code_base, $type);
            if (!$type_model || ($model && $model !== $type_model) || ($builder_type && $builder_type !== $type)) {
                // Several builders of different models: the scopes may differ
                return null;
            }
            $model = $type_model;
            $builder_type = $type;
        }
        if (!$model || !$builder_type) {
            return null;
        }
        $scope = $this->getScope($code_base, $model, $method_name);
        if ($scope) {
            return $this->makeScopeMethod($code_base, $scope, $builder_type, false);
        }
        if ($only_scope || self::overridesBaseQueryBuilder($code_base, $model)) {
            return null;
        }
        if (\strcasecmp($method_name, 'macro') === 0 || !$this->query_builder_class || $this->getPassthru($code_base, $class) === null) {
            return null;
        }
        if (\str_starts_with($method_name, 'where') && \strlen($method_name) > 5) {
            $parameter = new VariadicParameter($this->query_builder_class->getInternalContext(), 'parameters', UnionType::empty(), 0);
            return self::makeMethodReturning(null, [$parameter], [$parameter], $builder_type->asPHPDocUnionType(), false, $this->query_builder_class, $method_name);
        }
        return null;
    }

    /**
     * Returns the model class of a builder type (`Builder<User>`, or a builder class that extends `Builder<User>`), or null if not known.
     */
    private function getModelOfBuilderType(CodeBase $code_base, Type $type): ?Clazz
    {
        $model_type = null;
        for ($depth = 0; $depth < 10 && !$model_type; $depth++) {
            $fqsen = FullyQualifiedClassName::fromType($type);
            if (!$code_base->hasClassWithFQSEN($fqsen)) {
                return null;
            }
            $class = $code_base->getClassByFQSEN($fqsen);
            if ($class === $this->builder_class) {
                $model_type = $type->getTemplateParameterTypeMap($code_base)[$this->builder_template_name] ?? null;
                break;
            }
            $parent = $class->getParentTypeOption();
            if (!$parent->isDefined()) {
                return null;
            }
            if ($class->getTemplateTypeMap()) {
                // A generic builder class of the application: its parent declaration (`(at)extends Builder<TModel>` or `Builder<User>`)
                // with this type's template arguments, which may or may not be the model (`CustomBuilder<TExtra>` of `Builder<User>`)
                $parent_types = $parent->get()->withTemplateParameterTypeMap($type->getTemplateParameterTypeMap($code_base))->getTypeSet();
                if (\count($parent_types) !== 1) {
                    return null;
                }
                $type = \reset($parent_types);
            } else {
                $type = $parent->get();
            }
        }
        if (!$model_type || $model_type->typeCount() !== 1) {
            return null;
        }
        $model_type_single = $model_type->getTypeSet()[0];
        if (!$model_type_single->isObjectWithKnownFQSEN() || $model_type_single->hasTemplateTypeRecursive()) {
            return null;
        }
        $model_fqsen = FullyQualifiedClassName::fromType($model_type_single);
        if (!$code_base->hasClassWithFQSEN($model_fqsen)) {
            return null;
        }
        $model = $code_base->getClassByFQSEN($model_fqsen);
        return $this->isModel($code_base, $model) ? $model : null;
    }

    /**
     * Returns the method $method_name of $class if it is a real method (not a copy for (at)mixin), else null.
     */
    /**
     * Returns true if the method $method_name of $class is declared by a class or trait of Eloquent (`Illuminate\Database\Eloquent\...`),
     * not overridden by the application or a package.
     */
    private static function isFrameworkMethod(CodeBase $code_base, Clazz $class, string $method_name): bool
    {
        $method = self::getRealMethod($code_base, $class, $method_name);
        return $method !== null && \str_starts_with(\strtolower($method->getRealDefiningFQSEN()->__toString()), '\\illuminate\\database\\eloquent\\');
    }

    private static function getRealMethod(CodeBase $code_base, Clazz $class, string $method_name): ?Method
    {
        if (!$class->hasMethodWithName($code_base, $method_name, true)) {
            return null;
        }
        $method = $class->getMethodByName($code_base, $method_name);
        if ($method->getPhanFlags() & Flags::IS_FROM_MIXIN_OR_REQUIRE_ANNOTATION) {
            return null;
        }
        return $method;
    }

    private function isScopeWithAttribute(Method $method): bool
    {
        if (!$this->has_scope_attribute) {
            return false;
        }
        foreach ($method->getAttributeList() as $attribute) {
            if (\strcasecmp($attribute->getFQSEN()->__toString(), self::SCOPE_ATTRIBUTE) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the local scope $name of the model (`scopeName()`, or `name()` with the Scope attribute), as Model::hasNamedScope() finds it.
     */
    private function getScope(CodeBase $code_base, Clazz $model, string $name): ?Method
    {
        // Model::callNamedScope() calls the method with the Scope attribute if there is one, and scopeName() otherwise
        $scope = self::getRealMethod($code_base, $model, $name);
        if ($scope && (!$this->isScopeWithAttribute($scope) || $scope->isPrivate())) {
            $scope = null;
        }
        $scope ??= self::getRealMethod($code_base, $model, 'scope' . \ucfirst($name));
        if (!$scope || $scope->isPrivate() || $scope->isStatic() || !$scope->getParameterList()) {
            // Model::callNamedScope() can't call a private method of a subclass, and passes the builder as the first argument
            return null;
        }
        return $scope;
    }

    /**
     * Returns the method for a call of the local scope $scope on the builder $builder_type: its parameters without the first one (the builder),
     * returning the builder if the scope returns nothing or the builder it was given.
     */
    private function makeScopeMethod(CodeBase $code_base, Method $scope, Type $builder_type, bool $is_static): Method
    {
        $result_type = $this->getScopeResultType($code_base, $scope, $builder_type) ?? UnionType::empty();
        return self::makeMethodReturning(
            $scope,
            \array_slice($scope->getParameterList(), 1),
            \array_slice($scope->getRealParameterList(), 1),
            $result_type,
            $is_static,
            null,
            '',
            1
        );
    }

    /**
     * Builder::callScope() returns the result of the scope, or the builder if that is null.
     * Returns the type of a call of the scope on the builder $builder_type, or null if it is not known:
     * - the declared return type, or without one the type of each `return` (its builder parameter or calls on it, when the body does not
     *   change the parameter), with void and null as the builder, a builder of the same model or of an unspecified model as the builder,
     *   and a builder of another model as that builder (`(at)return Builder<Post>`); anything else is not known;
     * - the builder, for a scope without a `return` with a value.
     */
    private function getScopeResultType(CodeBase $code_base, Method $scope, Type $builder_type): ?UnionType
    {
        $key = $scope->getFQSEN()->__toString() . ' ' . $builder_type->__toString();
        if (\array_key_exists($key, $this->scope_result_cache)) {
            return $this->scope_result_cache[$key];
        }
        // A scope that calls itself, or scopes that call each other (`return $query->depth($n - 1);`), are not known:
        // the entry exists (as unknown) while the body is inspected, so that inspecting the call of the scope in its own body does not
        // inspect the body again.
        $this->scope_result_cache[$key] = null;
        return $this->scope_result_cache[$key] = $this->computeScopeResultType($code_base, $scope, $builder_type);
    }

    private function computeScopeResultType(CodeBase $code_base, Method $scope, Type $builder_type): ?UnionType
    {
        $receiver_model = $this->getModelOfBuilderType($code_base, $builder_type);
        $defining_scope = $scope;
        $real_fqsen = $scope->getRealDefiningFQSEN();
        if ($real_fqsen !== $scope->getFQSEN() && $code_base->hasMethodWithFQSEN($real_fqsen)) {
            $defining_scope = $code_base->getMethodByFQSEN($real_fqsen);
        }
        $node = $defining_scope->getNode();
        $stmts = $node?->children['stmts'] ?? null;
        $parameter = $defining_scope->getParameterList()[0] ?? null;
        $context = null;
        if ($stmts instanceof Node && $parameter) {
            $context = $defining_scope->getContext()->withScope(new BranchScope($defining_scope->getContext()->getScope()));
            $context = $context->withScopeVariable(new Variable($context, $parameter->getName(), $builder_type->asPHPDocUnionType(), 0));
        }
        $phpdoc_type = $scope->getPHPDocReturnType();
        $declared_type = $phpdoc_type && !$phpdoc_type->isEmpty() ? $phpdoc_type : $scope->getRealReturnType();
        if (!$declared_type->isEmpty() || !$scope->hasReturn()) {
            $result = $declared_type->isEmpty()
                ? $builder_type->asPHPDocUnionType()
                : $this->getScopeResultForReturnedType($code_base, $declared_type, $builder_type, $receiver_model, true);
            if ($result && $result->hasType($builder_type) && $context && $stmts instanceof Node && $parameter &&
                !self::usesBuilderParameterOnlyInWaysThatKeepItsModel($code_base, $context, $stmts, $parameter->getName(), $builder_type)) {
                // The builder that the scope was given is the result, but the body may change its model (`$query->setModel(new Post());`)
                return null;
            }
            return $result;
        }
        if (!($stmts instanceof Node) || !$parameter || !$context) {
            return null;
        }
        $returns = [];
        self::collectReturns($stmts, $returns);
        if (!$returns) {
            return null;
        }
        if ($parameter->isPassByReference() || self::mayChangeVariable($code_base, $defining_scope, $stmts, $parameter->getName())) {
            // `$query = $query->pluck('id'); return $query;` does not return the builder
            return null;
        }
        if (!self::usesBuilderParameterOnlyInWaysThatKeepItsModel($code_base, $context, $stmts, $parameter->getName(), $builder_type)) {
            // `$query->setModel(new Post()); return $query;`, or a call it is passed to, may change the model of the builder
            return null;
        }
        // Falling off the end returns null, for which Builder::callScope() returns the builder
        $result = ((new BlockExitStatusChecker($code_base, $context))->check($stmts) & BlockExitStatusChecker::STATUS_MAYBE_PROCEED)
            ? $builder_type->asPHPDocUnionType()
            : null;
        foreach ($returns as $expr) {
            // The parameter, or calls on it
            $base = $expr;
            while ($base instanceof Node && $base->kind === ast\AST_METHOD_CALL) {
                $base = $base->children['expr'];
            }
            if (!($base instanceof Node) || $base->kind !== ast\AST_VAR || $base->children['name'] !== $parameter->getName()) {
                return null;
            }
            try {
                $type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $expr, false);
            } catch (\Exception) {
                return null;
            }
            $type_result = $type->isEmpty() ? null : $this->getScopeResultForReturnedType($code_base, $type, $builder_type, $receiver_model, false);
            if (!$type_result) {
                return null;
            }
            $result = $result instanceof UnionType ? $result->withUnionType($type_result) : $type_result;
        }
        return $result;
    }

    /**
     * Returns the result of a call of a scope that returns $union_type (declared, or of a `return`) on the builder $builder_type of
     * the model $receiver_model, or null if it is not known: see getScopeResultType()
     */
    private function getScopeResultForReturnedType(CodeBase $code_base, UnionType $union_type, Type $builder_type, ?Clazz $receiver_model, bool $allow_contract): ?UnionType
    {
        $result = UnionType::empty();
        foreach ($union_type->getTypeSet() as $type) {
            if ($type instanceof VoidType || $type instanceof NullType) {
                // (Builder::callScope() returns the builder for null)
                $result = $result->withType($builder_type);
                continue;
            }
            if (!$type->isObjectWithKnownFQSEN()) {
                return null;
            }
            $fqsen = FullyQualifiedClassName::fromType($type);
            if ($allow_contract && \strcasecmp($fqsen->__toString(), self::BUILDER_CONTRACT) === 0) {
                $result = $result->withType($builder_type);
                continue;
            }
            if (!$code_base->hasClassWithFQSEN($fqsen) || !$this->isBuilder($code_base, $code_base->getClassByFQSEN($fqsen))) {
                return null;
            }
            if ($type->isNullable()) {
                // (`?Builder<Post>`: null is the builder)
                $result = $result->withType($builder_type);
            }
            $model = $this->getModelOfBuilderType($code_base, $type->withIsNullable(false));
            // Is the class of the returned builder the class of the receiver's builder, or one of its parent classes?
            $receiver_class_fqsen = FullyQualifiedClassName::fromType($builder_type);
            $cache = [];
            $is_receiver_class_or_ancestor = $code_base->hasClassWithFQSEN($receiver_class_fqsen) &&
                self::extendsClass($code_base, $code_base->getClassByFQSEN($receiver_class_fqsen), $code_base->getClassByFQSEN($fqsen), $cache);
            if ($is_receiver_class_or_ancestor && ($model === null || $model === $receiver_model)) {
                // The builder it was given, typed as such or more loosely (`(at)return Builder` for a UserBuilder)
                $result = $result->withType($builder_type);
                continue;
            }
            if ($model === null) {
                // Another builder class, whose model is not known (no template arguments, and its parent's TModel is not bound)
                return null;
            }
            // A builder of another model (`return Post::query();` with `(at)return Builder<Post>`), or another builder class of the
            // same model (`(at)return UserBuilder` for a scope called on a `Builder<User>`): Builder::callScope() returns it
            $result = $result->withType($type->withIsNullable(false));
        }
        return $result->isEmpty() ? null : $result;
    }

    /**
     * Returns true if the statements of a scope only use its builder parameter $name in ways that do not change the model of the builder,
     * as far as the declarations tell: in calls on it (also in chains) that are each declared to return that same builder
     * (`$query->where(...)`: `$this`, `static`, or the same class with the same template arguments), and as (the start of) a returned expression,
     * whose type is checked separately. Any other use (`$query->setModel(new Post());`, `$query->count();`, passing it to a function or
     * a method, `$other = $query`, a closure that uses it, a property of it) may change its model, or is not known not to.
     */
    private static function usesBuilderParameterOnlyInWaysThatKeepItsModel(CodeBase $code_base, Context $context, Node $node, string $name, Type $builder_type): bool
    {
        foreach ($node->children as $child) {
            if (!($child instanceof Node)) {
                continue;
            }
            switch ($child->kind) {
                case ast\AST_FUNC_DECL:
                case ast\AST_CLASS:
                    continue 2;
                case ast\AST_CLOSURE:
                    foreach ($child->children['uses']->children ?? [] as $use) {
                        if ($use instanceof Node && $use->children['name'] === $name) {
                            return false;
                        }
                    }
                    continue 2;
                case ast\AST_ARROW_FUNC:
                    // (An arrow function captures the variables it uses)
                    if (self::containsVariable($child, $name)) {
                        return false;
                    }
                    continue 2;
                case ast\AST_RETURN:
                    $expr = $child->children['expr'];
                    $base = $expr;
                    while ($base instanceof Node && $base->kind === ast\AST_METHOD_CALL) {
                        $base = $base->children['expr'];
                    }
                    if (self::isVariable($base, $name)) {
                        // The type of the returned expression is checked by computeScopeResultType(); check the arguments of the calls
                        for ($call = $expr; $call instanceof Node && $call->kind === ast\AST_METHOD_CALL; $call = $call->children['expr']) {
                            $args = $call->children['args'];
                            if ($args instanceof Node && !self::usesBuilderParameterOnlyInWaysThatKeepItsModel($code_base, $context, $args, $name, $builder_type)) {
                                return false;
                            }
                        }
                        continue 2;
                    }
                    break;
                case ast\AST_METHOD_CALL:
                case ast\AST_NULLSAFE_METHOD_CALL:
                    $base = $child;
                    $calls = [];
                    while ($base instanceof Node && ($base->kind === ast\AST_METHOD_CALL || $base->kind === ast\AST_NULLSAFE_METHOD_CALL)) {
                        $calls[] = $base;
                        $base = $base->children['expr'];
                    }
                    if (self::isVariable($base, $name)) {
                        foreach ($calls as $call) {
                            try {
                                $call_type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $call, false);
                            } catch (\Exception) {
                                return false;
                            }
                            if ($call_type->typeCount() !== 1 || $call_type->getTypeSet()[0]->__toString() !== $builder_type->__toString()) {
                                return false;
                            }
                            $args = $call->children['args'];
                            if ($args instanceof Node && !self::usesBuilderParameterOnlyInWaysThatKeepItsModel($code_base, $context, $args, $name, $builder_type)) {
                                return false;
                            }
                        }
                        continue 2;
                    }
                    break;
                case ast\AST_VAR:
                    if (!\is_string($child->children['name']) || $child->children['name'] === $name) {
                        return false;
                    }
                    continue 2;
            }
            if (!self::usesBuilderParameterOnlyInWaysThatKeepItsModel($code_base, $context, $child, $name, $builder_type)) {
                return false;
            }
        }
        return true;
    }

    private static function containsVariable(Node $node, string $name): bool
    {
        if ($node->kind === ast\AST_VAR) {
            return !\is_string($node->children['name']) || $node->children['name'] === $name;
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node && self::containsVariable($child, $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if the statements of $method may change the variable $name: an assignment to it (also in a list, with an operator,
     * or by reference), `++`/`--`, `unset()`, `global`, `static`, a `foreach` that writes it, a reference to it (`&$name`, a closure's
     * `use (&$name)`), a variable variable, `extract()`/`parse_str()`, or a call that it is passed to whose parameter is (or may be)
     * by reference. (Closures, arrow functions, functions and classes in the body are other scopes, except for `use (&$name)`.)
     */
    private static function mayChangeVariable(CodeBase $code_base, Method $method, Node $node, string $name): bool
    {
        foreach ($node->children as $child) {
            if (!($child instanceof Node)) {
                continue;
            }
            switch ($child->kind) {
                case ast\AST_FUNC_DECL:
                case ast\AST_CLASS:
                case ast\AST_ARROW_FUNC:
                    continue 2;
                case ast\AST_CLOSURE:
                    foreach ($child->children['uses']->children ?? [] as $use) {
                        if ($use instanceof Node && $use->children['name'] === $name && ($use->flags & ast\flags\CLOSURE_USE_REF)) {
                            return true;
                        }
                    }
                    continue 2;
                case ast\AST_VAR:
                    if (!\is_string($child->children['name'])) {
                        // $$name
                        return true;
                    }
                    continue 2;
                case ast\AST_ASSIGN:
                case ast\AST_ASSIGN_OP:
                    if (self::writesVariable($child->children['var'], $name)) {
                        return true;
                    }
                    break;
                case ast\AST_ASSIGN_REF:
                    if (self::writesVariable($child->children['var'], $name) || self::isVariable($child->children['expr'], $name)) {
                        return true;
                    }
                    break;
                case ast\AST_PRE_INC:
                case ast\AST_PRE_DEC:
                case ast\AST_POST_INC:
                case ast\AST_POST_DEC:
                case ast\AST_UNSET:
                case ast\AST_GLOBAL:
                case ast\AST_STATIC:
                    if (self::writesVariable($child->children['var'], $name)) {
                        return true;
                    }
                    break;
                case ast\AST_FOREACH:
                    if (self::writesVariable($child->children['value'], $name) || self::writesVariable($child->children['key'], $name)) {
                        return true;
                    }
                    break;
                case ast\AST_CALL:
                case ast\AST_METHOD_CALL:
                case ast\AST_NULLSAFE_METHOD_CALL:
                case ast\AST_STATIC_CALL:
                case ast\AST_NEW:
                    if (self::passesVariableByReference($code_base, $method, $child, $name)) {
                        return true;
                    }
                    break;
            }
            if (self::mayChangeVariable($code_base, $method, $child, $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param Node|string|int|float|null $node
     */
    private static function isVariable(Node|string|int|float|null $node, string $name): bool
    {
        return $node instanceof Node && $node->kind === ast\AST_VAR && $node->children['name'] === $name;
    }

    /**
     * Returns true if $node, the target of a write, is the variable $name or contains it (in a list `[$name] = ...`)
     *
     * @param Node|string|int|float|null $node
     */
    private static function writesVariable(Node|string|int|float|null $node, string $name): bool
    {
        if (!($node instanceof Node)) {
            return false;
        }
        if ($node->kind === ast\AST_VAR) {
            return !\is_string($node->children['name']) || $node->children['name'] === $name;
        }
        if ($node->kind === ast\AST_ARRAY || $node->kind === ast\AST_ARRAY_ELEM || $node->kind === ast\AST_REF) {
            foreach ($node->children as $child) {
                if ($child instanceof Node && self::writesVariable($child, $name)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Returns true if the call $call passes the variable $name as an argument to a parameter that is by reference,
     * or to a callee that is not known.
     */
    private static function passesVariableByReference(CodeBase $code_base, Method $method, Node $call, string $name): bool
    {
        $args = $call->children['args'] ?? null;
        if (!($args instanceof Node) || $args->kind !== ast\AST_ARG_LIST) {
            return false;
        }
        $positions = [];
        foreach ($args->children as $i => $arg) {
            if ($arg instanceof Node && $arg->kind === ast\AST_NAMED_ARG && self::isVariable($arg->children['expr'], $name)) {
                return true;
            }
            if ($arg instanceof Node && $arg->kind === ast\AST_UNPACK) {
                continue;
            }
            if (self::isVariable($arg, $name)) {
                $positions[] = $i;
            }
        }
        if ($call->kind === ast\AST_CALL) {
            $function_name = $call->children['expr']->children['name'] ?? null;
            if (\is_string($function_name) && \in_array(\strtolower(\ltrim($function_name, '\\')), ['extract', 'parse_str', 'compact'], true)) {
                return true;
            }
        }
        if (!$positions) {
            return false;
        }
        $callee = self::findCallee($code_base, $method, $call);
        if (!$callee) {
            return true;
        }
        $parameters = $callee->getParameterList();
        foreach ($positions as $i) {
            $parameter = $parameters[$i] ?? null;
            if ($parameter === null && $parameters) {
                // An argument after the last parameter: only a variadic parameter takes it
                $last = $parameters[\count($parameters) - 1];
                $parameter = $last->isVariadic() ? $last : null;
            }
            if ($parameter && $parameter->isPassByReference()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the function or method called by $call in the body of $method, if it is simple to find: a function by name,
     * or a method of the class of $method called on `$this`, `self`, `static` or `parent`, or of a named class.
     */
    private static function findCallee(CodeBase $code_base, Method $method, Node $call): ?FunctionInterface
    {
        try {
            $context = $method->getContext();
            switch ($call->kind) {
                case ast\AST_CALL:
                    $expr = $call->children['expr'];
                    if (!($expr instanceof Node) || $expr->kind !== ast\AST_NAME) {
                        return null;
                    }
                    $name = (string)$expr->children['name'];
                    $fqsen = \Phan\Language\FQSEN\FullyQualifiedFunctionName::fromStringInContext($name, $context);
                    if (!$code_base->hasFunctionWithFQSEN($fqsen) && !($expr->flags & ast\flags\NAME_FQ)) {
                        $fqsen = \Phan\Language\FQSEN\FullyQualifiedFunctionName::fromFullyQualifiedString('\\' . $name);
                    }
                    return $code_base->hasFunctionWithFQSEN($fqsen) ? $code_base->getFunctionByFQSEN($fqsen) : null;
                case ast\AST_METHOD_CALL:
                case ast\AST_NULLSAFE_METHOD_CALL:
                    if (!self::isVariable($call->children['expr'], 'this')) {
                        return null;
                    }
                    $class_fqsen = $method->getClassFQSEN();
                    break;
                case ast\AST_STATIC_CALL:
                    $class_node = $call->children['class'];
                    if (!($class_node instanceof Node) || $class_node->kind !== ast\AST_NAME) {
                        return null;
                    }
                    $class_name = (string)$class_node->children['name'];
                    $lower = \strtolower($class_name);
                    if ($lower === 'self' || $lower === 'static') {
                        $class_fqsen = $method->getClassFQSEN();
                    } elseif ($lower === 'parent') {
                        $class = $code_base->getClassByFQSEN($method->getClassFQSEN());
                        if (!$class->hasParentType()) {
                            return null;
                        }
                        $class_fqsen = $class->getParentClassFQSEN();
                    } else {
                        $class_fqsen = FullyQualifiedClassName::fromStringInContext($class_name, $context);
                    }
                    break;
                default:
                    return null;
            }
            $method_name = $call->children['method'];
            if (!\is_string($method_name) || !$code_base->hasClassWithFQSEN($class_fqsen)) {
                return null;
            }
            $class = $code_base->getClassByFQSEN($class_fqsen);
            return $class->hasMethodWithName($code_base, $method_name, true) ? $class->getMethodByName($code_base, $method_name) : null;
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Collects the expressions of the `return` statements of a function body (not of the closures and classes in it).
     * @param list<Node|string|int|float|null> $returns
     */
    private static function collectReturns(Node $node, array &$returns): void
    {
        foreach ($node->children as $child) {
            if (!($child instanceof Node)) {
                continue;
            }
            switch ($child->kind) {
                case ast\AST_CLOSURE:
                case ast\AST_ARROW_FUNC:
                case ast\AST_FUNC_DECL:
                case ast\AST_CLASS:
                    continue 2;
                case ast\AST_RETURN:
                    $returns[] = $child->children['expr'];
                    continue 2;
            }
            self::collectReturns($child, $returns);
        }
    }

    /**
     * Returns a method for a call that PHP sends to a magic method, with the parameters of $target (with the template types of the
     * class of $target that $receiver_type has substituted), whose result is the result of calling $method_name on $receiver_type.
     */
    private static function makeForwardedMethod(CodeBase $code_base, Method $target, UnionType $receiver_type, string $method_name, bool $is_static): Method
    {
        $resolved = $target->hasTemplateType() ? $target->resolveTemplateType($code_base, $receiver_type) : $target;
        $method = self::newMethod($resolved, $resolved->getParameterList(), $resolved->getRealParameterList(), $is_static);
        $method->setDependentReturnTypeClosure(
            /**
             * @param list<Node|string|int|float> $args
             */
            static function (CodeBase $code_base, Context $context, FunctionInterface $unused_method, array $args) use ($resolved, $receiver_type, $method_name): UnionType {
                if (!self::isConditionalReturnTypeDecided($code_base, $context, $resolved, $args)) {
                    return UnionType::empty();
                }
                $type = self::typeOfMethodCall($code_base, $context, $receiver_type, $method_name, $args);
                if ($type->hasTemplateTypeRecursive()) {
                    return UnionType::empty();
                }
                return $type;
            }
        );
        return $method;
    }

    /**
     * Returns false if $method has a conditional return type (`(at)return ($id is array ? Collection<int, TModel> : ?TModel)`)
     * that the types of the arguments do not decide (Phan then takes the union of the branches, which is not one of the results
     * that the framework declares, e.g. for `find($id)` with an `$id` of an unknown type, or of the type `array|string|null`).
     * @param list<Node|string|int|float> $args
     */
    private static function isConditionalReturnTypeDecided(CodeBase $code_base, Context $context, Method $method, array $args): bool
    {
        $conditional = $method->getConditionalReturnType();
        for ($depth = 0; $conditional && $depth < 10; $depth++) {
            $index = $method->getParamIndexForName($conditional->getParamName());
            if ($index === null) {
                return false;
            }
            $arg = $args[$index] ?? null;
            if ($arg === null) {
                // An omitted argument has the default value
                $parameter = $method->getParameterList()[$index] ?? null;
                if (!$parameter || !$parameter->isOptional() || $parameter->isVariadic()) {
                    return false;
                }
                $arg_type = $parameter->getDefaultValueType();
            } elseif ($arg instanceof Node && $arg->kind === ast\AST_UNPACK) {
                return false;
            } else {
                $arg_type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $arg, false);
            }
            $branch = $conditional->getBranchDecidedFor($code_base, $arg_type);
            if ($branch === null) {
                return false;
            }
            $conditional = $branch instanceof ConditionalReturnType ? $branch : null;
        }
        return $conditional === null;
    }

    /**
     * Returns a method with the given parameters whose result is $result_type.
     *
     * @param ?Method $source the method that handles the call (for its name, location and deprecation), or null for a method that is not declared
     * @param list<Parameter> $parameters
     * @param list<Parameter> $real_parameters
     */
    private static function makeMethodReturning(
        ?Method $source,
        array $parameters,
        array $real_parameters,
        UnionType $result_type,
        bool $is_static,
        ?Clazz $class = null,
        string $method_name = '',
        int $skipped_parameter_count = 0
    ): Method {
        if ($source) {
            $method = self::newMethod($source, $parameters, $real_parameters, $is_static, $skipped_parameter_count);
        } else {
            if (!$class) {
                throw new \InvalidArgumentException('expected a class for a method that is not declared');
            }
            $method = new Method(
                $class->getInternalContext(),
                $method_name,
                UnionType::empty(),
                ast\flags\MODIFIER_PUBLIC | ($is_static ? ast\flags\MODIFIER_STATIC : 0),
                \Phan\Language\FQSEN\FullyQualifiedMethodName::make($class->getFQSEN(), $method_name),
                self::byValue($parameters)
            );
            $method->setRealParameterList(self::byValue($real_parameters));
            self::setParameterCounts($method, $parameters);
        }
        $method->setDependentReturnTypeClosure(
            /**
             * @param list<Node|string|int|float> $unused_args
             */
            static function (CodeBase $unused_code_base, Context $unused_context, FunctionInterface $unused_method, array $unused_args) use ($result_type): UnionType {
                return $result_type;
            }
        );
        return $method;
    }

    /**
     * @param list<Parameter> $parameters
     * @param list<Parameter> $real_parameters
     * @param int $skipped_parameter_count the number of parameters of $source that are not in $parameters (1 for the builder of a scope)
     */
    private static function newMethod(Method $source, array $parameters, array $real_parameters, bool $is_static, int $skipped_parameter_count = 0): Method
    {
        $method = new Method(
            $source->getContext(),
            $source->getName(),
            UnionType::empty(),
            ast\flags\MODIFIER_PUBLIC | ($is_static ? ast\flags\MODIFIER_STATIC : 0),
            $source->getFQSEN(),
            self::byValue($parameters)
        );
        $method->setRealParameterList(self::byValue($real_parameters));
        // The counts of the source, which also allow more arguments for a method that uses func_get_args()
        $required = $source->getNumberOfRequiredParameters();
        $optional = $source->getNumberOfOptionalParameters();
        for ($i = 0; $i < $skipped_parameter_count; $i++) {
            if ($required > 0) {
                $required--;
            } elseif ($optional > 0 && $optional !== FunctionInterface::INFINITE_PARAMETERS) {
                $optional--;
            }
        }
        $method->setNumberOfRequiredParameters($required);
        $method->setNumberOfOptionalParameters($optional);
        $method->setIsDeprecated($source->isDeprecated());
        return $method;
    }

    /**
     * Returns copies of the parameters that take their arguments by value: `__call()` and `__callStatic()` get the arguments of the call
     * in an array, so a reference parameter of the method that handles the call (`scopeX($query, &$value)`) gets a copy.
     *
     * @param list<Parameter> $parameters
     * @return list<Parameter>
     */
    private static function byValue(array $parameters): array
    {
        return \array_map(static function (Parameter $parameter): Parameter {
            $copy = clone($parameter);
            $copy->setFlags($copy->getFlags() & ~ast\flags\PARAM_REF);
            return $copy;
        }, $parameters);
    }

    /**
     * @param list<Parameter> $parameters
     */
    private static function setParameterCounts(Method $method, array $parameters): void
    {
        $required = 0;
        $is_variadic = false;
        foreach ($parameters as $i => $parameter) {
            if ($parameter->isVariadic()) {
                $is_variadic = true;
            } elseif (!$parameter->isOptional()) {
                $required = $i + 1;
            }
        }
        $method->setNumberOfRequiredParameters($required);
        $method->setNumberOfOptionalParameters($is_variadic ? FunctionInterface::INFINITE_PARAMETERS : \count($parameters) - $required);
    }

    /**
     * Returns the type that Phan infers for `$receiver->$method_name(...$args)`, where $receiver has the type $receiver_type.
     *
     * @param list<Node|string|int|float>|array<int,Node|string|int|float> $args the arguments, in the order of the parameters
     */
    public static function typeOfMethodCall(CodeBase $code_base, Context $context, UnionType $receiver_type, string $method_name, array $args): UnionType
    {
        if (!\array_is_list($args)) {
            // A named argument after an omitted one: they can't be passed by position
            return UnionType::empty();
        }
        $lineno = $context->getLineNumberStart();
        $context = $context->withScope(new BranchScope($context->getScope()));
        $context = $context->withScopeVariable(new Variable($context, self::RECEIVER_VARIABLE, $receiver_type, 0));
        $call = new Node(ast\AST_METHOD_CALL, 0, [
            'expr' => new Node(ast\AST_VAR, 0, ['name' => self::RECEIVER_VARIABLE], $lineno),
            'method' => $method_name,
            'args' => new Node(ast\AST_ARG_LIST, 0, $args, $lineno),
        ], $lineno);
        try {
            return UnionTypeVisitor::unionTypeFromNode($code_base, $context, $call, false);
        } catch (\Exception) {
            return UnionType::empty();
        }
    }

    /**
     * Returns the type of the query builder of a model (`Builder<User>`, or a builder class of the application), or null if it is not known.
     */
    private function getBuilderType(CodeBase $code_base, Clazz $model): ?Type
    {
        $key = $model->getFQSEN()->__toString();
        if (\array_key_exists($key, $this->builder_type_cache)) {
            return $this->builder_type_cache[$key];
        }
        $this->builder_type_cache[$key] = null;
        $type = $this->computeBuilderType($code_base, $model);
        if (!$type) {
            self::debug("the query builder of $key is not known");
        }
        return $this->builder_type_cache[$key] = $type;
    }

    private function computeBuilderType(CodeBase $code_base, Clazz $model): ?Type
    {
        $model_type = $model->getFQSEN()->asType();
        // A model that overrides newQuery() or newEloquentBuilder() returns what it declares
        foreach (['newQuery', 'newEloquentBuilder'] as $method_name) {
            $method = self::getRealMethod($code_base, $model, $method_name);
            if (!$method) {
                return null;
            }
            if ($method->getRealDefiningFQSEN()->getFullyQualifiedClassName() === $this->model_class->getFQSEN()) {
                continue;
            }
            $phpdoc_type = $method->getPHPDocReturnType();
            $declared_type = $phpdoc_type && !$phpdoc_type->isEmpty() ? $phpdoc_type : $method->getRealReturnType();
            return $this->getBuilderTypeFromDeclaration($code_base, $declared_type->withStaticResolvedTo($model_type), $model_type);
        }
        // The UseEloquentBuilder attribute of the model's class (Laravel 13 also looks at the parent classes and traits, Laravel 12 does not)
        $attribute_type = $this->getBuilderTypeFromAttribute($code_base, $model, $model_type);
        if ($attribute_type !== false) {
            return $attribute_type;
        }
        // A static $builder property that overrides the one of Model
        if ($this->model_class->hasPropertyWithName($code_base, 'builder') && $model->hasPropertyWithName($code_base, 'builder')) {
            $property = $model->getPropertyByName($code_base, 'builder');
            $defining_class_fqsen = $property->getRealDefiningFQSEN()->getFullyQualifiedClassName();
            if ($defining_class_fqsen !== $this->model_class->getFQSEN()) {
                // (Phan does not keep the value of a default `Foo::class`: it is read from the file that declares the property)
                $value = self::readPropertyDefault($defining_class_fqsen, $property->getFileRef()->getFile(), 'builder');
                $class_type = \is_string($value) ? self::classTypeFromName($code_base, $value) : null;
                return $class_type ? $this->getBuilderTypeFromDeclaration($code_base, $class_type->asPHPDocUnionType(), $model_type) : null;
            }
        }
        return Type::fromType($this->builder_class->getFQSEN()->asType(), [$model_type->asPHPDocUnionType()]);
    }

    private static function classTypeFromName(CodeBase $code_base, string $name): ?Type
    {
        try {
            $fqsen = FullyQualifiedClassName::fromFullyQualifiedString($name);
        } catch (\Exception) {
            return null;
        }
        if (!$code_base->hasClassWithFQSEN($fqsen)) {
            return null;
        }
        return $code_base->getClassByFQSENWithoutHydrating($fqsen)->getFQSEN()->asType();
    }

    /**
     * @return Type|null|false the builder of the UseEloquentBuilder attribute, null if it is not known, false if there is no attribute
     */
    private function getBuilderTypeFromAttribute(CodeBase $code_base, Clazz $model, Type $model_type): Type|null|false
    {
        $has_attribute_class = self::getClass($code_base, self::USE_ELOQUENT_BUILDER_ATTRIBUTE) !== null;
        $classes = [$model];
        // The parent classes below Model, and the traits of all of them
        $current = $model;
        for ($depth = 0; $depth < 50 && $current->hasParentType(); $depth++) {
            $parent_fqsen = $current->getParentClassFQSEN();
            if ($parent_fqsen === $this->model_class->getFQSEN() || !$code_base->hasClassWithFQSEN($parent_fqsen)) {
                break;
            }
            $current = $code_base->getClassByFQSENWithoutHydrating($parent_fqsen);
            $classes[] = $current;
        }
        foreach ($classes as $i => $class) {
            $class_list = [$class];
            foreach ($class->getTraitFQSENList() as $trait_fqsen) {
                if ($code_base->hasClassWithFQSEN($trait_fqsen)) {
                    $class_list[] = $code_base->getClassByFQSENWithoutHydrating($trait_fqsen);
                }
            }
            foreach ($class_list as $j => $attribute_holder) {
                foreach ($attribute_holder->getAttributeList() as $attribute) {
                    if (\strcasecmp($attribute->getFQSEN()->__toString(), self::USE_ELOQUENT_BUILDER_ATTRIBUTE) !== 0) {
                        continue;
                    }
                    if (!$has_attribute_class || $i !== 0 || $j !== 0) {
                        // On a parent class or a trait: it depends on the version of the framework
                        return null;
                    }
                    $arg = $attribute->getArgs()?->children[0] ?? null;
                    if ($arg instanceof Node && $arg->kind === ast\AST_NAMED_ARG) {
                        $arg = $arg->children['expr'];
                    }
                    if (!($arg instanceof Node) || $arg->kind !== ast\AST_CLASS_NAME) {
                        return null;
                    }
                    try {
                        $class_type = UnionTypeVisitor::unionTypeFromClassNode($code_base, $model->getInternalContext(), $arg->children['class']);
                    } catch (\Exception) {
                        return null;
                    }
                    return $this->getBuilderTypeFromDeclaration($code_base, $class_type, $model_type);
                }
            }
        }
        return false;
    }

    /**
     * Returns the builder type of a model from a declared type: a single builder class (with the model as its template argument
     * if it is generic and the declaration has no template arguments), or null.
     */
    private function getBuilderTypeFromDeclaration(CodeBase $code_base, UnionType $declared_type, Type $model_type): ?Type
    {
        if ($declared_type->typeCount() !== 1) {
            return null;
        }
        $type = $declared_type->getTypeSet()[0];
        if (!$type->isObjectWithKnownFQSEN() || $type->isNullable() || $type->hasTemplateTypeRecursive()) {
            return null;
        }
        $fqsen = FullyQualifiedClassName::fromType($type);
        if (!$code_base->hasClassWithFQSEN($fqsen)) {
            return null;
        }
        $class = $code_base->getClassByFQSEN($fqsen);
        if (!$this->isBuilder($code_base, $class)) {
            return null;
        }
        $template_count = \count($class->getTemplateTypeMap());
        if ($type->hasTemplateParameterTypes()) {
            return \count($type->getTemplateParameterTypeList()) === $template_count ? $type : null;
        }
        if ($template_count === 0) {
            return $type;
        }
        if ($template_count !== 1) {
            return null;
        }
        return Type::fromType($type, [$model_type->asPHPDocUnionType()]);
    }

    /**
     * Returns the lowercase names of the methods that Builder::__call() passes through to the base query builder
     * (the default value of `$passthru`, read from the file that declares it), or null if it can't be read.
     *
     * @return ?array<string,true>
     */
    private function getPassthru(CodeBase $code_base, Clazz $builder): ?array
    {
        $key = $builder->getFQSEN()->__toString();
        if (\array_key_exists($key, $this->passthru_cache)) {
            return $this->passthru_cache[$key];
        }
        $result = null;
        if ($builder->hasPropertyWithName($code_base, 'passthru')) {
            $property = $builder->getPropertyByName($code_base, 'passthru');
            $value = self::readPropertyDefault($property->getRealDefiningFQSEN()->getFullyQualifiedClassName(), $property->getFileRef()->getFile(), 'passthru');
            if (\is_array($value)) {
                $result = [];
                foreach ($value as $name) {
                    if (!\is_string($name)) {
                        $result = null;
                        break;
                    }
                    $result[\strtolower($name)] = true;
                }
            }
        }
        if ($result === null) {
            self::debug("could not read \$passthru of $key");
        }
        return $this->passthru_cache[$key] = $result;
    }

    /**
     * The issue types of a write of a value to a property that does not have the property's type,
     * mapped to the index of the property (`\App\Models\User->name`) in the issue's parameters. The value's type is parameter 1.
     */
    public const ATTRIBUTE_WRITE_ISSUE_TYPES = [
        'PhanTypeMismatchProperty' => 2,
        'PhanTypeMismatchPropertyReal' => 3,
        'PhanTypeMismatchPropertyProbablyReal' => 3,
        'PhanPossiblyNullTypeMismatchProperty' => 2,
        'PhanPossiblyFalseTypeMismatchProperty' => 2,
        'PhanPartialTypeMismatchProperty' => 2,
    ];

    /** @var array<string,?array<string,true>> model FQSEN => the attributes with a cast or a set mutator (null if the casts are not known) */
    private array $cast_attribute_cache = [];

    /**
     * Returns true if an issue of a type of ATTRIBUTE_WRITE_ISSUE_TYPES is about a write to an attribute of an Eloquent model that
     * Eloquent converts when it is set: a property of the model's doc comment (`(at)property int $count`, e.g. from laravel-ide-helper),
     * which PHP sets through `Model::__set()` → `setAttribute()`, written with a value that Eloquent stores or converts:
     * null, a bool, an int, a float, a string or a DateTimeInterface (or anything, for an attribute with a cast or a set mutator).
     * A real declared property, an array, or an object of another class is not a write of this kind.
     *
     * @param list<mixed> $parameters the parameters of the issue
     */
    public function isConvertedAttributeWrite(CodeBase $code_base, Context $context, string $issue_type, array $parameters): bool
    {
        $property_index = self::ATTRIBUTE_WRITE_ISSUE_TYPES[$issue_type] ?? null;
        if ($property_index === null) {
            return false;
        }
        $property_string = $parameters[$property_index] ?? null;
        $value_type_string = $parameters[1] ?? null;
        if (!\is_string($property_string) || !\is_string($value_type_string)) {
            return false;
        }
        $parts = \explode('->', $property_string);
        if (\count($parts) !== 2 || $parts[1] === '') {
            // (A static property is not an attribute)
            return false;
        }
        [$class_name, $property_name] = $parts;
        $class = self::getClass($code_base, $class_name);
        if (!$class || !$this->isModel($code_base, $class) || !$class->hasPropertyWithName($code_base, $property_name)) {
            return false;
        }
        $property = $class->getPropertyByName($code_base, $property_name);
        if ($property->isStatic()) {
            return false;
        }
        // A native property of the model, a parent class or a trait that is accessible where it is written: PHP sets it
        // (a TypeError for a value of another type), Eloquent does not see the write. One that is not accessible there goes to __set().
        $native_property = self::findNativeProperty($code_base, $class, $property_name);
        if ($native_property) {
            if ($native_property->isAccessibleFromClass($code_base, $context->getClassFQSENOrNull())) {
                return false;
            }
        } elseif (!$property->isFromPHPDoc()) {
            return false;
        }
        // Model::__set() → setAttribute() of the framework
        foreach (['__set', 'setAttribute'] as $method_name) {
            $method = self::getRealMethod($code_base, $class, $method_name);
            if (!$method || !\str_starts_with(\strtolower($method->getRealDefiningFQSEN()->__toString()), '\illuminate\database\eloquent\\')) {
                return false;
            }
        }
        $cast_attributes = $this->getCastAttributes($code_base, $class);
        if (($cast_attributes !== null && isset($cast_attributes[$property_name])) || self::hasAttributeMutator($code_base, $class, $property_name)) {
            // A cast or a mutator converts the value
            return true;
        }
        return self::isStorableAttributeValueType($code_base, $value_type_string);
    }

    /**
     * Returns true if the model has a set mutator for the attribute `first_name`: `setFirstNameAttribute()`, or a method `firstName()`
     * that is declared to return an `Illuminate\Database\Eloquent\Casts\Attribute` (an accessor and mutator of Laravel 9+).
     */
    private static function hasAttributeMutator(CodeBase $code_base, Clazz $model, string $property_name): bool
    {
        $studly = \str_replace(' ', '', \ucwords(\str_replace(['-', '_'], ' ', $property_name)));
        if (self::getRealMethod($code_base, $model, 'set' . $studly . 'Attribute')) {
            // setFirstNameAttribute() for `first_name`
            return true;
        }
        $method = self::getRealMethod($code_base, $model, \lcfirst($studly));
        if (!$method) {
            return false;
        }
        $return_type = ($method->getPHPDocReturnType() ?? UnionType::empty())->withUnionType($method->getRealReturnType());
        foreach ($return_type->getTypeSet() as $type) {
            if ($type->isObjectWithKnownFQSEN() && \strcasecmp(FullyQualifiedClassName::fromType($type)->__toString(), self::ATTRIBUTE_CLASS) === 0) {
                // An accessor (`Attribute::get(...)`) is not a mutator: setAttribute() only calls the `set` callable.
                // When the body cannot be read, the method is taken to be a mutator (the write is not reported).
                return self::attributeMethodHasSetter($code_base, $method) ?? true;
            }
        }
        return false;
    }

    /**
     * Returns whether the Attribute that a method returns has a `set` callable, if its body is a single `return` of
     * `Attribute::make(get: ..., set: ...)`, `Attribute::get(...)`, `Attribute::set(...)` or `new Attribute(..., ...)`, followed by calls
     * of methods of Attribute that return the same object (declared to return `static`, `$this` or Attribute: `->withoutObjectCaching()`).
     * Returns null if the body cannot be read in this way.
     */
    private static function attributeMethodHasSetter(CodeBase $code_base, Method $method): ?bool
    {
        $real_fqsen = $method->getRealDefiningFQSEN();
        if ($real_fqsen !== $method->getFQSEN() && $code_base->hasMethodWithFQSEN($real_fqsen)) {
            $method = $code_base->getMethodByFQSEN($real_fqsen);
        }
        $stmts = $method->getNode()?->children['stmts'] ?? null;
        if (!($stmts instanceof Node) || \count($stmts->children) !== 1) {
            return null;
        }
        $return = $stmts->children[0];
        if (!($return instanceof Node) || $return->kind !== ast\AST_RETURN) {
            return null;
        }
        $attribute_class = self::getClass($code_base, self::ATTRIBUTE_CLASS);
        if (!$attribute_class) {
            return null;
        }
        $context = $method->getContext();
        $expr = $return->children['expr'];
        // Calls on the Attribute that return the same object
        while ($expr instanceof Node && $expr->kind === ast\AST_METHOD_CALL) {
            $name = $expr->children['method'];
            if (!\is_string($name) || !$attribute_class->hasMethodWithName($code_base, $name, true)) {
                return null;
            }
            if (!self::returnsSameAttribute($attribute_class->getMethodByName($code_base, $name), $attribute_class)) {
                return null;
            }
            $expr = $expr->children['expr'];
        }
        if (!($expr instanceof Node)) {
            return null;
        }
        if ($expr->kind === ast\AST_NEW) {
            $class_node = $expr->children['class'];
            $method_name = '__construct';
        } elseif ($expr->kind === ast\AST_STATIC_CALL) {
            $class_node = $expr->children['class'];
            $method_name = $expr->children['method'];
        } else {
            return null;
        }
        if (!($class_node instanceof Node) || $class_node->kind !== ast\AST_NAME || !\is_string($method_name)) {
            return null;
        }
        try {
            $class_fqsen = FullyQualifiedClassName::fromStringInContext((string)$class_node->children['name'], $context);
        } catch (\Exception) {
            return null;
        }
        if ($class_fqsen !== $attribute_class->getFQSEN()) {
            return null;
        }
        $lower = \strtolower($method_name);
        if ($lower === 'get') {
            return false;
        }
        if ($lower === 'set') {
            return true;
        }
        if ($lower !== 'make' && $lower !== '__construct') {
            return null;
        }
        // make(?callable $get = null, ?callable $set = null) and the constructor: the second argument, or `set:`
        $set_arg = null;
        foreach ($expr->children['args']->children ?? [] as $i => $arg) {
            if ($arg instanceof Node && $arg->kind === ast\AST_UNPACK) {
                return null;
            }
            if ($arg instanceof Node && $arg->kind === ast\AST_NAMED_ARG) {
                if (\strcasecmp((string)$arg->children['name'], 'set') === 0) {
                    $set_arg = $arg->children['expr'];
                }
                continue;
            }
            if ($i === 1) {
                $set_arg = $arg;
            }
        }
        if ($set_arg === null) {
            return false;
        }
        if ($set_arg instanceof Node && $set_arg->kind === ast\AST_CONST && \strcasecmp((string)($set_arg->children['name']->children['name'] ?? ''), 'null') === 0) {
            return false;
        }
        return true;
    }

    /**
     * Returns true if a method of Attribute is declared to return the object it is called on (`static`, `$this`, or Attribute)
     */
    private static function returnsSameAttribute(Method $method, Clazz $attribute_class): bool
    {
        if ($method->isStatic()) {
            return false;
        }
        $phpdoc_type = $method->getPHPDocReturnType();
        $type = $phpdoc_type && !$phpdoc_type->isEmpty() ? $phpdoc_type : $method->getRealReturnType();
        if ($type->typeCount() !== 1) {
            return false;
        }
        $single = $type->getTypeSet()[0];
        if ($single instanceof \Phan\Language\Type\StaticOrSelfType) {
            return true;
        }
        return $single->isObjectWithKnownFQSEN() && FullyQualifiedClassName::fromType($single) === $attribute_class->getFQSEN();
    }

    /**
     * Returns the native (declared, non-static) property $name of $class or of its closest parent class that declares one
     * (also from a trait), even if a `(at)property` of a subclass shadows it in Phan's code base, or null.
     */
    private static function findNativeProperty(CodeBase $code_base, Clazz $class, string $name): ?\Phan\Language\Element\Property
    {
        $current = $class;
        for ($depth = 0; $depth < 50; $depth++) {
            $fqsen = \Phan\Language\FQSEN\FullyQualifiedPropertyName::make($current->getFQSEN(), $name);
            if ($code_base->hasPropertyWithFQSEN($fqsen)) {
                $property = $code_base->getPropertyByFQSEN($fqsen);
                if (!$property->isFromPHPDoc() && !$property->isStatic() && !$property->isDynamicProperty()) {
                    return $property;
                }
            }
            if (!$current->hasParentType()) {
                break;
            }
            $parent_fqsen = $current->getParentClassFQSEN();
            if (!$code_base->hasClassWithFQSEN($parent_fqsen)) {
                break;
            }
            $current = $code_base->getClassByFQSENWithoutHydrating($parent_fqsen);
        }
        return null;
    }

    /**
     * Returns true if each type of the value (as written in an issue message) is null, bool, int, float, string or a DateTimeInterface:
     * values that setAttribute() stores in an attribute without a cast (a DateTimeInterface for a date attribute).
     */
    private static function isStorableAttributeValueType(CodeBase $code_base, string $type_string): bool
    {
        // (Issue messages describe a literal int as `int (value: 1)`)
        $type_string = (string)\preg_replace('/\s*\(value: [^()]*\)/', '', $type_string);
        try {
            $union_type = UnionType::fromStringInContext($type_string, new Context(), Type::FROM_PHPDOC, $code_base);
            $date_time_type = Type::fromFullyQualifiedString('\DateTimeInterface');
        } catch (\Throwable) {
            return false;
        }
        if ($union_type->isEmpty()) {
            return false;
        }
        foreach ($union_type->getTypeSet() as $type) {
            if ($type instanceof NullType || $type->isScalar()) {
                continue;
            }
            // (null is always stored: `?DateTime` is a DateTimeInterface or null)
            if ($type->isObjectWithKnownFQSEN() && $type->withIsNullable(false)->asExpandedTypes($code_base)->hasType($date_time_type)) {
                continue;
            }
            return false;
        }
        return true;
    }

    /**
     * Returns the attributes of a model that have a cast (`$casts`, or a `casts()` method that returns a literal array),
     * or null if the casts cannot be read.
     *
     * @return ?array<string,true>
     */
    private function getCastAttributes(CodeBase $code_base, Clazz $model): ?array
    {
        $key = $model->getFQSEN()->__toString();
        if (\array_key_exists($key, $this->cast_attribute_cache)) {
            return $this->cast_attribute_cache[$key];
        }
        $result = [];
        if ($model->hasPropertyWithName($code_base, 'casts')) {
            $property = $model->getPropertyByName($code_base, 'casts');
            if ($property->getRealDefiningFQSEN()->getFullyQualifiedClassName() !== $this->model_class->getFQSEN()) {
                $value = self::readPropertyDefault($property->getRealDefiningFQSEN()->getFullyQualifiedClassName(), $property->getFileRef()->getFile(), 'casts');
                if (!\is_array($value)) {
                    return $this->cast_attribute_cache[$key] = null;
                }
                foreach ($value as $attribute => $_) {
                    $result[(string)$attribute] = true;
                }
            }
        }
        $casts_method = self::getRealMethod($code_base, $model, 'casts');
        if ($casts_method && $casts_method->getRealDefiningFQSEN()->getFullyQualifiedClassName() !== $this->model_class->getFQSEN()) {
            $value = self::readMethodReturnedArray($casts_method);
            if ($value === null) {
                return $this->cast_attribute_cache[$key] = null;
            }
            foreach ($value as $attribute => $_) {
                $result[(string)$attribute] = true;
            }
        }
        return $this->cast_attribute_cache[$key] = $result;
    }

    /**
     * Returns the array that a method returns, if its body is `return [...];` with literal keys, or null.
     *
     * @return ?array<mixed>
     */
    private static function readMethodReturnedArray(Method $method): ?array
    {
        $root = StaticEvaluator::parseFile(Config::projectPath($method->getFileRef()->getFile()));
        if (!$root) {
            return null;
        }
        $found = StaticEvaluator::findMethodStatements($root, \ltrim($method->getRealDefiningFQSEN()->getFullyQualifiedClassName()->__toString(), '\\'), $method->getName());
        if (!$found) {
            return null;
        }
        [$evaluator, $stmts] = $found;
        $return = $stmts->children[0] ?? null;
        if (\count($stmts->children) !== 1 || !($return instanceof Node) || $return->kind !== ast\AST_RETURN) {
            return null;
        }
        $value = $evaluator->evaluate($return->children['expr']);
        return \is_array($value) ? $value : null;
    }

    /**
     * Reads the default value of a property from the file that declares it (parsed, never run).
     *
     * @return array<mixed>|string|int|float|bool|null|UnresolvedValue
     */
    private static function readPropertyDefault(FullyQualifiedClassName $class_fqsen, string $file, string $property_name): array|string|int|float|bool|null|UnresolvedValue
    {
        $root = StaticEvaluator::parseFile(Config::projectPath($file));
        if (!$root) {
            return UnresolvedValue::instance();
        }
        return StaticEvaluator::findPropertyDefault($root, \ltrim($class_fqsen->__toString(), '\\'), $property_name);
    }

    /**
     * Returns the type of the relation property $property_name of a model (the result of the relation that the method of that name returns),
     * or null if it is not known (see \Phan\PluginV3\MagicPropertyCapability::getMagicPropertyType()).
     */
    public function getRelationPropertyType(CodeBase $code_base, Clazz $class, string $property_name): ?UnionType
    {
        if (!$this->isModel($code_base, $class)) {
            return null;
        }
        $key = $class->getFQSEN()->__toString() . '->' . $property_name;
        if (\array_key_exists($key, $this->relation_property_cache)) {
            return $this->relation_property_cache[$key];
        }
        // (Not known while it is being computed, if computing it reads the same property again)
        $this->relation_property_cache[$key] = null;
        return $this->relation_property_cache[$key] = $this->computeRelationPropertyType($code_base, $class, $property_name);
    }

    private function computeRelationPropertyType(CodeBase $code_base, Clazz $model, string $property_name): ?UnionType
    {
        $relation_class = $this->relation_class;
        if (!$relation_class || $property_name === '') {
            return null;
        }
        // Model::__get() → getAttribute() → getRelationValue() → getRelationshipFromMethod() of the framework, not of the application
        foreach (['__get', 'getAttribute', 'getRelationValue', 'getRelationshipFromMethod'] as $method_name) {
            $method = self::getRealMethod($code_base, $model, $method_name);
            if (!$method || !\str_starts_with(\strtolower($method->getRealDefiningFQSEN()->__toString()), '\illuminate\database\eloquent\\')) {
                return null;
            }
        }
        // getAttribute(): a method of Model itself is never a relation. A get mutator (`getPostsAttribute()`, or `posts(): Attribute` for `$posts`)
        // makes it an attribute.
        if ($this->model_class->hasMethodWithName($code_base, $property_name, true)) {
            return null;
        }
        $studly = \str_replace(' ', '', \ucwords(\str_replace(['-', '_'], ' ', $property_name)));
        if ($model->hasMethodWithName($code_base, 'get' . $studly . 'Attribute', true)) {
            return null;
        }
        $camel = \lcfirst($studly);
        if ($camel !== $property_name && $model->hasMethodWithName($code_base, $camel, true)) {
            return null;
        }
        $method = self::getRealMethod($code_base, $model, $property_name);
        if (!$method || $method->isPrivate() || $method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
            return null;
        }
        $model_type = $model->getFQSEN()->asType()->asPHPDocUnionType();
        // The relation that the method declares (`(at)return HasMany<Post, $this>`)
        $relation_type = self::typeOfMethodCall($code_base, $model->getInternalContext(), $model_type, $method->getName(), []);
        $result = $this->getResultsOfRelation($code_base, $model->getInternalContext(), $relation_type);
        if ($result) {
            return $result;
        }
        // The relation that the method body creates (`return $this->hasMany(Post::class);`)
        $defining_method = $method;
        $real_fqsen = $method->getRealDefiningFQSEN();
        if ($real_fqsen !== $method->getFQSEN() && $code_base->hasMethodWithFQSEN($real_fqsen)) {
            $defining_method = $code_base->getMethodByFQSEN($real_fqsen);
        }
        $stmts = $defining_method->getNode()?->children['stmts'] ?? null;
        if (!($stmts instanceof Node)) {
            return null;
        }
        $found = RelationReader::findRelationCall($stmts);
        if (!$found) {
            return null;
        }
        [$call, $is_chained, $chained_calls] = $found;
        $args_node = $call->children['args'];
        $method_name = $call->children['method'];
        if (!($args_node instanceof Node) || !\is_string($method_name)) {
            return null;
        }
        $args = [];
        foreach ($args_node->children as $arg) {
            if ($arg === null || ($arg instanceof Node && $arg->kind === ast\AST_NAMED_ARG)) {
                // (A named argument may be any parameter of the method that creates the relation: not read)
                return null;
            }
            $args[] = $arg;
        }
        $context = $defining_method->getContext()->withLineNumberStart($call->lineno);
        $base_relation_type = self::typeOfMethodCall($code_base, $context, $model_type, $method_name, $args);
        // Each call that follows must be declared to return the same relation (`$this`, `static`, or the same class with the same
        // template arguments): `->getRelated()->owner()` is another relation
        foreach ($chained_calls as $chained_call) {
            $chained_name = $chained_call->children['method'];
            $chained_args_node = $chained_call->children['args'];
            if (!\is_string($chained_name) || !($chained_args_node instanceof Node) || $chained_args_node->kind !== ast\AST_ARG_LIST) {
                return null;
            }
            $chained_args = [];
            foreach ($chained_args_node->children as $arg) {
                if ($arg === null || ($arg instanceof Node && ($arg->kind === ast\AST_NAMED_ARG || $arg->kind === ast\AST_UNPACK))) {
                    return null;
                }
                $chained_args[] = $arg;
            }
            $chained_type = self::typeOfMethodCall($code_base, $context->withLineNumberStart($chained_call->lineno), $base_relation_type, $chained_name, $chained_args);
            if ($chained_type->typeCount() !== 1 || $base_relation_type->typeCount() !== 1 ||
                $chained_type->getTypeSet()[0]->__toString() !== $base_relation_type->getTypeSet()[0]->__toString()) {
                return null;
            }
        }
        if ($is_chained || !$relation_type->isEmpty()) {
            // The calls that follow, or the declared return type, must keep the relation class: the declared class must be that of the call
            $phpdoc_type = $method->getPHPDocReturnType();
            $declared_type = $phpdoc_type && !$phpdoc_type->isEmpty() ? $phpdoc_type : $method->getRealReturnType();
            if ($declared_type->typeCount() !== 1 || $base_relation_type->typeCount() !== 1) {
                return null;
            }
            $declared = $declared_type->getTypeSet()[0];
            $base = $base_relation_type->getTypeSet()[0];
            if (!$declared->isObjectWithKnownFQSEN() || !$base->isObjectWithKnownFQSEN() ||
                FullyQualifiedClassName::fromType($declared) !== FullyQualifiedClassName::fromType($base)) {
                return null;
            }
        }
        return $this->getResultsOfRelation($code_base, $context, $base_relation_type);
    }

    /**
     * Returns the type of `getResults()` of a relation type with template arguments (`HasMany<Post, User>` → `Collection<int, Post>`),
     * or null if it is not a single relation type, or the result is not known.
     */
    private function getResultsOfRelation(CodeBase $code_base, Context $context, UnionType $relation_type): ?UnionType
    {
        $relation_class = $this->relation_class;
        if (!$relation_class || $relation_type->typeCount() !== 1) {
            return null;
        }
        $type = $relation_type->getTypeSet()[0];
        if (!$type->isObjectWithKnownFQSEN() || $type->isNullable() || !$type->hasTemplateParameterTypes() || $type->hasTemplateTypeRecursive()) {
            return null;
        }
        $fqsen = FullyQualifiedClassName::fromType($type);
        if (!$code_base->hasClassWithFQSEN($fqsen)) {
            return null;
        }
        $relation_type_class = $code_base->getClassByFQSEN($fqsen);
        $cache = [];
        if (!self::extendsClass($code_base, $relation_type_class, $relation_class, $cache)) {
            return null;
        }
        $morph_to_class = self::getClass($code_base, self::MORPH_TO_CLASS);
        $cache = [];
        if ($morph_to_class && self::extendsClass($code_base, $relation_type_class, $morph_to_class, $cache)) {
            // The related model of a polymorphic relation is declared as Model: not a type to check the uses of the property against
            return null;
        }
        $result = self::typeOfMethodCall($code_base, $context, $type->asPHPDocUnionType(), 'getResults', []);
        if ($result->isEmpty() || $result->hasTemplateTypeRecursive() || $result->hasTypeMatchingCallback(static function (Type $type): bool {
            return $type instanceof MixedType;
        })) {
            return null;
        }
        if ($result->containsNullable() && $this->isNullableModelType($code_base, $result)) {
            // A relation to a single model (BelongsTo, HasOne, ...) is declared to give null when there is no related row.
            // Whether there can be none depends on the schema, which is not known here: the property is the model, without null.
            // (No real type: the framework declares none)
            $result = UnionType::of($result->nonNullableClone()->getTypeSet(), []);
        }
        return $result;
    }

    /**
     * Returns true if $union_type is null and models (the result of a relation to a single model)
     */
    private function isNullableModelType(CodeBase $code_base, UnionType $union_type): bool
    {
        $has_model = false;
        foreach ($union_type->getTypeSet() as $type) {
            if ($type instanceof NullType) {
                continue;
            }
            if (!$type->isObjectWithKnownFQSEN()) {
                return false;
            }
            $fqsen = FullyQualifiedClassName::fromType($type);
            if (!$code_base->hasClassWithFQSEN($fqsen) || !$this->isModel($code_base, $code_base->getClassByFQSEN($fqsen))) {
                return false;
            }
            $has_model = true;
        }
        return $has_model;
    }
}

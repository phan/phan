<?php

// `@template T of Bound = Default` (and `@template T = Default`): the default of a template type is its type
// where a type does not give it a type, and where it cannot be inferred because the argument was omitted.

namespace NS6056;

class Model {}
class Pivot extends Model {}
class MyPivot extends Pivot {}

/**
 * @template TRelated of Model
 * @template TPivot of Pivot = Pivot
 * @template TAccessor of string = 'pivot'
 */
class BelongsToMany
{
    /** @return TRelated */
    public function related()
    {
        throw new \RuntimeException();
    }

    /** @return TPivot */
    public function pivot()
    {
        throw new \RuntimeException();
    }

    /** @return TAccessor */
    public function accessor()
    {
        throw new \RuntimeException();
    }
}

/** @extends BelongsToMany<Model> */
class DefaultPivotRelation extends BelongsToMany {}

/** @extends BelongsToMany<Model, MyPivot> */
class MyPivotRelation extends BelongsToMany {}

/** @template T */
class NoDefault {}

class MissingTemplate extends NoDefault {}  // must still be reported

/** @template T = int */
interface WithDefault {}

class ImplementsWithDefault implements WithDefault {}

/**
 * @param BelongsToMany<Model> $one
 * @param BelongsToMany $none
 */
function test_types(BelongsToMany $one, BelongsToMany $none, DefaultPivotRelation $default, MyPivotRelation $mine): void
{
    $x = $one->pivot();
    '@phan-debug-var $x';
    $x = $one->accessor();
    '@phan-debug-var $x';
    $x = $none->pivot();
    '@phan-debug-var $x';
    $x = $default->pivot();
    '@phan-debug-var $x';
    $x = $mine->pivot();
    '@phan-debug-var $x';
    echo \intdiv($default->pivot(), 2);  // must still be reported
}

/**
 * @template TModel of Model
 * @template TPivotModel of Pivot = Pivot
 * @param class-string<TModel> $related
 * @param class-string<TPivotModel>|string|null $table
 * @return BelongsToMany<TModel, TPivotModel>
 */
function belongs_to_many(string $related, ?string $table = null)
{
    throw new \RuntimeException("$related $table");
}

/**
 * @template T = int
 * @param T $value
 * @return T
 */
function value_or_default($value = 0)
{
    return $value;
}

/**
 * @param mixed $unknown
 */
function test_functions(string $table, $unknown): void
{
    $r = belongs_to_many(Model::class);
    '@phan-debug-var $r';
    $r = belongs_to_many(Model::class, 'model_pivot');
    '@phan-debug-var $r';
    $r = belongs_to_many(Model::class, MyPivot::class);
    '@phan-debug-var $r';
    $r = value_or_default();
    '@phan-debug-var $r';
    $r = value_or_default('x');
    '@phan-debug-var $r';
    // An argument of an unknown type does not get the default
    $r = value_or_default($unknown);
    '@phan-debug-var $r';
    echo \intdiv(belongs_to_many(Model::class, $table)->pivot(), 2);  // must still be reported
}

// The template types of a class are inferred from the arguments of the constructor: the default is not used for its parameters.
/**
 * @template IDStructure of string|array<string, string> = string
 */
class Criteria
{
    /** @var array<IDStructure> */
    private array $ids;

    /** @param array<IDStructure>|null $ids */
    public function __construct(?array $ids = null)
    {
        $this->ids = $ids ?? [];
    }

    /** @param array<IDStructure> $ids */
    public function cloneForRead(array $ids = []): Criteria
    {
        return new self($ids);
    }

    /** @return array<IDStructure> */
    public function getIds(): array
    {
        return $this->ids;
    }
}

function test_criteria(Criteria $criteria): void
{
    $c = new Criteria([['id' => 'x']]);
    '@phan-debug-var $c';
    $ids = $criteria->getIds();
    '@phan-debug-var $ids';
}

// A default can refer to the template types declared before it
/**
 * @template T = int
 * @template U = T
 * @return array{first:T,second:U}
 */
function default_pair()
{
    throw new \RuntimeException();
}

/**
 * @template T
 * @template U = T
 * @param T $value
 * @return array{a:T,b:U}
 */
function inferred_pair($value)
{
    throw new \RuntimeException((string)$value);
}

function test_default_refers_to_template(): void
{
    $r = default_pair();
    '@phan-debug-var $r';
    $r = inferred_pair(5);
    '@phan-debug-var $r';
}

// An interface or trait with template types with defaults that is used without template parameter types
/** @template T = int */
interface DefaultGetter
{
    /** @return T */
    public function get();
}

interface ExtendsDefaultGetter extends DefaultGetter {}

abstract class ImplementsDefaultGetter implements DefaultGetter {}

/** @template T = string */
trait DefaultProperty
{
    /** @var T */
    public $value;

    /** @return T */
    public function getValue()
    {
        return $this->value;
    }
}

class UsesDefaultProperty
{
    use DefaultProperty;
}

function test_unannotated_defaults(ExtendsDefaultGetter $a, ImplementsDefaultGetter $b, UsesDefaultProperty $c): void
{
    $x = $a->get();
    '@phan-debug-var $x';
    $x = $b->get();
    '@phan-debug-var $x';
    $x = $c->getValue();
    '@phan-debug-var $x';
    $x = $c->value;
    '@phan-debug-var $x';
}

// Every argument for a variadic parameter is checked: an argument of an unknown type leaves the template type unknown
/**
 * @template T = int
 * @param class-string<T>|string ...$names
 * @return T
 */
function resolve_names(...$names)
{
    throw new \RuntimeException(\implode(',', $names));
}

/** @param mixed $unknown */
function test_variadic_default($unknown): void
{
    $r = resolve_names('table_name');
    '@phan-debug-var $r';
    $r = resolve_names('table_name', $unknown);
    '@phan-debug-var $r';
}

/**
 * A template that is only used by the default of another template
 * @template TOnlyInDefault = int
 * @template TFromDefault = TOnlyInDefault
 * @return TFromDefault
 */
function default_of_default() { throw new \Exception(); }
function test_default_of_default(): void {
    $r = default_of_default();
    '@phan-debug-var $r';
}

// A default of a template type of a method that refers to a template type of the class
/** @template T */
class GenericBase
{
    /**
     * @template U = T
     * @return U
     */
    public function get()
    {
        throw new \RuntimeException();
    }
}

/** @extends GenericBase<int> */
class IntBase extends GenericBase {}

/** @param GenericBase<string> $strings */
function test_method_default(IntBase $ints, GenericBase $strings, GenericBase $unknown): void
{
    $r = $ints->get();
    '@phan-debug-var $r';
    $r = $strings->get();
    '@phan-debug-var $r';
    $r = $unknown->get();
    '@phan-debug-var $r';
}

// A template type of a class with a default that the constructor does not use
/** @template T = int */
class DefaultBox
{
    /** @return T */
    public function value()
    {
        throw new \RuntimeException();
    }
}

/**
 * @template T
 */
class NoDefaultBox {}

function test_constructor_default(): void
{
    $box = new DefaultBox();
    '@phan-debug-var $box';
    $box = new NoDefaultBox();  // must still be reported
    '@phan-debug-var $box';
}

// A default that refers to a template type without a type has no type either
/**
 * @template T
 * @template U = T|string
 * @param T $value
 * @return U
 */
function default_with_template($value)
{
    throw new \RuntimeException((string)$value);
}

/**
 * @template T
 * @template U = T|string
 */
class Pair
{
    /** @return U */
    public function second()
    {
        throw new \RuntimeException();
    }
}

/**
 * @template X
 * @param X $value
 * @return Pair<X>
 */
function make_pair($value)
{
    throw new \RuntimeException((string)$value);
}

/** @param mixed $mixed */
function test_default_with_unknown($mixed, $untyped): void
{
    $r = default_with_template($untyped);
    '@phan-debug-var $r';
    $r = default_with_template(1);
    '@phan-debug-var $r';
    $r = make_pair($untyped)->second();
    '@phan-debug-var $r';
    $r = make_pair(1)->second();
    '@phan-debug-var $r';
}

/**
 * Unpacked arguments cannot give a type to templates that no parameter uses
 * @template TUnpackA = int
 * @template TUnpackB = TUnpackA
 * @return TUnpackB
 */
function default_with_unpack(...$args) { throw new \Exception(); }
function test_default_with_unpack(array $values): void {
    $a = default_with_unpack(...[]);
    '@phan-debug-var $a';
    $b = default_with_unpack(...$values);
    '@phan-debug-var $b';
}

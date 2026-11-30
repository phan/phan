<?php

namespace NS6048;

/** @template TElement */
class Col {
    /**
     * @template T of TElement
     * @param \Closure(T): bool $fn
     * @return T|null
     */
    public function firstWhere(\Closure $fn) { return null; }

    /**
     * @template T of TElement
     * @param T $x
     * @return T
     */
    public function same($x) { return $x; }

    /**
     * @template U of TElement
     * @template T of U
     * @param T $x
     * @return T
     */
    public function chained($x) { return $x; }

    /**
     * @param TElement $x
     * @return TElement
     */
    public function forward($x) {
        // TElement satisfies `T of TElement`
        return $this->same($x);
    }
}
class Delivery {}
class Order {}
/** @extends Col<Delivery> */
class DeliveryCol extends Col {}

function f(DeliveryCol $c): void {
    $r = $c->firstWhere(static fn (Delivery $d): bool => true);
    '@phan-debug-var $r';
    $c->same(new Delivery());
    $c->same(new Order());  // must still be reported
    $c->chained(new Delivery());
    $c->chained(new Order());  // must still be reported
}

/** @param Col<Delivery> $c */
function parameterized(Col $c): void {
    $c->same(new Delivery());
    $c->same(new Order());  // must still be reported
}

class Entity {}
/** @template TElement of Entity */
class EntityCol {}
class CustEntity extends Entity {}
class OtherEntity extends Entity {}
/** @extends EntityCol<CustEntity> */
class CustCol extends EntityCol {}
/** @extends EntityCol<OtherEntity> */
class OtherCol extends EntityCol {}
/**
 * @template TEntity of Entity
 * @template TEntityCollection of EntityCol<TEntity>
 */
abstract class BaseProvider {}
/** @extends BaseProvider<CustEntity, CustCol> */
class CustProvider extends BaseProvider {}
/** @extends BaseProvider<CustEntity, OtherCol> */
class BadProvider extends BaseProvider {}  // must still be reported
/** @extends BaseProvider<CustEntity, \stdClass> */
class BadProvider2 extends BaseProvider {}  // must still be reported

class Runner {
    /**
     * @template TReturn of mixed
     * @param \Closure(): TReturn $fn
     * @return TReturn
     */
    public static function trace(\Closure $fn) { return $fn(); }

    /**
     * @template TObj of object
     * @param \Closure(): TObj $fn
     * @return TObj
     */
    public static function traceObject(\Closure $fn) { return $fn(); }
}

/**
 * @template T
 * @param \Closure(): T $fn
 * @return T
 */
function wrap(\Closure $fn) {
    return Runner::trace($fn);
}

/**
 * @template T of \ArrayObject
 * @param \Closure(): T $fn
 * @return T
 */
function wrapObject(\Closure $fn) {
    return Runner::traceObject($fn);
}

/**
 * @template T
 * @param \Closure(): T $fn
 * @return T
 */
function wrapAnyAsObject(\Closure $fn) {
    return Runner::traceObject($fn);  // must still be reported: T can be any type
}

/** @template TElement */
trait Repository {
    /**
     * @template T of TElement
     * @param T $x
     * @return T
     */
    public function same($x) { return $x; }
}
class DeliveryRepo {
    /** @use Repository<Delivery> */
    use Repository;
}
(new DeliveryRepo())->same(new Order());  // must be reported: the bound is Delivery for a trait used with `@use`
(new DeliveryRepo())->same(new Delivery());

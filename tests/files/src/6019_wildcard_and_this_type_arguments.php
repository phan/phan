<?php
namespace NS6019;

/** @template TModel */
class Builder {
    /**
     * @param \Closure|Builder<*>|Relation<*, *>|string $column the rest of the union type is read
     */
    public function orderBy($column): static {
        '@phan-debug-var $column';
        return $this;
    }
    /** @param Relation< *  ,	*	>|string $relation with more than one space, and a tab */
    public function whereHas($relation): static {
        var_dump($relation);
        return $this;
    }
}
/**
 * @template TRelated
 * @template TDeclaring
 */
class Relation {
}
class Model {
    public const MODE_A = 1;
    public const MODE_B = 2;
    /** @param Builder<$this> $query */
    public function scopeActive(Builder $query): void {
        '@phan-debug-var $query';
    }
    /**
     * @param array<int, Builder<$this>> $queries
     * @param Relation<$this, *> $relation
     * @return Relation< $this , * >
     */
    public function nested(array $queries, Relation $relation): Relation {
        '@phan-debug-var $queries';
        return $relation;
    }
    /**
     * Not a type argument: the value of one of several class constants, and text
     * @param self::MODE_* $mode a, *b*, c or x, *, y and $this, too
     * @param '*'|'a, *, b' $literal
     */
    public function other(int $mode, string $literal): void {
        '@phan-debug-var $mode, $literal';
    }
}
function test6019(Builder $builder, Model $model): void {
    $builder->orderBy('created_at')->whereHas('vault')->orderBy(1);
    $relation = $model->nested([], new Relation());
    '@phan-debug-var $relation';
}

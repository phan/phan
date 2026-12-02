<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast\Node;
use Phan\Language\Type\NullType;
use Phan\Language\UnionType;

/**
 * What PostOrderAnalysisVisitor records about a call for the (at)param-out annotations of the functions or methods that it may call:
 * the call is analyzed once for each of them, and what is recorded is from before the first of these analyses.
 *
 * @internal
 */
final class ParamOutCall
{
    /** @var Node the call */
    public $node;

    /**
     * @var bool false if the call may not run the body of the function now: `$x?->m($out)` on something that can be null,
     * or a generator, whose body runs when it is iterated. Then an argument may also keep the type it had before.
     */
    public $runs_now = true;

    /** @var bool true if the call creates the variables passed by reference although its body may not run (a generator): they are null until it runs */
    public $creates_variables = false;

    /** @var array<string,?UnionType> the types of the variables passed as arguments before the call (null for a variable that was not defined), if !$runs_now */
    public $types_before_call = [];

    /** @var ?array<int,UnionType> the type of each argument after the call that has one (by spl_object_id()), see PostOrderAnalysisVisitor::getParamOutTypesOfArguments() */
    public $types_of_arguments = null;

    /**
     * @var array<int,array{0:\Closure(UnionType):void,1:UnionType}> the types to assign to the arguments (by spl_object_id()) once the call
     * has been analyzed for every function or method that it may call (see PostOrderAnalysisVisitor::applyParamOutWrites())
     */
    public $pending_writes = [];

    public function __construct(Node $node)
    {
        $this->node = $node;
    }

    /**
     * @return UnionType the type of the variable $name after a call that may not run the body of the function, which would assign it $param_out_type:
     * also the type it had before (possibly undefined if it was, or null for a variable that the call creates)
     */
    public function withTypeBeforeCall(string $name, UnionType $param_out_type): UnionType
    {
        if (!\array_key_exists($name, $this->types_before_call)) {
            return $param_out_type;
        }
        $before = $this->types_before_call[$name];
        if ($before === null) {
            return $this->creates_variables
                ? $param_out_type->withType(NullType::instance(false))
                : $param_out_type->withIsPossiblyUndefined(true);
        }
        $result = $param_out_type->withUnionType($before->withIsPossiblyUndefined(false));
        if (!$before->isPossiblyUndefined()) {
            return $result;
        }
        return $this->creates_variables ? $result->withType(NullType::instance(false)) : $result->withIsPossiblyUndefined(true);
    }
}

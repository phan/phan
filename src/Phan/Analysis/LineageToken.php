<?php

declare(strict_types=1);

namespace Phan\Analysis;

/**
 * The identity of the value of a local variable: the narrowed copies of a variable share it, an assignment does not.
 * (see CorrelatedDefinedness)
 * @internal
 */
final class LineageToken
{
    /** @var bool whether the value may have been modified without Phan seeing it (e.g. by a later iteration of a loop) */
    public $dead = false;
}

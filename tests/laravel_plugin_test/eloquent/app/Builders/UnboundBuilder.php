<?php

namespace App\Builders;

use Illuminate\Database\Eloquent\Builder;

/**
 * A builder of the application that does not bind the model (no (at)extends Builder<Model>)
 * @suppress PhanGenericMissingParameters (deliberately: the model is not bound)
 */
class UnboundBuilder extends Builder
{
    public function visible(): static
    {
        return $this->where('visible', true);
    }
}

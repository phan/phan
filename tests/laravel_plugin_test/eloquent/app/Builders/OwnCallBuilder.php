<?php

namespace App\Builders;

use App\Models\Ticket;
use Illuminate\Database\Eloquent\Builder;

/**
 * A builder of the application that handles the calls that its methods do not
 * @extends Builder<Ticket>
 */
class OwnCallBuilder extends Builder
{
    /**
     * @param string $method
     * @param array<int,mixed> $parameters
     */
    public function __call($method, $parameters)
    {
        return 'x';
    }
}

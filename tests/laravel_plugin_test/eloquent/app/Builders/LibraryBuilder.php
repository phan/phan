<?php

namespace App\Builders;

use App\Models\Library;
use Illuminate\Database\Eloquent\Builder;

/**
 * @extends Builder<Library>
 */
class LibraryBuilder extends Builder
{
    public function shelved(): static
    {
        return $this->where('shelved', true);
    }
}

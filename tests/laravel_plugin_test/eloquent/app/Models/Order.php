<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $meta
 * @property int $total
 */
class Order extends Model
{
    /**
     * The casts of Laravel 11+
     *
     * @return array<string,string>
     */
    protected function casts(): array
    {
        return ['meta' => 'array'];
    }
}

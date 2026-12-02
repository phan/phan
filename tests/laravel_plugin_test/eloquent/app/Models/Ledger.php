<?php

namespace App\Models;

use App\Support\LedgerQuery;
use Illuminate\Database\Eloquent\Model;

/** A model whose base query builder is another class: the methods of the base query builder are not known */
class Ledger extends Model
{
    protected function newBaseQueryBuilder(): LedgerQuery
    {
        return new LedgerQuery();
    }

    public function scopeOpen($query): void
    {
    }
}

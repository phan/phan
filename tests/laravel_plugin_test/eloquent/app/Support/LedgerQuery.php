<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;

class LedgerQuery extends Builder
{
    /**
     * @param string $columns
     * @suppress PhanParamSignatureMismatch (a different return type, for the test)
     */
    public function count($columns = '*'): string
    {
        return '';
    }
}

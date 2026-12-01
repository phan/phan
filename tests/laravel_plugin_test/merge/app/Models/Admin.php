<?php

namespace App\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

class Admin extends Model implements Authenticatable
{
    public function getAuthIdentifier()
    {
        return 1;
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return [];
    }
}

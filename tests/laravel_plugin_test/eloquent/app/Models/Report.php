<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Scopes without types whose builder parameter may be changed before it is returned */
class Report extends Model
{
    public function scopeIds($query)
    {
        $query = $query->pluck('id');
        return $query;
    }

    public function scopeDestructured($query)
    {
        [$query] = [$query->pluck('id')];
        return $query;
    }

    public function scopeCapturedByReference($query)
    {
        $change = function () use (&$query): void {
            $query = 1;
        };
        $change();
        return $query;
    }

    public function scopeByReferenceHelper($query)
    {
        $this->replace($query);
        return $query;
    }

    public function scopeByValueHelper($query)
    {
        $this->inspect($query);
        return $query;
    }

    /** @param mixed $query */
    private function replace(&$query): void
    {
        $query = null;
    }

    /** @param mixed $query */
    private function inspect($query): void
    {
    }
}
